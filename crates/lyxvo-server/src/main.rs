//! Lyxvo Server (`lyxvo-server`): the Lyxvo application server.
//!
//! Rust handles the network (HTTP/1.1 and HTTP/2, keep-alive, timeouts, body
//! limits, static files, security headers); PHP workers that stay in memory
//! run the application. Start it with `php lyxvo serve` or directly:
//!
//! ```text
//! lyxvo-server --root . --listen 0.0.0.0:8080 --workers 8
//! ```

mod pool;
mod protocol;
mod statics;

use bytes::Bytes;
use clap::Parser;
use http_body_util::{BodyExt, Limited};
use hyper::body::Incoming;
use hyper::header::{HeaderName, HeaderValue};
use hyper::service::service_fn;
use hyper::{Method, Request, Response, StatusCode};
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
    /// Run workers without OPcache and JIT (they are on by default).
    #[arg(long, env = "LYXVO_NO_JIT", default_value_t = false)]
    no_jit: bool,
}

struct App {
    pool: Arc<Pool>,
    statics: Option<statics::StaticFiles>,
    max_body: usize,
    hsts: bool,
    access_log: bool,
}

#[tokio::main]
async fn main() {
    tracing_subscriber::fmt()
        .with_env_filter(
            tracing_subscriber::EnvFilter::try_from_env("LYXVO_LOG")
                .unwrap_or_else(|_| "info".into()),
        )
        .with_target(false)
        .init();
    if let Err(e) = run(Args::parse()).await {
        tracing::error!("{e}");
        std::process::exit(1);
    }
}

async fn run(args: Args) -> Result<(), String> {
    let root = std::fs::canonicalize(&args.root)
        .map_err(|e| format!("root {}: {e}", args.root.display()))?;
    let public = std::fs::canonicalize(root.join(&args.public)).ok();
    let workers = args
        .workers
        .unwrap_or_else(|| 2 * std::thread::available_parallelism().map_or(2, |n| n.get()));
    let pool = Pool::start(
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
    let app = Arc::new(App {
        pool,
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
    if let Some(files) = &app.statics {
        if matches!(*req.method(), Method::GET | Method::HEAD) {
            if let Some(file) = files.lookup(req.uri().path()).await {
                return statics::serve(&file, req.headers())
                    .await
                    .unwrap_or_else(|_| error(StatusCode::INTERNAL_SERVER_ERROR));
            }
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
        Ok((meta, body)) => to_response(meta, body),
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

fn to_response(meta: protocol::WireResponse, body: Bytes) -> Response<Body> {
    let status = StatusCode::from_u16(meta.status).unwrap_or(StatusCode::INTERNAL_SERVER_ERROR);
    let mut resp = Response::builder()
        .status(status)
        .body(statics::full(body))
        .unwrap();
    let h = resp.headers_mut();
    for (k, v) in meta.headers {
        let Ok(name) = HeaderName::from_bytes(k.as_bytes()) else {
            continue;
        };
        if HOP_BY_HOP.contains(&name.as_str()) {
            continue;
        }
        // HeaderValue rejects CR/LF, so a worker cannot split a response.
        if let Ok(value) = HeaderValue::from_str(&v) {
            h.append(name, value);
        }
    }
    resp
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
