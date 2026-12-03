//! Routes answered in Rust, next to the PHP app.
//!
//! Matching uses the same rules as Lyxvo's PHP router (`{id:int}`,
//! `{slug:slug}`, `{path*}`, ...). These routes are checked after static
//! files and guards and before the edge cache and PHP; anything they do not
//! match goes to PHP as usual. Security headers are added to their answers
//! like to every other answer.

use crate::statics::{Body, full};
use bytes::Bytes;
use http_body_util::{BodyExt, Limited};
use hyper::body::Incoming;
use hyper::header::{CONTENT_TYPE, HeaderMap, HeaderName, HeaderValue};
use hyper::{Method, Request, Response, StatusCode};
use lyxvo_router::{Match, Router};
use std::future::Future;
use std::net::SocketAddr;
use std::pin::Pin;
use std::sync::Arc;

type BoxFuture = Pin<Box<dyn Future<Output = Reply> + Send>>;
pub(crate) type Handler = Arc<dyn Fn(Req) -> BoxFuture + Send + Sync>;

/// Builder for a Lyxvo Server with routes written in Rust.
#[derive(Default)]
pub struct Lyxvo {
    routes: Routes,
}

impl Lyxvo {
    pub fn new() -> Self {
        Self::default()
    }

    /// Answer `method` + `path` in Rust. Panics on an invalid or duplicate
    /// pattern, so mistakes show up at start-up.
    pub fn route<F, Fut>(mut self, method: &str, path: &str, handler: F) -> Self
    where
        F: Fn(Req) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = Reply> + Send + 'static,
    {
        let id = self.routes.handlers.len() as u32;
        if let Err(e) = self
            .routes
            .router
            .insert(&method.to_ascii_uppercase(), path, id)
        {
            panic!("Rust route {method} {path}: {e:?}");
        }
        self.routes
            .handlers
            .push(Arc::new(move |req| Box::pin(handler(req))));
        self
    }

    pub fn get<F, Fut>(self, path: &str, handler: F) -> Self
    where
        F: Fn(Req) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = Reply> + Send + 'static,
    {
        self.route("GET", path, handler)
    }

    pub fn post<F, Fut>(self, path: &str, handler: F) -> Self
    where
        F: Fn(Req) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = Reply> + Send + 'static,
    {
        self.route("POST", path, handler)
    }

    pub fn put<F, Fut>(self, path: &str, handler: F) -> Self
    where
        F: Fn(Req) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = Reply> + Send + 'static,
    {
        self.route("PUT", path, handler)
    }

    pub fn patch<F, Fut>(self, path: &str, handler: F) -> Self
    where
        F: Fn(Req) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = Reply> + Send + 'static,
    {
        self.route("PATCH", path, handler)
    }

    pub fn delete<F, Fut>(self, path: &str, handler: F) -> Self
    where
        F: Fn(Req) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = Reply> + Send + 'static,
    {
        self.route("DELETE", path, handler)
    }

    /// Read the command line (same options as `lyxvo-server`) and serve
    /// until SIGTERM/Ctrl+C.
    pub fn run(self) -> ! {
        crate::start(self.routes)
    }
}

#[derive(Default)]
pub(crate) struct Routes {
    router: Router,
    handlers: Vec<Handler>,
}

impl Routes {
    pub fn len(&self) -> usize {
        self.handlers.len()
    }

    pub fn find(&self, method: &Method, path: &str) -> Option<(Handler, Vec<(String, String)>)> {
        if self.handlers.is_empty() {
            return None;
        }
        match self.router.find(method.as_str(), path) {
            Match::Found { id, params } => Some((Arc::clone(&self.handlers[id as usize]), params)),
            // Method not allowed in Rust: PHP may still have the route.
            _ => None,
        }
    }
}

pub(crate) async fn call(
    handler: Handler,
    params: Vec<(String, String)>,
    req: Request<Incoming>,
    peer: SocketAddr,
    max_body: usize,
) -> Response<Body> {
    let (parts, body) = req.into_parts();
    let body = match Limited::new(body, max_body).collect().await {
        Ok(b) => b.to_bytes(),
        Err(_) => return Reply::status(StatusCode::PAYLOAD_TOO_LARGE).into_response(),
    };
    let req = Req {
        method: parts.method,
        path: parts.uri.path().to_string(),
        query: parts.uri.query().unwrap_or("").to_string(),
        headers: parts.headers,
        params,
        body,
        peer,
    };
    handler(req).await.into_response()
}

/// A request reaching a Rust route.
pub struct Req {
    pub method: Method,
    pub path: String,
    pub query: String,
    pub headers: HeaderMap,
    pub params: Vec<(String, String)>,
    pub body: Bytes,
    pub peer: SocketAddr,
}

impl Req {
    /// A route parameter: `{id}` in `/orders/{id:int}`.
    pub fn param(&self, name: &str) -> Option<&str> {
        self.params
            .iter()
            .find(|(k, _)| k == name)
            .map(|(_, v)| v.as_str())
    }

    pub fn header(&self, name: &str) -> Option<&str> {
        self.headers.get(name).and_then(|v| v.to_str().ok())
    }

    /// A query-string value, percent-decoded.
    pub fn query_param(&self, name: &str) -> Option<String> {
        self.query.split('&').find_map(|pair| {
            let (k, v) = pair.split_once('=').unwrap_or((pair, ""));
            let decode = |s: &str| {
                percent_encoding::percent_decode_str(&s.replace('+', " "))
                    .decode_utf8()
                    .ok()
                    .map(|c| c.into_owned())
            };
            (decode(k)? == name).then(|| decode(v)).flatten()
        })
    }

    /// The body parsed as JSON.
    pub fn json<T: serde::de::DeserializeOwned>(&self) -> Result<T, serde_json::Error> {
        serde_json::from_slice(&self.body)
    }
}

/// The answer from a Rust route.
pub struct Reply {
    status: StatusCode,
    headers: Vec<(HeaderName, HeaderValue)>,
    body: Bytes,
}

impl Reply {
    pub fn json<T: serde::Serialize + ?Sized>(value: &T) -> Self {
        match serde_json::to_vec(value) {
            Ok(body) => Self::bytes(body, "application/json"),
            Err(_) => Self::status(StatusCode::INTERNAL_SERVER_ERROR),
        }
    }

    pub fn text(body: impl Into<String>) -> Self {
        Self::bytes(body.into(), "text/plain; charset=utf-8")
    }

    /// HTML you built yourself: escape any user input in it.
    pub fn html(body: impl Into<String>) -> Self {
        Self::bytes(body.into(), "text/html; charset=utf-8")
    }

    pub fn bytes(body: impl Into<Bytes>, content_type: &'static str) -> Self {
        Self {
            status: StatusCode::OK,
            headers: vec![(CONTENT_TYPE, HeaderValue::from_static(content_type))],
            body: body.into(),
        }
    }

    /// An empty answer with this status (e.g. 204, 404).
    pub fn status(status: StatusCode) -> Self {
        Self {
            status,
            headers: Vec::new(),
            body: Bytes::new(),
        }
    }

    pub fn with_status(mut self, status: StatusCode) -> Self {
        self.status = status;
        self
    }

    /// Add a header; invalid names or values (e.g. with CR/LF) are ignored.
    pub fn with_header(mut self, name: &str, value: &str) -> Self {
        if let (Ok(n), Ok(v)) = (
            HeaderName::from_bytes(name.as_bytes()),
            HeaderValue::from_str(value),
        ) {
            self.headers.push((n, v));
        }
        self
    }

    pub(crate) fn into_response(self) -> Response<Body> {
        let mut resp = Response::builder()
            .status(self.status)
            .body(full(self.body))
            .unwrap();
        for (k, v) in self.headers {
            resp.headers_mut().append(k, v);
        }
        resp
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[tokio::test]
    async fn routes_by_pattern_and_method() {
        let app = Lyxvo::new()
            .get("/api/price/{id:int}", |req: Req| async move {
                Reply::text(format!("price {}", req.param("id").unwrap_or("")))
            })
            .post("/api/echo", |req: Req| async move {
                Reply::bytes(req.body, "application/octet-stream")
            });
        let routes = app.routes;
        assert_eq!(routes.len(), 2);
        let (h, params) = routes.find(&Method::GET, "/api/price/42").unwrap();
        assert_eq!(params, vec![("id".to_string(), "42".to_string())]);
        let req = Req {
            method: Method::GET,
            path: "/api/price/42".into(),
            query: "q=a+b%21&x".into(),
            headers: HeaderMap::new(),
            params,
            body: Bytes::new(),
            peer: "127.0.0.1:1".parse().unwrap(),
        };
        assert_eq!(req.query_param("q").as_deref(), Some("a b!"));
        assert_eq!(req.query_param("x").as_deref(), Some(""));
        assert!(req.query_param("nope").is_none());
        let resp = h(req).await.into_response();
        assert_eq!(resp.status(), StatusCode::OK);
        assert_eq!(resp.headers()[CONTENT_TYPE], "text/plain; charset=utf-8");

        assert!(
            routes.find(&Method::GET, "/api/price/abc").is_none(),
            "typed param"
        );
        assert!(
            routes.find(&Method::GET, "/api/echo").is_none(),
            "wrong method goes to PHP"
        );
        assert!(routes.find(&Method::GET, "/").is_none());
    }

    #[test]
    #[should_panic(expected = "Rust route")]
    fn invalid_pattern_panics_at_start() {
        let _ = Lyxvo::new().get("/a/{id:nope}", |_req: Req| async { Reply::text("") });
    }

    #[test]
    fn reply_rejects_header_injection() {
        let r = Reply::text("x")
            .with_header("x-a", "ok\r\nset-cookie: evil=1")
            .into_response();
        assert!(r.headers().get("x-a").is_none());
        assert!(r.headers().get("set-cookie").is_none());
    }
}
