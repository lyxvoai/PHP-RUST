//! A Lyxvo app where two routes are answered in Rust and everything else
//! by the PHP app. Run it like `lyxvo-server`:
//!
//! ```text
//! cargo run --release --example hybrid -- --root skeleton
//! curl localhost:8080/api/rust/7      # Rust
//! curl localhost:8080/health          # PHP
//! ```

use lyxvo_server::{Lyxvo, Reply, Req, StatusCode};

fn main() {
    Lyxvo::new()
        .get("/api/rust/{id:int}", |req: Req| async move {
            let id: u64 = req.param("id").and_then(|v| v.parse().ok()).unwrap_or(0);
            Reply::json(
                &serde_json::json!({ "id": id, "square": id.saturating_mul(id), "from": "rust" }),
            )
        })
        .post("/api/rust/sum", |req: Req| async move {
            match req.json::<Vec<i64>>() {
                Ok(numbers) => {
                    Reply::json(&serde_json::json!({ "sum": numbers.iter().sum::<i64>() }))
                }
                Err(_) => {
                    Reply::json(&serde_json::json!({ "error": "send a JSON array of numbers" }))
                        .with_status(StatusCode::UNPROCESSABLE_ENTITY)
                }
            }
        })
        .run();
}
