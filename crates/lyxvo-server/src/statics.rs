//! Static files from the public directory, served without touching PHP.
//!
//! Files up to [`MAX_CACHED`] bytes are kept in memory together with
//! gzip and brotli versions of compressible types, so a hit costs no system
//! call. Entries are checked against the disk at most once per
//! [`REVALIDATE`]. Paths that are not files are remembered too, so requests
//! for PHP routes skip the file system entirely.

use bytes::Bytes;
use futures_util::TryStreamExt;
use http_body_util::{BodyExt, StreamBody, combinators::BoxBody};
use hyper::body::Frame;
use hyper::header::{
    ACCEPT_ENCODING, CACHE_CONTROL, CONTENT_ENCODING, CONTENT_LENGTH, CONTENT_TYPE, ETAG,
    HeaderValue, IF_NONE_MATCH, VARY,
};
use hyper::{HeaderMap, Response, StatusCode};
use percent_encoding::percent_decode_str;
use std::collections::HashMap;
use std::io::{self, Write};
use std::path::{Component, Path, PathBuf};
use std::sync::{Arc, RwLock};
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};
use tokio_util::io::ReaderStream;

pub type Body = BoxBody<Bytes, io::Error>;

/// Largest file kept in memory; bigger files are streamed from disk.
pub const MAX_CACHED: u64 = 1024 * 1024;
/// How long a cached answer is trusted before the disk is checked again.
const REVALIDATE: Duration = Duration::from_secs(1);
/// Upper bound on remembered paths (cleared when reached).
const MAX_ENTRIES: usize = 10_000;
/// Smallest body worth compressing.
const MIN_COMPRESS: usize = 512;

/// A file ready to send.
pub struct Cached {
    real: PathBuf,
    mtime: SystemTime,
    len: u64,
    etag: HeaderValue,
    mime: HeaderValue,
    /// None for files larger than MAX_CACHED (streamed).
    body: Option<Bytes>,
    gzip: Option<Bytes>,
    br: Option<Bytes>,
}

enum Entry {
    File(Arc<Cached>),
    Missing,
}

struct Slot {
    entry: Entry,
    checked: Instant,
}

pub struct StaticFiles {
    root: PathBuf,
    entries: RwLock<HashMap<String, Slot>>,
}

impl StaticFiles {
    pub fn new(root: PathBuf) -> Self {
        Self {
            root,
            entries: RwLock::new(HashMap::new()),
        }
    }

    /// The file for a request path, or None when it is not a servable file.
    pub async fn lookup(&self, url_path: &str) -> Option<Arc<Cached>> {
        if let Some(found) = self.fresh(url_path) {
            return found;
        }
        let found = match resolve(&self.root, url_path).await {
            Some(real) => self.load(url_path, real).await,
            None => None,
        };
        let mut map = self.entries.write().unwrap_or_else(|e| e.into_inner());
        if map.len() >= MAX_ENTRIES {
            map.clear();
        }
        map.insert(
            url_path.to_string(),
            Slot {
                entry: found.clone().map_or(Entry::Missing, Entry::File),
                checked: Instant::now(),
            },
        );
        found
    }

    /// A cached answer that is still trusted: Some(Some(file)), Some(None) for "not a file".
    fn fresh(&self, url_path: &str) -> Option<Option<Arc<Cached>>> {
        let map = self.entries.read().unwrap_or_else(|e| e.into_inner());
        let slot = map.get(url_path)?;
        if slot.checked.elapsed() > REVALIDATE {
            return None;
        }
        Some(match &slot.entry {
            Entry::File(f) => Some(Arc::clone(f)),
            Entry::Missing => None,
        })
    }

    async fn load(&self, url_path: &str, real: PathBuf) -> Option<Arc<Cached>> {
        let meta = tokio::fs::metadata(&real).await.ok()?;
        let mtime = meta.modified().unwrap_or(UNIX_EPOCH);
        // Unchanged since the last load: keep the bytes we already have.
        if let Some(Slot {
            entry: Entry::File(old),
            ..
        }) = self
            .entries
            .read()
            .unwrap_or_else(|e| e.into_inner())
            .get(url_path)
        {
            if old.real == real && old.mtime == mtime && old.len == meta.len() {
                return Some(Arc::clone(old));
            }
        }
        let secs = mtime.duration_since(UNIX_EPOCH).map_or(0, |d| d.as_secs());
        let mime = mime_guess::from_path(&real).first_or_octet_stream();
        let mut cached = Cached {
            etag: HeaderValue::from_str(&format!("\"{:x}-{:x}\"", secs, meta.len())).ok()?,
            mime: HeaderValue::from_str(mime.as_ref()).ok()?,
            real,
            mtime,
            len: meta.len(),
            body: None,
            gzip: None,
            br: None,
        };
        if meta.len() <= MAX_CACHED {
            let bytes = Bytes::from(tokio::fs::read(&cached.real).await.ok()?);
            if bytes.len() >= MIN_COMPRESS && compressible(mime.essence_str()) {
                let input = bytes.clone();
                let (gzip, br) =
                    tokio::task::spawn_blocking(move || (gzip(&input), brotli(&input)))
                        .await
                        .ok()?;
                // Only keep encodings that actually save space.
                cached.gzip = gzip.filter(|z| z.len() < bytes.len());
                cached.br = br.filter(|z| z.len() < bytes.len());
            }
            cached.len = bytes.len() as u64;
            cached.body = Some(bytes);
        }
        Some(Arc::new(cached))
    }
}

/// Resolve a request path to a file inside `root`, refusing anything that
/// could leave it: `..`, hidden files (`.env`, `.git`), backslashes, NUL
/// bytes, symlinks pointing outside, and PHP sources.
pub async fn resolve(root: &Path, url_path: &str) -> Option<PathBuf> {
    let decoded = percent_decode_str(url_path).decode_utf8().ok()?;
    if decoded.contains('\0') || decoded.contains('\\') {
        return None;
    }
    let rel = decoded.trim_start_matches('/');
    if rel.is_empty() {
        return None;
    }
    let mut out = root.to_path_buf();
    for comp in Path::new(rel).components() {
        match comp {
            Component::Normal(s) => {
                let s = s.to_str()?;
                if s.starts_with('.') {
                    return None;
                }
                out.push(s);
            }
            _ => return None,
        }
    }
    if out
        .extension()
        .is_some_and(|e| e.eq_ignore_ascii_case("php") || e.eq_ignore_ascii_case("phar"))
    {
        return None;
    }
    let real = tokio::fs::canonicalize(&out).await.ok()?;
    if !real.starts_with(root) {
        return None;
    }
    let meta = tokio::fs::metadata(&real).await.ok()?;
    meta.is_file().then_some(real)
}

pub async fn serve(file: &Cached, req_headers: &HeaderMap) -> io::Result<Response<Body>> {
    let builder = Response::builder()
        .header(ETAG, file.etag.clone())
        .header(CACHE_CONTROL, "public, max-age=0, must-revalidate");
    let builder = if file.gzip.is_some() || file.br.is_some() {
        builder.header(VARY, "accept-encoding")
    } else {
        builder
    };
    if req_headers
        .get(IF_NONE_MATCH)
        .and_then(|v| v.to_str().ok())
        .is_some_and(|v| {
            let etag = file.etag.to_str().unwrap_or("");
            v.split(',').any(|t| t.trim() == etag || t.trim() == "*")
        })
    {
        return Ok(builder
            .status(StatusCode::NOT_MODIFIED)
            .body(empty())
            .unwrap());
    }
    let builder = builder.header(CONTENT_TYPE, file.mime.clone());
    let Some(body) = &file.body else {
        let f = tokio::fs::File::open(&file.real).await?;
        let len = f.metadata().await?.len();
        let stream = ReaderStream::new(f).map_ok(Frame::data);
        return Ok(builder
            .header(CONTENT_LENGTH, len)
            .body(BodyExt::boxed(StreamBody::new(stream)))
            .unwrap());
    };
    let accept = req_headers
        .get(ACCEPT_ENCODING)
        .and_then(|v| v.to_str().ok())
        .unwrap_or("");
    let (bytes, encoding) = match (&file.br, &file.gzip) {
        (Some(br), _) if accepts(accept, "br") => (br.clone(), Some("br")),
        (_, Some(gz)) if accepts(accept, "gzip") => (gz.clone(), Some("gzip")),
        _ => (body.clone(), None),
    };
    let builder = match encoding {
        Some(e) => builder.header(CONTENT_ENCODING, e),
        None => builder,
    };
    Ok(builder
        .header(CONTENT_LENGTH, bytes.len())
        .body(full(bytes))
        .unwrap())
}

/// Whether an Accept-Encoding header allows `coding` (q=0 means no).
pub fn accepts(header: &str, coding: &str) -> bool {
    header.split(',').any(|part| {
        let mut it = part.split(';');
        let name = it.next().unwrap_or("").trim();
        if !name.eq_ignore_ascii_case(coding) && name != "*" {
            return false;
        }
        !it.any(|p| {
            let p = p.trim();
            p.strip_prefix("q=")
                .and_then(|q| q.trim().parse::<f32>().ok())
                .is_some_and(|q| q <= 0.0)
        })
    })
}

pub fn compressible(mime: &str) -> bool {
    mime.starts_with("text/")
        || matches!(
            mime,
            "application/json"
                | "application/javascript"
                | "application/xml"
                | "application/manifest+json"
                | "application/wasm"
                | "image/svg+xml"
        )
        || mime.ends_with("+json")
        || mime.ends_with("+xml")
}

pub fn gzip(input: &[u8]) -> Option<Bytes> {
    let mut enc = flate2::write::GzEncoder::new(Vec::new(), flate2::Compression::new(6));
    enc.write_all(input).ok()?;
    enc.finish().ok().map(Bytes::from)
}

pub fn brotli(input: &[u8]) -> Option<Bytes> {
    let mut out = Vec::new();
    {
        let mut enc = brotli::CompressorWriter::new(&mut out, 4096, 9, 22);
        enc.write_all(input).ok()?;
    }
    Some(Bytes::from(out))
}

pub fn empty() -> Body {
    http_body_util::Empty::new()
        .map_err(|never| match never {})
        .boxed()
}

pub fn full(b: impl Into<Bytes>) -> Body {
    http_body_util::Full::new(b.into())
        .map_err(|never| match never {})
        .boxed()
}

#[cfg(test)]
mod tests {
    use super::*;

    fn temp(name: &str) -> PathBuf {
        let dir = std::env::temp_dir().join(format!("lyxvo-static-{name}-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&dir);
        std::fs::create_dir_all(dir.join("css")).unwrap();
        std::fs::canonicalize(&dir).unwrap()
    }

    #[tokio::test]
    async fn refuses_escapes_and_hidden_files() {
        let root = temp("escape");
        std::fs::write(root.join("css/app.css"), "body{}").unwrap();
        std::fs::write(root.join(".env"), "SECRET=1").unwrap();
        std::fs::write(root.join("index.php"), "<?php").unwrap();
        assert!(resolve(&root, "/css/app.css").await.is_some());
        assert!(resolve(&root, "/css/%61pp.css").await.is_some());
        for bad in [
            "/.env",
            "/%2eenv",
            "/../etc/passwd",
            "/css/..%2f..%2fetc/passwd",
            "/index.php",
            "/INDEX.PHP",
            "/css",
            "/",
            "/a%00b",
            "/css\\app.css",
        ] {
            assert!(resolve(&root, bad).await.is_none(), "{bad} must be refused");
        }
        let files = StaticFiles::new(root.clone());
        assert!(files.lookup("/.env").await.is_none());
        assert!(files.lookup("/.env").await.is_none(), "cached refusal");
        std::fs::remove_dir_all(root).unwrap();
    }

    #[tokio::test]
    async fn caches_compresses_and_notices_changes() {
        let root = temp("cache");
        let css = "body { color: red; }\n".repeat(100);
        std::fs::write(root.join("css/app.css"), &css).unwrap();
        let files = StaticFiles::new(root.clone());

        let f = files.lookup("/css/app.css").await.unwrap();
        assert_eq!(f.body.as_deref(), Some(css.as_bytes()));
        assert!(f.br.as_ref().unwrap().len() < css.len() / 4);
        assert!(f.gzip.as_ref().unwrap().len() < css.len() / 4);

        let mut h = HeaderMap::new();
        h.insert(ACCEPT_ENCODING, HeaderValue::from_static("gzip, br;q=0"));
        let resp = serve(&f, &h).await.unwrap();
        assert_eq!(resp.headers()[CONTENT_ENCODING], "gzip");
        assert_eq!(resp.headers()[VARY], "accept-encoding");
        let plain = serve(&f, &HeaderMap::new()).await.unwrap();
        assert!(plain.headers().get(CONTENT_ENCODING).is_none());
        assert_eq!(
            plain.headers()[CONTENT_LENGTH],
            css.len().to_string().as_str()
        );

        h.insert(IF_NONE_MATCH, f.etag.clone());
        assert_eq!(
            serve(&f, &h).await.unwrap().status(),
            StatusCode::NOT_MODIFIED
        );

        // A missing path is remembered, then noticed once it appears.
        assert!(files.lookup("/new.txt").await.is_none());
        std::fs::write(root.join("new.txt"), "hi").unwrap();
        assert!(
            files.lookup("/new.txt").await.is_none(),
            "trusted for a moment"
        );
        tokio::time::sleep(REVALIDATE + Duration::from_millis(50)).await;
        assert!(files.lookup("/new.txt").await.is_some());
        std::fs::remove_dir_all(root).unwrap();
    }

    #[test]
    fn accept_encoding() {
        assert!(accepts("gzip, deflate, br", "br"));
        assert!(accepts("*", "gzip"));
        assert!(!accepts("gzip;q=0", "gzip"));
        assert!(!accepts("deflate", "gzip"));
        assert!(accepts("GZIP; q=0.5", "gzip"));
    }
}
