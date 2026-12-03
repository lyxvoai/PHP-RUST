//! Wire protocol between the Rust server and PHP workers.
//!
//! Every message is two frames over the worker's stdin/stdout:
//! `[u32 big-endian length][JSON meta]` then `[u32 big-endian length][raw body]`.
//! On start a worker sends a single JSON frame: `{"ready":true,...}`.
//! See `docs/PROTOCOL.md`.

use serde::{Deserialize, Serialize};
use std::io;
use tokio::io::{AsyncRead, AsyncReadExt, AsyncWrite, AsyncWriteExt};

/// Upper bound for one JSON meta frame.
pub const MAX_META: usize = 4 * 1024 * 1024;
/// Upper bound for one body frame.
pub const MAX_BODY: usize = 512 * 1024 * 1024;

#[derive(Debug, Serialize)]
pub struct WireRequest {
    pub method: String,
    pub uri: String,
    pub path: String,
    pub query: String,
    pub version: &'static str,
    pub scheme: &'static str,
    pub headers: Vec<(String, String)>,
    pub remote_addr: String,
}

#[derive(Debug, Deserialize)]
pub struct WireResponse {
    pub status: u16,
    #[serde(default)]
    pub headers: Vec<(String, String)>,
}

#[derive(Debug, Deserialize)]
pub struct Ready {
    pub ready: bool,
    #[serde(default)]
    pub php: String,
    #[serde(default)]
    pub lyxvo: String,
    #[serde(default)]
    pub native: bool,
    #[serde(default)]
    pub warnings: Vec<String>,
    /// Rules Rust enforces before PHP: see `Application::guards()`.
    #[serde(default)]
    pub guards: Option<GuardSpec>,
}

#[derive(Debug, Deserialize, Default)]
pub struct GuardSpec {
    #[serde(default)]
    pub routes: Vec<GuardRoute>,
    #[serde(default)]
    pub login_path: String,
    #[serde(default)]
    pub session_cookie: String,
}

#[derive(Debug, Deserialize)]
pub struct GuardRoute {
    pub methods: Vec<String>,
    pub path: String,
    #[serde(default)]
    pub limit: Option<Limit>,
    #[serde(default)]
    pub auth: bool,
}

#[derive(Debug, Deserialize, Clone, Copy)]
pub struct Limit {
    pub max: u32,
    pub per: u64,
}

pub async fn write_frame<W: AsyncWrite + Unpin>(w: &mut W, data: &[u8]) -> io::Result<()> {
    let len = u32::try_from(data.len())
        .map_err(|_| io::Error::new(io::ErrorKind::InvalidInput, "frame too large"))?;
    w.write_all(&len.to_be_bytes()).await?;
    w.write_all(data).await
}

pub async fn read_frame<R: AsyncRead + Unpin>(r: &mut R, max: usize) -> io::Result<Vec<u8>> {
    let mut len = [0u8; 4];
    r.read_exact(&mut len).await?;
    let len = u32::from_be_bytes(len) as usize;
    if len > max {
        return Err(io::Error::new(
            io::ErrorKind::InvalidData,
            format!("frame of {len} bytes exceeds {max}"),
        ));
    }
    let mut buf = vec![0u8; len];
    r.read_exact(&mut buf).await?;
    Ok(buf)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[tokio::test]
    async fn frame_roundtrip_and_limit() {
        let mut buf = Vec::new();
        write_frame(&mut buf, b"hello").await.unwrap();
        assert_eq!(&buf[..4], &[0, 0, 0, 5]);
        let mut r = &buf[..];
        assert_eq!(read_frame(&mut r, 10).await.unwrap(), b"hello");
        let mut r = &buf[..];
        assert!(read_frame(&mut r, 4).await.is_err());
    }
}
