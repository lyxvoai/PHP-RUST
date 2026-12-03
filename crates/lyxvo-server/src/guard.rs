//! Lyxvo guards: rules declared in PHP and enforced in Rust before a
//! request takes a PHP worker.
//!
//! - `#[RateLimit(max, per)]` on a route: per client IP, answered 429.
//! - Routes behind `Authenticate`: a request with neither the session
//!   cookie nor an `Authorization` header cannot be signed in, so it is
//!   answered here (401, or a redirect to the sign-in page for browsers),
//!   exactly as PHP would. Credentials that are present are still checked
//!   by PHP.
//! - `--rate-limit N`: requests per second per IP for everything that
//!   reaches PHP.

use crate::protocol::{GuardSpec, Limit};
use crate::statics::{Body, full};
use hyper::header::{HeaderMap, HeaderValue};
use hyper::{Method, Response, StatusCode};
use lyxvo_router::{Match, Router};
use std::collections::HashMap;
use std::net::IpAddr;
use std::sync::Mutex;
use std::time::{Duration, Instant};

/// Remembered (rule, client) windows before old ones are swept.
const SWEEP_AT: usize = 100_000;
/// Rule id for the global per-IP limit.
const GLOBAL: u32 = u32::MAX;

struct RouteRule {
    limit: Option<Limit>,
    auth: bool,
}

pub struct Guards {
    router: Router,
    rules: Vec<RouteRule>,
    login_path: String,
    session_cookie: String,
    global: Option<Limit>,
    windows: Mutex<HashMap<(u32, IpAddr), (u32, Instant)>>,
}

impl Guards {
    pub fn new(spec: GuardSpec, global_per_second: Option<u32>) -> Self {
        let mut router = Router::new();
        let mut rules = Vec::new();
        for route in spec.routes {
            let id = rules.len() as u32;
            let mut ok = true;
            for m in &route.methods {
                if let Err(e) = router.insert(m, &route.path, id) {
                    tracing::warn!("guard for {} {} ignored: {e:?}", m, route.path);
                    ok = false;
                }
            }
            if ok {
                rules.push(RouteRule {
                    limit: route.limit.filter(|l| l.max > 0 && l.per > 0),
                    auth: route.auth,
                });
            } else {
                rules.push(RouteRule {
                    limit: None,
                    auth: false,
                });
            }
        }
        Self {
            router,
            rules,
            login_path: spec.login_path,
            session_cookie: spec.session_cookie,
            global: global_per_second
                .filter(|n| *n > 0)
                .map(|max| Limit { max, per: 1 }),
            windows: Mutex::new(HashMap::new()),
        }
    }

    pub fn routes(&self) -> usize {
        self.rules.len()
    }

    /// None to let the request through, or the answer to send instead.
    pub fn check(
        &self,
        method: &Method,
        path: &str,
        headers: &HeaderMap,
        ip: IpAddr,
    ) -> Option<Response<Body>> {
        if let Some(limit) = self.global {
            if let Err(retry) = self.hit(GLOBAL, ip, limit) {
                return Some(too_many(retry, headers));
            }
        }
        if self.rules.is_empty() {
            return None;
        }
        let Match::Found { id, .. } = self.router.find(method.as_str(), path) else {
            return None;
        };
        let rule = &self.rules[id as usize];
        if let Some(limit) = rule.limit {
            if let Err(retry) = self.hit(id, ip, limit) {
                return Some(too_many(retry, headers));
            }
        }
        if rule.auth && !self.has_credentials(headers) {
            return Some(self.sign_in_required(method, headers));
        }
        None
    }

    fn has_credentials(&self, headers: &HeaderMap) -> bool {
        headers.contains_key(hyper::header::AUTHORIZATION)
            || headers.get_all(hyper::header::COOKIE).iter().any(|v| {
                v.to_str().unwrap_or("").split(';').any(|pair| {
                    let mut kv = pair.splitn(2, '=');
                    kv.next().unwrap_or("").trim() == self.session_cookie
                        && !kv.next().unwrap_or("").trim().is_empty()
                })
            })
    }

    /// Same answer as PHP's Authenticate middleware.
    fn sign_in_required(&self, method: &Method, headers: &HeaderMap) -> Response<Body> {
        if wants_json(headers) || *method != Method::GET || self.login_path.is_empty() {
            let mut r = json_error(StatusCode::UNAUTHORIZED, "Sign in required.", headers);
            r.headers_mut().insert(
                hyper::header::WWW_AUTHENTICATE,
                HeaderValue::from_static("Bearer"),
            );
            return r;
        }
        Response::builder()
            .status(StatusCode::FOUND)
            .header(hyper::header::LOCATION, self.login_path.as_str())
            .body(full(""))
            .unwrap()
    }

    /// Fixed-window counter; Err(seconds until the window resets) when over.
    fn hit(&self, rule: u32, ip: IpAddr, limit: Limit) -> Result<(), u64> {
        let now = Instant::now();
        let window = Duration::from_secs(limit.per);
        let mut map = self.windows.lock().unwrap_or_else(|e| e.into_inner());
        if map.len() >= SWEEP_AT {
            map.retain(|_, (_, start)| now.duration_since(*start) < Duration::from_secs(86_400));
            if map.len() >= SWEEP_AT {
                map.clear();
            }
        }
        let slot = map.entry((rule, ip)).or_insert((0, now));
        if now.duration_since(slot.1) >= window {
            *slot = (0, now);
        }
        if slot.0 >= limit.max {
            let left = window.saturating_sub(now.duration_since(slot.1));
            return Err(left.as_secs().max(1));
        }
        slot.0 += 1;
        Ok(())
    }
}

fn wants_json(headers: &HeaderMap) -> bool {
    headers
        .get(hyper::header::ACCEPT)
        .and_then(|v| v.to_str().ok())
        .is_some_and(|a| a.contains("json"))
}

fn too_many(retry: u64, headers: &HeaderMap) -> Response<Body> {
    let mut r = json_error(
        StatusCode::TOO_MANY_REQUESTS,
        &format!("Too many requests. Try again in {retry} seconds."),
        headers,
    );
    r.headers_mut()
        .insert(hyper::header::RETRY_AFTER, HeaderValue::from(retry));
    r
}

/// JSON in the same shape as PHP's error answers, or plain text for browsers.
fn json_error(status: StatusCode, message: &str, headers: &HeaderMap) -> Response<Body> {
    let (ct, body) = if wants_json(headers) {
        (
            "application/json",
            serde_json::json!({"error": {"status": status.as_u16(), "message": message}})
                .to_string(),
        )
    } else {
        (
            "text/plain; charset=utf-8",
            format!("{} {}\n", status.as_u16(), message),
        )
    };
    Response::builder()
        .status(status)
        .header(hyper::header::CONTENT_TYPE, ct)
        .header(hyper::header::CACHE_CONTROL, "no-store")
        .body(full(body))
        .unwrap()
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::protocol::GuardRoute;

    fn guards(global: Option<u32>) -> Guards {
        Guards::new(
            GuardSpec {
                routes: vec![
                    GuardRoute {
                        methods: vec!["POST".into()],
                        path: "/login".into(),
                        limit: Some(Limit { max: 3, per: 60 }),
                        auth: false,
                    },
                    GuardRoute {
                        methods: vec!["GET".into()],
                        path: "/dashboard".into(),
                        limit: None,
                        auth: true,
                    },
                    GuardRoute {
                        methods: vec!["GET".into(), "POST".into()],
                        path: "/api/orders/{id:int}".into(),
                        limit: None,
                        auth: true,
                    },
                ],
                login_path: "/login".into(),
                session_cookie: "lyxvo_session".into(),
            },
            global,
        )
    }

    fn h(pairs: &[(&'static str, &'static str)]) -> HeaderMap {
        let mut m = HeaderMap::new();
        for (k, v) in pairs {
            m.append(*k, HeaderValue::from_static(v));
        }
        m
    }

    #[test]
    fn limits_per_route_and_ip() {
        let g = guards(None);
        let a: IpAddr = "192.0.2.1".parse().unwrap();
        let b: IpAddr = "192.0.2.2".parse().unwrap();
        for _ in 0..3 {
            assert!(g.check(&Method::POST, "/login", &h(&[]), a).is_none());
        }
        let r = g
            .check(
                &Method::POST,
                "/login",
                &h(&[("accept", "application/json")]),
                a,
            )
            .unwrap();
        assert_eq!(r.status(), StatusCode::TOO_MANY_REQUESTS);
        assert!(
            r.headers()[hyper::header::RETRY_AFTER]
                .to_str()
                .unwrap()
                .parse::<u64>()
                .unwrap()
                >= 59
        );
        assert!(
            g.check(&Method::POST, "/login", &h(&[]), b).is_none(),
            "other IPs unaffected"
        );
        assert!(
            g.check(&Method::GET, "/login", &h(&[]), a).is_none(),
            "other methods unaffected"
        );
    }

    #[test]
    fn answers_sign_in_required_without_php() {
        let g = guards(None);
        let ip: IpAddr = "::1".parse().unwrap();
        let r = g.check(&Method::GET, "/dashboard", &h(&[]), ip).unwrap();
        assert_eq!(r.status(), StatusCode::FOUND);
        assert_eq!(r.headers()[hyper::header::LOCATION], "/login");

        let r = g
            .check(
                &Method::GET,
                "/api/orders/7",
                &h(&[("accept", "application/json")]),
                ip,
            )
            .unwrap();
        assert_eq!(r.status(), StatusCode::UNAUTHORIZED);
        assert_eq!(r.headers()[hyper::header::WWW_AUTHENTICATE], "Bearer");
        assert_eq!(
            g.check(&Method::POST, "/api/orders/7", &h(&[]), ip)
                .unwrap()
                .status(),
            StatusCode::UNAUTHORIZED
        );

        // Credentials present: PHP decides.
        assert!(
            g.check(
                &Method::GET,
                "/dashboard",
                &h(&[("cookie", "a=1; lyxvo_session=abc")]),
                ip
            )
            .is_none()
        );
        assert!(
            g.check(
                &Method::GET,
                "/api/orders/7",
                &h(&[("authorization", "Bearer x")]),
                ip
            )
            .is_none()
        );
        // An empty or differently named cookie is not a session.
        assert!(
            g.check(
                &Method::GET,
                "/dashboard",
                &h(&[("cookie", "lyxvo_session=")]),
                ip
            )
            .is_some()
        );
        assert!(
            g.check(
                &Method::GET,
                "/dashboard",
                &h(&[("cookie", "xlyxvo_session=abc")]),
                ip
            )
            .is_some()
        );
        // Unknown routes and non-matching params pass through to PHP.
        assert!(
            g.check(&Method::GET, "/api/orders/abc", &h(&[]), ip)
                .is_none()
        );
        assert!(g.check(&Method::GET, "/", &h(&[]), ip).is_none());
    }

    #[test]
    fn global_limit() {
        let g = guards(Some(2));
        let ip: IpAddr = "198.51.100.7".parse().unwrap();
        assert!(g.check(&Method::GET, "/", &h(&[]), ip).is_none());
        assert!(g.check(&Method::GET, "/", &h(&[]), ip).is_none());
        assert_eq!(
            g.check(&Method::GET, "/", &h(&[]), ip).unwrap().status(),
            StatusCode::TOO_MANY_REQUESTS
        );
    }
}
