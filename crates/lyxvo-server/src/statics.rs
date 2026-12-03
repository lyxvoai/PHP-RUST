//! Static files from the public directory, served without touching PHP.

use bytes::Bytes;
use futures_util::TryStreamExt;
use http_body_util::{BodyExt, StreamBody, combinators::BoxBody};
use hyper::body::Frame;
use hyper::header::{CACHE_CONTROL, CONTENT_LENGTH, CONTENT_TYPE, ETAG, IF_NONE_MATCH};
use hyper::{HeaderMap, Response, StatusCode};
use percent_encoding::percent_decode_str;
use std::io;
use std::path::{Component, Path, PathBuf};
use std::time::UNIX_EPOCH;
use tokio_util::io::ReaderStream;

pub type Body = BoxBody<Bytes, io::Error>;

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

pub async fn serve(path: &Path, req_headers: &HeaderMap) -> io::Result<Response<Body>> {
    let file = tokio::fs::File::open(path).await?;
    let meta = file.metadata().await?;
    let mtime = meta
        .modified()
        .ok()
        .and_then(|t| t.duration_since(UNIX_EPOCH).ok())
        .map_or(0, |d| d.as_secs());
    let etag = format!("\"{:x}-{:x}\"", mtime, meta.len());
    let mime = mime_guess::from_path(path).first_or_octet_stream();
    let builder = Response::builder()
        .header(ETAG, &etag)
        .header(CACHE_CONTROL, "public, max-age=0, must-revalidate");
    if req_headers
        .get(IF_NONE_MATCH)
        .and_then(|v| v.to_str().ok())
        .is_some_and(|v| v.split(',').any(|t| t.trim() == etag || t.trim() == "*"))
    {
        return Ok(builder
            .status(StatusCode::NOT_MODIFIED)
            .body(empty())
            .unwrap());
    }
    let stream = ReaderStream::new(file).map_ok(Frame::data);
    Ok(builder
        .header(CONTENT_TYPE, mime.as_ref())
        .header(CONTENT_LENGTH, meta.len())
        .body(BodyExt::boxed(StreamBody::new(stream)))
        .unwrap())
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

    #[tokio::test]
    async fn refuses_escapes_and_hidden_files() {
        let dir = std::env::temp_dir().join(format!("lyxvo-static-{}", std::process::id()));
        std::fs::create_dir_all(dir.join("css")).unwrap();
        std::fs::write(dir.join("css/app.css"), "body{}").unwrap();
        std::fs::write(dir.join(".env"), "SECRET=1").unwrap();
        std::fs::write(dir.join("index.php"), "<?php").unwrap();
        let root = std::fs::canonicalize(&dir).unwrap();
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
        std::fs::remove_dir_all(dir).unwrap();
    }
}
