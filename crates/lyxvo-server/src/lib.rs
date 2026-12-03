//! Lyxvo Server: the Lyxvo application server, as a binary and a library.
//!
//! Rust handles the network (HTTP/1.1 and HTTP/2, keep-alive, timeouts, body
//! limits, static files, edge cache, guards, security headers); PHP workers
//! that stay in memory run the application. Start it with `php lyxvo serve`
//! or directly:
//!
//! ```text
//! lyxvo-server --root . --listen 0.0.0.0:8080 --workers 8
//! ```
//!
//! As a library it lets an app answer its hottest routes in Rust while
//! everything else stays in PHP:
//!
//! ```no_run
//! use lyxvo_server::{Lyxvo, Reply, Req};
//!
//! fn main() {
//!     Lyxvo::new()
//!         .get("/api/price/{id:int}", |req: Req| async move {
//!             let id: u64 = req.param("id").unwrap_or("0").parse().unwrap_or(0);
//!             Reply::json(&serde_json::json!({ "id": id, "price": id * 100 }))
//!         })
//!         .run();
//! }
//! ```

mod edge;
mod guard;
mod native;
mod pool;
mod protocol;
mod statics;

pub use hyper::StatusCode;
pub use native::{Lyxvo, Reply, Req};

use bytes::Bytes;
use clap::Parser;
use http_body_util::{BodyExt, Limited};
use hyper::body::Incoming;
use hyper::header::{HeaderName, HeaderValue};
use hyper::service::service_fn;
use hyper::{Method, Request, Response};
use hyper_util::rt::{TokioExecutor, TokioIo, TokioTimer};
use hyper_util::server::conn::auto;
use pool::{DispatchError, Pool, WorkerConfig};
use protocol::WireRequest;
use statics::Body;
use std::net::SocketAddr;
use std::path::PathBuf;
use std::sync::Arc;
use std::time::{Duration, Instant};
use tokio::net::TcpListener;

#[derive(Parser, Debug, Clone)]
#[command(
    name = "lyxvo-server",
    version,
    about = "Lyxvo application server (Rust + persistent PHP workers)"
)]
struct Args {
    /// Address to listen on.
    #[arg(long, env = "LYXVO_LISTEN", default_value = "127.0.0.1:8080")]
    listen: SocketAddr,
    /// Application root (the directory that holds lyxvo).
    #[arg(long, env = "LYXVO_ROOT", default_value = ".")]
    root: PathBuf,
    /// Public directory for static files, relative to the root.
    #[arg(long, env = "LYXVO_PUBLIC", default_value = "public")]
    public: PathBuf,
    /// Worker entry script, relative to the root.
    #[arg(long, env = "LYXVO_WORKER_SCRIPT", default_value = "lyxvo")]
    script: PathBuf,
    /// PHP binary.
    #[arg(long, env = "LYXVO_PHP", default_value = "php")]
    php: String,
    /// Number of PHP workers (default: 2 × CPU count).
    #[arg(long, env = "LYXVO_WORKERS")]
    workers: Option<usize>,
    /// Restart a worker after this many requests.
    #[arg(long, env = "LYXVO_MAX_REQUESTS", default_value_t = 1000)]
    max_requests: u64,
    /// Largest accepted request body in bytes.
    #[arg(long, env = "LYXVO_MAX_BODY", default_value_t = 8 * 1024 * 1024)]
    max_body: usize,
    /// Seconds a request may take in PHP before the worker is restarted.
    #[arg(long, env = "LYXVO_TIMEOUT", default_value_t = 30)]
    timeout: u64,
    /// Seconds a worker may take to boot.
    #[arg(long, env = "LYXVO_BOOT_TIMEOUT", default_value_t = 20)]
    boot_timeout: u64,
    /// Add Strict-Transport-Security (enable when served over HTTPS).
    #[arg(long, env = "LYXVO_HSTS", default_value_t = false)]
    hsts: bool,
    /// Log every request (method, path, status, time). Off by default: it costs throughput.
    #[arg(long, env = "LYXVO_ACCESS_LOG", default_value_t = false)]
    access_log: bool,
    /// Memory for Lyxvo Edge Cache in MiB (0 turns it off).
    #[arg(long, env = "LYXVO_EDGE_CACHE_MB", default_value_t = 64)]
    edge_cache_mb: usize,
    /// Requests carrying this cookie skip the edge cache (repeatable).
    #[arg(
        long = "edge-bypass-cookie",
        env = "LYXVO_EDGE_BYPASS_COOKIE",
        default_value = "lyxvo_session"
    )]
    edge_bypass_cookies: Vec<String>,
    /// Requests per second per client IP for everything that reaches PHP (0 = no limit).
    /// Route limits come from #[RateLimit] in PHP.
    #[arg(long, env = "LYXVO_RATE_LIMIT", default_value_t = 0)]
    rate_limit: u32,
    /// Run workers without OPcache and JIT (they are on by default).
    #[arg(long, env = "LYXVO_NO_JIT", default_value_t = false)]
    no_jit: bool,
}

struct App {
    pool: Arc<Pool>,
    native: native::Routes,
    guards: guard::Guards,
    edge: Option<Arc<edge::EdgeCache>>,
    control_secret: Option<String>,
    statics: Option<statics::StaticFiles>,
    max_body: usize,
    hsts: bool,
    access_log: bool,
}

/// Parse arguments, start the server and block until it stops.
fn start(native: native::Routes) -> ! {
    tracing_subscriber::fmt()
        .with_env_filter(
            tracing_subscriber::EnvFilter::try_from_env("LYXVO_LOG")
                .unwrap_or_else(|_| "info".into()),
        )
        .with_target(false)
        .init();
    let args = Args::parse();
    let runtime = tokio::runtime::Builder::new_multi_thread()
        .enable_all()
        .build()
        .expect("tokio runtime");
    if let Err(e) = runtime.block_on(run(args, native)) {
        tracing::error!("{e}");
        std::process::exit(1);
    }
    std::process::exit(0);
}

async fn run(args: Args, native: native::Routes) -> Result<(), String> {
    let root = std::fs::canonicalize(&args.root)
        .map_err(|e| format!("root {}: {e}", args.root.display()))?;
    let public = std::fs::canonicalize(root.join(&args.public)).ok();
    let workers = args
        .workers
        .unwrap_or_else(|| 2 * std::thread::available_parallelism().map_or(2, |n| n.get()));
    let (pool, ready) = Pool::start(
        WorkerConfig {
            php: args.php.clone(),
            script: args.script.clone(),
            root: root.clone(),
            max_requests: args.max_requests.max(1),
            request_timeout: Duration::from_secs(args.timeout.max(1)),
            boot_timeout: Duration::from_secs(args.boot_timeout.max(1)),
            php_args: if args.no_jit {
                Vec::new()
            } else {
                // Workers live long, so compiled code and JIT pay off on every request.
                [
                    "opcache.enable_cli=1",
                    "opcache.jit=tracing",
                    "opcache.jit_buffer_size=64M",
                ]
                .into_iter()
                .flat_map(|s| ["-d".to_string(), s.to_string()])
                .collect()
            },
        },
        workers,
    )
    .await?;
    let control_secret = random_hex(32);
    let control_file = root.join("storage/framework/lyxvo-server.json");
    if let Some(secret) = &control_secret {
        write_control_file(&control_file, args.listen, secret);
    }
    let guards = guard::Guards::new(ready.guards.unwrap_or_default(), Some(args.rate_limit));
    if guards.routes() > 0 || args.rate_limit > 0 {
        tracing::info!(
            "guards: {} route rule(s){}",
            guards.routes(),
            if args.rate_limit > 0 {
                format!(", {} req/s per IP", args.rate_limit)
            } else {
                String::new()
            }
        );
    }
    if native.len() > 0 {
        tracing::info!("{} route(s) answered in Rust", native.len());
    }
    let app = Arc::new(App {
        pool,
        native,
        guards,
        edge: (args.edge_cache_mb > 0).then(|| {
            Arc::new(edge::EdgeCache::new(
                args.edge_cache_mb * 1024 * 1024,
                args.edge_bypass_cookies.clone(),
            ))
        }),
        control_secret,
        statics: public.map(statics::StaticFiles::new),
        max_body: args.max_body,
        hsts: args.hsts,
        access_log: args.access_log,
    });

    let listener = TcpListener::bind(args.listen)
        .await
        .map_err(|e| format!("listen {}: {e}", args.listen))?;
    tracing::info!(
        "Lyxvo listening on http://{} with {workers} PHP workers",
        args.listen
    );

    let mut builder = auto::Builder::new(TokioExecutor::new());
    builder
        .http1()
        .timer(TokioTimer::new())
        .header_read_timeout(Duration::from_secs(10))
        .max_buf_size(64 * 1024);
    builder
        .http2()
        .timer(TokioTimer::new())
        .max_concurrent_streams(256);
    let graceful = hyper_util::server::graceful::GracefulShutdown::new();
    let mut shutdown = std::pin::pin!(shutdown_signal());

    loop {
        tokio::select! {
            accepted = listener.accept() => {
                let (stream, peer) = match accepted {
                    Ok(v) => v,
                    Err(e) => { tracing::warn!("accept: {e}"); continue; }
                };
                let _ = stream.set_nodelay(true);
                let app = Arc::clone(&app);
                let svc = service_fn(move |req| handle(Arc::clone(&app), req, peer));
                let conn = builder.serve_connection(TokioIo::new(stream), svc).into_owned();
                let conn = graceful.watch(conn);
                tokio::spawn(async move {
                    if let Err(e) = conn.await {
                        tracing::debug!("connection {peer}: {e}");
                    }
                });
            }
            _ = &mut shutdown => {
                tracing::info!("shutting down; finishing open requests");
                break;
            }
        }
    }
    drop(listener);
    let _ = std::fs::remove_file(&control_file);
    tokio::select! {
        _ = graceful.shutdown() => {}
        _ = tokio::time::sleep(Duration::from_secs(30)) => tracing::warn!("forced shutdown after 30s"),
    }
    Ok(())
}

async fn shutdown_signal() {
    #[cfg(unix)]
    {
        let mut term = tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate())
            .expect("SIGTERM");
        tokio::select! {
            _ = tokio::signal::ctrl_c() => {}
            _ = term.recv() => {}
        }
    }
    #[cfg(not(unix))]
    let _ = tokio::signal::ctrl_c().await;
}

async fn handle(
    app: Arc<App>,
    req: Request<Incoming>,
    peer: SocketAddr,
) -> Result<Response<Body>, std::convert::Infallible> {
    if !app.access_log {
        let mut resp = route(&app, req, peer).await;
        finish_headers(&app, &mut resp);
        return Ok(resp);
    }
    let started = Instant::now();
    let method = req.method().clone();
    let path = req.uri().path().to_string();
    let mut resp = route(&app, req, peer).await;
    finish_headers(&app, &mut resp);
    tracing::info!(
        "{} {} {} {:.1}ms",
        method,
        path,
        resp.status().as_u16(),
        started.elapsed().as_secs_f64() * 1000.0
    );
    Ok(resp)
}

async fn route(app: &App, req: Request<Incoming>, peer: SocketAddr) -> Response<Body> {
    if req.uri().path().starts_with("/_lyxvo/") {
        return control(app, req, peer).await;
    }
    if let Some(files) = &app.statics {
        if matches!(*req.method(), Method::GET | Method::HEAD) {
            if let Some(file) = files.lookup(req.uri().path()).await {
                return statics::serve(&file, req.headers())
                    .await
                    .unwrap_or_else(|_| error(StatusCode::INTERNAL_SERVER_ERROR));
            }
        }
    }

    if let Some(answer) = app
        .guards
        .check(req.method(), req.uri().path(), req.headers(), peer.ip())
    {
        return answer;
    }

    if let Some((handler, params)) = app.native.find(req.method(), req.uri().path()) {
        return native::call(handler, params, req, peer, app.max_body).await;
    }

    let edge_key = app.edge.as_ref().and_then(|edge| {
        edge.applies(req.method(), req.headers()).then(|| {
            let pq = req.uri().path_and_query().map_or("/", |pq| pq.as_str());
            edge::EdgeCache::base_key(req.headers(), pq)
        })
    });
    if let (Some(edge), Some(key)) = (&app.edge, &edge_key) {
        if let Some(hit) = edge.get(key, req.headers()) {
            return from_edge(&hit, req.headers());
        }
    }

    let (parts, body) = req.into_parts();
    if parts
        .headers
        .get(hyper::header::CONTENT_LENGTH)
        .and_then(|v| v.to_str().ok()?.parse::<usize>().ok())
        .is_some_and(|n| n > app.max_body)
    {
        return error(StatusCode::PAYLOAD_TOO_LARGE);
    }
    let body = match Limited::new(body, app.max_body).collect().await {
        Ok(b) => b.to_bytes(),
        Err(e)
            if e.downcast_ref::<http_body_util::LengthLimitError>()
                .is_some() =>
        {
            return error(StatusCode::PAYLOAD_TOO_LARGE);
        }
        Err(_) => return error(StatusCode::BAD_REQUEST),
    };

    let mut headers = Vec::with_capacity(parts.headers.len());
    for (name, value) in &parts.headers {
        // Header values that are not valid UTF-8 are dropped rather than mangled.
        if let Ok(v) = value.to_str() {
            headers.push((name.as_str().to_string(), v.to_string()));
        }
    }
    if let Some(host) = parts.uri.authority() {
        if !parts.headers.contains_key(hyper::header::HOST) {
            headers.push(("host".into(), host.to_string()));
        }
    }
    let wire = WireRequest {
        method: parts.method.as_str().to_string(),
        uri: parts
            .uri
            .path_and_query()
            .map_or_else(|| "/".into(), |pq| pq.as_str().to_string()),
        path: parts.uri.path().to_string(),
        query: parts.uri.query().unwrap_or("").to_string(),
        version: match parts.version {
            hyper::Version::HTTP_2 => "HTTP/2",
            hyper::Version::HTTP_10 => "HTTP/1.0",
            _ => "HTTP/1.1",
        },
        scheme: "http",
        headers,
        remote_addr: peer.to_string(),
    };

    match app.pool.dispatch(&wire, body).await {
        Ok((meta, body)) => {
            let (mut resp, body, internal) = to_response(meta, body);
            if let Some(edge) = &app.edge {
                if let Some(tags) = &internal.purge {
                    edge.purge(tags.split(','));
                }
                if let Some(directive) = internal.cache.as_deref().and_then(edge::Directive::parse)
                {
                    let state = match &edge_key {
                        Some(key) if parts.method == Method::GET => {
                            store(edge, key.clone(), &parts.headers, directive, &resp, body);
                            "MISS"
                        }
                        _ => "BYPASS",
                    };
                    resp.headers_mut()
                        .insert("x-lyxvo-cache", HeaderValue::from_static(state));
                }
            }
            resp
        }
        Err(DispatchError::Busy) => error(StatusCode::SERVICE_UNAVAILABLE),
        Err(DispatchError::Timeout) => error(StatusCode::GATEWAY_TIMEOUT),
        Err(DispatchError::Crashed) => error(StatusCode::BAD_GATEWAY),
    }
}

const HOP_BY_HOP: [&str; 8] = [
    "connection",
    "keep-alive",
    "proxy-connection",
    "transfer-encoding",
    "te",
    "trailer",
    "upgrade",
    "content-length",
];

/// Instructions from PHP to Lyxvo Server; never sent to clients.
#[derive(Default)]
struct Internal {
    cache: Option<String>,
    purge: Option<String>,
}

/// The response, its body bytes (kept for the edge cache) and PHP's instructions.
fn to_response(meta: protocol::WireResponse, body: Bytes) -> (Response<Body>, Bytes, Internal) {
    let status = StatusCode::from_u16(meta.status).unwrap_or(StatusCode::INTERNAL_SERVER_ERROR);
    let mut resp = Response::builder()
        .status(status)
        .body(statics::full(body.clone()))
        .unwrap();
    let mut internal = Internal::default();
    let h = resp.headers_mut();
    for (k, v) in meta.headers {
        let Ok(name) = HeaderName::from_bytes(k.as_bytes()) else {
            continue;
        };
        if HOP_BY_HOP.contains(&name.as_str()) {
            continue;
        }
        if name == edge::DIRECTIVE {
            internal.cache = Some(v);
            continue;
        }
        if name == edge::PURGE {
            internal.purge = Some(v);
            continue;
        }
        // HeaderValue rejects CR/LF, so a worker cannot split a response.
        if let Ok(value) = HeaderValue::from_str(&v) {
            h.append(name, value);
        }
    }
    (resp, body, internal)
}

/// Keep a PHP answer in the edge cache, compressing it in the background.
fn store(
    edge: &Arc<edge::EdgeCache>,
    key: String,
    req_headers: &hyper::HeaderMap,
    directive: edge::Directive,
    resp: &Response<Body>,
    body: Bytes,
) {
    let headers: Vec<(HeaderName, HeaderValue)> = resp
        .headers()
        .iter()
        .map(|(k, v)| (k.clone(), v.clone()))
        .collect();
    let status = resp.status();
    if !edge::storable(status, &headers) {
        return;
    }
    let compress = body.len() >= 512
        && resp
            .headers()
            .get(hyper::header::CONTENT_TYPE)
            .and_then(|v| v.to_str().ok())
            .is_some_and(|ct| statics::compressible(ct.split(';').next().unwrap_or("").trim()));
    let mut vary_headers = hyper::HeaderMap::new();
    for name in &directive.vary {
        if let (Ok(n), Some(v)) = (
            HeaderName::from_bytes(name.as_bytes()),
            req_headers.get(name.as_str()),
        ) {
            vary_headers.insert(n, v.clone());
        }
    }
    let edge = Arc::clone(edge);
    tokio::task::spawn_blocking(move || {
        let (gzip, br) = if compress {
            (
                statics::gzip(&body).filter(|z| z.len() < body.len()),
                statics::brotli(&body).filter(|z| z.len() < body.len()),
            )
        } else {
            (None, None)
        };
        edge.put(
            &key,
            &vary_headers,
            &directive,
            edge::Answer {
                status,
                headers,
                body,
                gzip,
                br,
            },
        );
    });
}

/// Answer from the edge cache, picking brotli or gzip when the client takes it.
fn from_edge(hit: &edge::Entry, req_headers: &hyper::HeaderMap) -> Response<Body> {
    let accept = req_headers
        .get(hyper::header::ACCEPT_ENCODING)
        .and_then(|v| v.to_str().ok())
        .unwrap_or("");
    let (body, encoding) = match (&hit.br, &hit.gzip) {
        (Some(br), _) if statics::accepts(accept, "br") => (br.clone(), Some("br")),
        (_, Some(gz)) if statics::accepts(accept, "gzip") => (gz.clone(), Some("gzip")),
        _ => (hit.body.clone(), None),
    };
    let mut resp = Response::builder()
        .status(hit.status)
        .body(statics::full(body))
        .unwrap();
    let h = resp.headers_mut();
    for (k, v) in &hit.headers {
        h.append(k.clone(), v.clone());
    }
    if let Some(e) = encoding {
        h.insert(hyper::header::CONTENT_ENCODING, HeaderValue::from_static(e));
    }
    if hit.gzip.is_some() || hit.br.is_some() {
        h.append(
            hyper::header::VARY,
            HeaderValue::from_static("accept-encoding"),
        );
    }
    h.insert(hyper::header::AGE, HeaderValue::from(hit.age()));
    h.insert("x-lyxvo-cache", HeaderValue::from_static("HIT"));
    resp
}

/// `POST /_lyxvo/purge` with `x-lyxvo-secret`, from this machine only.
/// Everything else under /_lyxvo/ looks like it does not exist.
async fn control(app: &App, req: Request<Incoming>, peer: SocketAddr) -> Response<Body> {
    let authorized = peer.ip().is_loopback()
        && req.method() == Method::POST
        && req.uri().path() == "/_lyxvo/purge"
        && app.control_secret.as_deref().is_some_and(|secret| {
            req.headers()
                .get("x-lyxvo-secret")
                .is_some_and(|given| constant_time_eq(given.as_bytes(), secret.as_bytes()))
        });
    if !authorized {
        return error(StatusCode::NOT_FOUND);
    }
    let body = match Limited::new(req.into_body(), 64 * 1024).collect().await {
        Ok(b) => b.to_bytes(),
        Err(_) => return error(StatusCode::BAD_REQUEST),
    };
    let tags = String::from_utf8_lossy(&body);
    let purged = app.edge.as_ref().map_or(0, |e| e.purge(tags.split(',')));
    Response::builder()
        .header(hyper::header::CONTENT_TYPE, "application/json")
        .body(statics::full(format!("{{\"purged\":{purged}}}")))
        .unwrap()
}

fn constant_time_eq(a: &[u8], b: &[u8]) -> bool {
    a.len() == b.len() && a.iter().zip(b).fold(0u8, |acc, (x, y)| acc | (x ^ y)) == 0
}

fn random_hex(n: usize) -> Option<String> {
    use std::io::Read;
    let mut buf = vec![0u8; n];
    std::fs::File::open("/dev/urandom")
        .ok()?
        .read_exact(&mut buf)
        .ok()?;
    Some(buf.iter().map(|b| format!("{b:02x}")).collect())
}

/// Tell PHP (CLI, queue workers) how to purge the edge cache. Readable by the owner only.
fn write_control_file(path: &std::path::Path, listen: SocketAddr, secret: &str) {
    let port = listen.port();
    let host = if listen.is_ipv6() {
        "[::1]"
    } else {
        "127.0.0.1"
    };
    let json = format!(
        "{{\"purge_url\":\"http://{host}:{port}/_lyxvo/purge\",\"secret\":\"{secret}\",\"pid\":{}}}\n",
        std::process::id()
    );
    if let Some(dir) = path.parent() {
        let _ = std::fs::create_dir_all(dir);
    }
    let tmp = path.with_extension("json.tmp");
    let mut opts = std::fs::OpenOptions::new();
    opts.write(true).create(true).truncate(true);
    #[cfg(unix)]
    std::os::unix::fs::OpenOptionsExt::mode(&mut opts, 0o600);
    let written = opts
        .open(&tmp)
        .and_then(|mut f| std::io::Write::write_all(&mut f, json.as_bytes()))
        .and_then(|()| std::fs::rename(&tmp, path));
    if let Err(e) = written {
        tracing::warn!(
            "cannot write {}: {e} (edge cache purges from the CLI will not work)",
            path.display()
        );
    }
}

fn error(status: StatusCode) -> Response<Body> {
    let text = format!(
        "{} {}\n",
        status.as_u16(),
        status.canonical_reason().unwrap_or("")
    );
    Response::builder()
        .status(status)
        .header(hyper::header::CONTENT_TYPE, "text/plain; charset=utf-8")
        .body(statics::full(text))
        .unwrap()
}

fn finish_headers(app: &App, resp: &mut Response<Body>) {
    let h = resp.headers_mut();
    let defaults: [(&str, &str); 4] = [
        ("x-content-type-options", "nosniff"),
        ("x-frame-options", "SAMEORIGIN"),
        ("referrer-policy", "strict-origin-when-cross-origin"),
        ("cross-origin-opener-policy", "same-origin"),
    ];
    for (k, v) in defaults {
        if !h.contains_key(k) {
            h.insert(HeaderName::from_static(k), HeaderValue::from_static(v));
        }
    }
    if app.hsts && !h.contains_key("strict-transport-security") {
        h.insert(
            HeaderName::from_static("strict-transport-security"),
            HeaderValue::from_static("max-age=31536000; includeSubDomains"),
        );
    }
    h.insert(hyper::header::SERVER, HeaderValue::from_static("lyxvo"));
    h.remove("x-powered-by");
}
