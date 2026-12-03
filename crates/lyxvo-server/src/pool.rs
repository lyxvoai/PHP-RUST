//! Pool of persistent PHP worker processes.
//!
//! Each worker boots the application once and then serves requests one at a
//! time over stdin/stdout. A worker is replaced after `max_requests`, after a
//! timeout, or when it crashes, so a leak or a fatal error never takes the
//! server down.

use crate::protocol::{self, MAX_BODY, MAX_META, Ready, WireRequest, WireResponse};
use bytes::Bytes;
use std::path::PathBuf;
use std::process::Stdio;
use std::sync::Arc;
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::Duration;
use tokio::io::{AsyncWriteExt, BufReader, BufWriter};
use tokio::process::{Child, ChildStdin, ChildStdout, Command};
use tokio::time::timeout;

#[derive(Debug, Clone)]
pub struct WorkerConfig {
    pub php: String,
    pub script: PathBuf,
    pub root: PathBuf,
    pub max_requests: u64,
    pub request_timeout: Duration,
    pub boot_timeout: Duration,
    /// Extra `php` arguments placed before the script (OPcache/JIT settings).
    pub php_args: Vec<String>,
}

pub struct Worker {
    id: u64,
    _child: Child,
    stdin: BufWriter<ChildStdin>,
    stdout: BufReader<ChildStdout>,
    served: u64,
}

#[derive(Debug)]
pub enum DispatchError {
    /// No worker became free in time.
    Busy,
    /// The worker did not answer within the request timeout.
    Timeout,
    /// The worker died or sent a malformed reply.
    Crashed,
}

static NEXT_ID: AtomicU64 = AtomicU64::new(1);

impl Worker {
    pub async fn spawn(cfg: &WorkerConfig) -> Result<(Self, Ready), String> {
        let id = NEXT_ID.fetch_add(1, Ordering::Relaxed);
        let mut child = Command::new(&cfg.php)
            .args(&cfg.php_args)
            .arg(&cfg.script)
            .arg("worker")
            .current_dir(&cfg.root)
            .env("LYXVO_WORKER", "1")
            .env("LYXVO_WORKER_ID", id.to_string())
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .stderr(Stdio::inherit())
            .kill_on_drop(true)
            .spawn()
            .map_err(|e| format!("cannot start `{} {}`: {e}", cfg.php, cfg.script.display()))?;
        let stdin = BufWriter::new(child.stdin.take().expect("piped stdin"));
        let mut stdout = BufReader::new(child.stdout.take().expect("piped stdout"));
        let frame = timeout(
            cfg.boot_timeout,
            protocol::read_frame(&mut stdout, MAX_META),
        )
        .await
        .map_err(|_| {
            format!(
                "worker {id} did not report ready within {:?}",
                cfg.boot_timeout
            )
        })?
        .map_err(|e| {
            format!("worker {id} exited during boot ({e}); see the error printed above")
        })?;
        let ready: Ready = serde_json::from_slice(&frame)
            .map_err(|e| format!("worker {id}: bad ready frame: {e}"))?;
        if !ready.ready {
            return Err(format!("worker {id} reported not ready"));
        }
        Ok((
            Self {
                id,
                _child: child,
                stdin,
                stdout,
                served: 0,
            },
            ready,
        ))
    }

    async fn call(&mut self, meta: &[u8], body: &[u8]) -> std::io::Result<(WireResponse, Bytes)> {
        protocol::write_frame(&mut self.stdin, meta).await?;
        protocol::write_frame(&mut self.stdin, body).await?;
        self.stdin.flush().await?;
        let meta = protocol::read_frame(&mut self.stdout, MAX_META).await?;
        let body = protocol::read_frame(&mut self.stdout, MAX_BODY).await?;
        let resp: WireResponse = serde_json::from_slice(&meta)
            .map_err(|e| std::io::Error::new(std::io::ErrorKind::InvalidData, e))?;
        Ok((resp, Bytes::from(body)))
    }
}

pub struct Pool {
    tx: async_channel::Sender<Worker>,
    rx: async_channel::Receiver<Worker>,
    cfg: Arc<WorkerConfig>,
}

impl Pool {
    /// Start `size` workers. Fails if the first one cannot boot, so a broken
    /// application is reported at start-up instead of on the first request.
    pub async fn start(cfg: WorkerConfig, size: usize) -> Result<(Arc<Self>, Ready), String> {
        let size = size.max(1);
        let (tx, rx) = async_channel::bounded(size);
        let cfg = Arc::new(cfg);
        let (first, ready) = Worker::spawn(&cfg).await?;
        tracing::info!(php = %ready.php, lyxvo = %ready.lyxvo, native = ready.native, "PHP worker ready");
        for w in &ready.warnings {
            tracing::warn!("{w}");
        }
        tx.send(first).await.map_err(|e| e.to_string())?;
        let pool = Arc::new(Self { tx, rx, cfg });
        for _ in 1..size {
            pool.respawn();
        }
        Ok((pool, ready))
    }

    fn respawn(self: &Arc<Self>) {
        let pool = Arc::clone(self);
        tokio::spawn(async move {
            let mut backoff = Duration::from_millis(100);
            loop {
                match Worker::spawn(&pool.cfg).await {
                    Ok((w, _)) => {
                        let _ = pool.tx.send(w).await;
                        return;
                    }
                    Err(e) => {
                        tracing::error!("{e}; retrying in {backoff:?}");
                        tokio::time::sleep(backoff).await;
                        backoff = (backoff * 2).min(Duration::from_secs(5));
                    }
                }
            }
        });
    }

    /// Send a request to a free worker.
    ///
    /// The exchange runs in its own task: when the client goes away and this
    /// future is dropped, the worker still finishes the request and returns
    /// to the pool instead of being lost.
    pub async fn dispatch(
        self: &Arc<Self>,
        req: &WireRequest,
        body: Bytes,
    ) -> Result<(WireResponse, Bytes), DispatchError> {
        let meta = serde_json::to_vec(req).map_err(|_| DispatchError::Crashed)?;
        let pool = Arc::clone(self);
        tokio::spawn(async move { pool.exchange(meta, body).await })
            .await
            .unwrap_or(Err(DispatchError::Crashed))
    }

    async fn exchange(
        self: &Arc<Self>,
        meta: Vec<u8>,
        body: Bytes,
    ) -> Result<(WireResponse, Bytes), DispatchError> {
        let mut worker = timeout(self.cfg.request_timeout, self.rx.recv())
            .await
            .map_err(|_| DispatchError::Busy)?
            .map_err(|_| DispatchError::Busy)?;
        match timeout(self.cfg.request_timeout, worker.call(&meta, &body)).await {
            Ok(Ok(out)) => {
                worker.served += 1;
                if worker.served >= self.cfg.max_requests {
                    tracing::debug!(
                        worker = worker.id,
                        "recycling worker after {} requests",
                        worker.served
                    );
                    drop(worker);
                    self.respawn();
                } else {
                    let _ = self.tx.send(worker).await;
                }
                Ok(out)
            }
            Ok(Err(e)) => {
                tracing::error!(worker = worker.id, "worker failed: {e}");
                drop(worker);
                self.respawn();
                Err(DispatchError::Crashed)
            }
            Err(_) => {
                tracing::error!(
                    worker = worker.id,
                    "worker timed out after {:?}; restarting it",
                    self.cfg.request_timeout
                );
                drop(worker);
                self.respawn();
                Err(DispatchError::Timeout)
            }
        }
    }
}
