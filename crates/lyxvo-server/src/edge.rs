//! Lyxvo Edge Cache: responses that PHP marks as cacheable are kept in
//! memory and served by Rust without touching a PHP worker.
//!
//! PHP opts in per response with an internal header that never reaches the
//! client:
//!
//! ```text
//! x-lyxvo-cache: ttl=60; tags=products,home; vary=accept-language
//! x-lyxvo-purge: products            (or * for everything)
//! ```
//!
//! Only GET/HEAD requests without `Authorization` and without a bypass
//! cookie (the session cookie) use the cache. Responses with `Set-Cookie`
//! or `Cache-Control: private/no-store` are never stored.

use bytes::Bytes;
use hyper::header::{HeaderName, HeaderValue};
use hyper::{HeaderMap, Method, StatusCode};
use std::collections::{HashMap, HashSet, VecDeque};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

pub const DIRECTIVE: &str = "x-lyxvo-cache";
pub const PURGE: &str = "x-lyxvo-purge";
/// Largest single response kept.
const MAX_ENTRY: usize = 1024 * 1024;
const MAX_TTL: u64 = 30 * 24 * 3600;

pub struct Entry {
    pub status: StatusCode,
    pub headers: Vec<(HeaderName, HeaderValue)>,
    pub body: Bytes,
    pub gzip: Option<Bytes>,
    pub br: Option<Bytes>,
    pub stored: Instant,
    expires: Instant,
    tags: Vec<String>,
    size: usize,
}

impl Entry {
    pub fn age(&self) -> u64 {
        self.stored.elapsed().as_secs()
    }
}

/// A response to store: `body` uncompressed, plus optional encoded copies.
pub struct Answer {
    pub status: StatusCode,
    pub headers: Vec<(HeaderName, HeaderValue)>,
    pub body: Bytes,
    pub gzip: Option<Bytes>,
    pub br: Option<Bytes>,
}

/// What PHP asked for in `x-lyxvo-cache`.
#[derive(Debug, PartialEq)]
pub struct Directive {
    pub ttl: Duration,
    pub tags: Vec<String>,
    pub vary: Vec<String>,
}

impl Directive {
    pub fn parse(value: &str) -> Option<Self> {
        let mut ttl = None;
        let mut tags = Vec::new();
        let mut vary = Vec::new();
        for part in value.split(';') {
            let (k, v) = part.split_once('=')?;
            let list = || {
                v.split(',')
                    .map(|s| s.trim().to_ascii_lowercase())
                    .filter(|s| !s.is_empty())
            };
            match k.trim() {
                "ttl" => ttl = v.trim().parse::<u64>().ok().filter(|t| *t > 0),
                "tags" => tags = list().collect(),
                "vary" => {
                    vary = list()
                        .filter(|h| HeaderName::from_bytes(h.as_bytes()).is_ok())
                        .collect()
                }
                _ => {}
            }
        }
        Some(Self {
            ttl: Duration::from_secs(ttl?.min(MAX_TTL)),
            tags,
            vary,
        })
    }
}

#[derive(Default)]
struct Inner {
    entries: HashMap<String, Arc<Entry>>,
    /// Request key (method-less) → header names the stored answer varies on.
    vary: HashMap<String, Vec<String>>,
    tags: HashMap<String, HashSet<String>>,
    /// Insertion order for eviction.
    order: VecDeque<String>,
    bytes: usize,
}

pub struct EdgeCache {
    inner: Mutex<Inner>,
    max_bytes: usize,
    bypass_cookies: Vec<String>,
}

impl EdgeCache {
    pub fn new(max_bytes: usize, bypass_cookies: Vec<String>) -> Self {
        Self {
            inner: Mutex::new(Inner::default()),
            max_bytes,
            bypass_cookies,
        }
    }

    /// Whether this request may be answered from (and stored in) the cache.
    pub fn applies(&self, method: &Method, headers: &HeaderMap) -> bool {
        if !matches!(*method, Method::GET | Method::HEAD)
            || headers.contains_key(hyper::header::AUTHORIZATION)
        {
            return false;
        }
        !headers.get_all(hyper::header::COOKIE).iter().any(|v| {
            v.to_str().unwrap_or("").split(';').any(|pair| {
                let name = pair.split('=').next().unwrap_or("").trim();
                self.bypass_cookies.iter().any(|c| c == name)
            })
        })
    }

    /// The part of the key that does not depend on Vary: host + path + query.
    pub fn base_key(headers: &HeaderMap, path_and_query: &str) -> String {
        let host = headers
            .get(hyper::header::HOST)
            .and_then(|v| v.to_str().ok())
            .unwrap_or("")
            .to_ascii_lowercase();
        format!("{host}\n{path_and_query}")
    }

    fn full_key(base: &str, vary: &[String], headers: &HeaderMap) -> String {
        let mut key = base.to_string();
        for name in vary {
            key.push('\n');
            key.push_str(
                headers
                    .get(name.as_str())
                    .and_then(|v| v.to_str().ok())
                    .unwrap_or(""),
            );
        }
        key
    }

    pub fn get(&self, base: &str, headers: &HeaderMap) -> Option<Arc<Entry>> {
        let mut inner = self.inner.lock().unwrap_or_else(|e| e.into_inner());
        let vary = inner.vary.get(base)?;
        let key = Self::full_key(base, vary, headers);
        let entry = inner.entries.get(&key)?;
        if entry.expires > Instant::now() {
            return Some(Arc::clone(entry));
        }
        Self::remove(&mut inner, &key);
        None
    }

    /// Store an answer.
    pub fn put(&self, base: &str, req_headers: &HeaderMap, directive: &Directive, answer: Answer) {
        let Answer {
            status,
            headers,
            body,
            gzip,
            br,
        } = answer;
        let size = body.len()
            + gzip.as_ref().map_or(0, Bytes::len)
            + br.as_ref().map_or(0, Bytes::len)
            + headers
                .iter()
                .map(|(k, v)| k.as_str().len() + v.len())
                .sum::<usize>()
            + base.len()
            + 256;
        if body.len() > MAX_ENTRY || size > self.max_bytes / 4 {
            return;
        }
        let key = Self::full_key(base, &directive.vary, req_headers);
        let now = Instant::now();
        let entry = Arc::new(Entry {
            status,
            headers,
            body,
            gzip,
            br,
            stored: now,
            expires: now + directive.ttl,
            tags: directive.tags.clone(),
            size,
        });
        let mut inner = self.inner.lock().unwrap_or_else(|e| e.into_inner());
        Self::remove(&mut inner, &key);
        while inner.bytes + size > self.max_bytes {
            let Some(oldest) = inner.order.pop_front() else {
                break;
            };
            Self::remove(&mut inner, &oldest);
        }
        inner.vary.insert(base.to_string(), directive.vary.clone());
        for tag in &directive.tags {
            inner
                .tags
                .entry(tag.clone())
                .or_default()
                .insert(key.clone());
        }
        inner.bytes += size;
        inner.order.push_back(key.clone());
        inner.entries.insert(key, entry);
    }

    /// Remove everything carrying one of `tags` (`*` = everything). Returns how many.
    pub fn purge<'a>(&self, tags: impl IntoIterator<Item = &'a str>) -> usize {
        let mut inner = self.inner.lock().unwrap_or_else(|e| e.into_inner());
        let mut n = 0;
        for tag in tags {
            let tag = tag.trim().to_ascii_lowercase();
            if tag == "*" {
                n += inner.entries.len();
                *inner = Inner::default();
                continue;
            }
            for key in inner.tags.remove(&tag).unwrap_or_default() {
                if inner.entries.contains_key(&key) {
                    Self::remove(&mut inner, &key);
                    n += 1;
                }
            }
        }
        n
    }

    #[cfg(test)]
    pub fn len(&self) -> usize {
        self.inner
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .entries
            .len()
    }

    fn remove(inner: &mut Inner, key: &str) {
        if let Some(old) = inner.entries.remove(key) {
            inner.bytes -= old.size;
            for tag in &old.tags {
                if let Some(set) = inner.tags.get_mut(tag) {
                    set.remove(key);
                    if set.is_empty() {
                        inner.tags.remove(tag);
                    }
                }
            }
            if let Some(pos) = inner.order.iter().position(|k| k == key) {
                inner.order.remove(pos);
            }
        }
    }
}

/// Whether a response PHP marked may really be stored.
pub fn storable(status: StatusCode, headers: &[(HeaderName, HeaderValue)]) -> bool {
    matches!(status.as_u16(), 200 | 203 | 301 | 308 | 404 | 410)
        && !headers.iter().any(|(k, v)| {
            k == hyper::header::SET_COOKIE
                || (k == hyper::header::CACHE_CONTROL && {
                    let v = v.to_str().unwrap_or("").to_ascii_lowercase();
                    v.contains("private") || v.contains("no-store")
                })
                || k == hyper::header::CONTENT_ENCODING
        })
}

#[cfg(test)]
mod tests {
    use super::*;

    fn ans(body: Bytes) -> Answer {
        Answer {
            status: StatusCode::OK,
            headers: vec![],
            body,
            gzip: None,
            br: None,
        }
    }

    fn req(pairs: &[(&'static str, &'static str)]) -> HeaderMap {
        let mut h = HeaderMap::new();
        for (k, v) in pairs {
            h.append(*k, HeaderValue::from_static(v));
        }
        h
    }

    #[test]
    fn parses_directives() {
        assert_eq!(
            Directive::parse("ttl=60; tags=Products, home; vary=accept-language"),
            Some(Directive {
                ttl: Duration::from_secs(60),
                tags: vec!["products".into(), "home".into()],
                vary: vec!["accept-language".into()],
            })
        );
        assert!(Directive::parse("ttl=0").is_none());
        assert!(Directive::parse("tags=a").is_none());
        assert!(Directive::parse("garbage").is_none());
        assert_eq!(
            Directive::parse("ttl=999999999").unwrap().ttl,
            Duration::from_secs(MAX_TTL)
        );
    }

    #[test]
    fn bypasses_private_requests() {
        let c = EdgeCache::new(1 << 20, vec!["lyxvo_session".into()]);
        assert!(c.applies(&Method::GET, &req(&[("cookie", "theme=dark")])));
        assert!(!c.applies(
            &Method::GET,
            &req(&[("cookie", "theme=dark; lyxvo_session=abc")])
        ));
        assert!(!c.applies(&Method::GET, &req(&[("authorization", "Bearer x")])));
        assert!(!c.applies(&Method::POST, &req(&[])));
        assert!(c.applies(&Method::HEAD, &req(&[])));
    }

    #[test]
    fn stores_varies_expires_and_purges() {
        let c = EdgeCache::new(1 << 20, vec![]);
        let d = Directive::parse("ttl=60; tags=products; vary=accept-language").unwrap();
        let en = req(&[("accept-language", "en")]);
        let id = req(&[("accept-language", "id")]);
        let base = EdgeCache::base_key(&req(&[("host", "Shop.test")]), "/p?x=1");
        assert!(c.get(&base, &en).is_none());
        c.put(&base, &en, &d, ans(Bytes::from("hello")));
        c.put(&base, &id, &d, ans(Bytes::from("halo")));
        assert_eq!(c.get(&base, &en).unwrap().body, "hello");
        assert_eq!(c.get(&base, &id).unwrap().body, "halo");
        assert_eq!(c.purge(["other"]), 0);
        assert_eq!(c.purge(["PRODUCTS"]), 2);
        assert!(c.get(&base, &en).is_none());

        let short = Directive {
            ttl: Duration::from_millis(1),
            tags: vec![],
            vary: vec![],
        };
        c.put(&base, &en, &short, ans(Bytes::from("x")));
        std::thread::sleep(Duration::from_millis(5));
        assert!(c.get(&base, &en).is_none());
        assert_eq!(c.len(), 0);
    }

    #[test]
    fn evicts_oldest_when_full() {
        let c = EdgeCache::new(4 * 1024, vec![]);
        let d = Directive::parse("ttl=60").unwrap();
        let h = HeaderMap::new();
        for i in 0..20 {
            c.put(&format!("k{i}"), &h, &d, ans(Bytes::from(vec![b'x'; 500])));
        }
        assert!(c.len() < 20 && c.len() > 0);
        assert!(c.get("k19", &h).is_some(), "newest kept");
        assert!(c.get("k0", &h).is_none(), "oldest evicted");
    }

    #[test]
    fn refuses_private_responses() {
        let ok = |h: Vec<(HeaderName, HeaderValue)>| storable(StatusCode::OK, &h);
        assert!(ok(vec![]));
        assert!(!ok(vec![(
            hyper::header::SET_COOKIE,
            HeaderValue::from_static("a=b")
        )]));
        assert!(!ok(vec![(
            hyper::header::CACHE_CONTROL,
            HeaderValue::from_static("private, no-cache")
        )]));
        assert!(!storable(StatusCode::INTERNAL_SERVER_ERROR, &[]));
    }
}
