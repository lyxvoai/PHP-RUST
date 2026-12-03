//! Lyxvo route matcher.
//!
//! A radix-style trie keyed by path segment. The same matching rules are
//! implemented in PHP (`Lyxvo\Routing\Matcher\PhpMatcher`) as a fallback when
//! the native extension is not loaded; both are tested against
//! `tests/fixtures/routes.json` so they always agree.
//!
//! Pattern syntax:
//! - `/users`             static segment
//! - `/users/{id}`        any non-empty segment
//! - `/users/{id:int}`    typed segment: `int`, `uuid`, `slug`, `alpha`
//! - `/files/{path*}`     catch-all (zero or more segments, last only)
//!
//! Priority at each level: static > typed parameter > untyped parameter > catch-all.

use percent_encoding::percent_decode_str;
use std::collections::HashMap;
use std::fmt;

/// Method wildcard: a route registered with `*` answers every method.
pub const ANY_METHOD: &str = "*";

#[derive(Debug, Clone, Copy, PartialEq, Eq, PartialOrd, Ord, Hash)]
pub enum ParamKind {
    Int,
    Uuid,
    Alpha,
    Slug,
    Any,
}

impl ParamKind {
    fn parse(s: &str) -> Option<Self> {
        match s {
            "" => Some(Self::Any),
            "int" => Some(Self::Int),
            "uuid" => Some(Self::Uuid),
            "alpha" => Some(Self::Alpha),
            "slug" => Some(Self::Slug),
            _ => None,
        }
    }

    fn accepts(self, seg: &str) -> bool {
        let b = seg.as_bytes();
        match self {
            Self::Any => !b.is_empty(),
            Self::Int => !b.is_empty() && b.len() <= 18 && b.iter().all(u8::is_ascii_digit),
            Self::Alpha => !b.is_empty() && b.iter().all(u8::is_ascii_alphabetic),
            Self::Slug => {
                !b.is_empty()
                    && b[0] != b'-'
                    && b[b.len() - 1] != b'-'
                    && b.iter()
                        .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || *c == b'-')
            }
            Self::Uuid => {
                b.len() == 36
                    && b.iter().enumerate().all(|(i, c)| match i {
                        8 | 13 | 18 | 23 => *c == b'-',
                        _ => c.is_ascii_hexdigit(),
                    })
            }
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum RouteError {
    InvalidPattern(String),
    InvalidMethod(String),
    Duplicate(String),
    Conflict(String),
}

impl fmt::Display for RouteError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::InvalidPattern(m) => write!(f, "invalid route pattern: {m}"),
            Self::InvalidMethod(m) => write!(f, "invalid HTTP method: {m}"),
            Self::Duplicate(m) => write!(f, "duplicate route: {m}"),
            Self::Conflict(m) => write!(f, "conflicting route: {m}"),
        }
    }
}

impl std::error::Error for RouteError {}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Match {
    Found {
        id: u32,
        params: Vec<(String, String)>,
    },
    MethodNotAllowed {
        allowed: Vec<String>,
    },
    NotFound,
}

type Handlers = Vec<(String, u32)>;

#[derive(Debug, Default)]
struct Node {
    statics: HashMap<String, Node>,
    /// Sorted by `ParamKind` priority.
    params: Vec<(ParamKind, String, Node)>,
    catch_all: Option<(String, Handlers)>,
    handlers: Handlers,
}

enum Seg<'a> {
    Static(&'a str),
    Param(&'a str, ParamKind),
    CatchAll(&'a str),
}

fn valid_name(n: &str) -> bool {
    let mut chars = n.chars();
    matches!(chars.next(), Some(c) if c.is_ascii_alphabetic() || c == '_')
        && chars.all(|c| c.is_ascii_alphanumeric() || c == '_')
}

fn parse_pattern(pattern: &str) -> Result<Vec<Seg<'_>>, RouteError> {
    if !pattern.starts_with('/') {
        return Err(RouteError::InvalidPattern(format!(
            "{pattern:?} must start with '/'"
        )));
    }
    let raw: Vec<&str> = pattern.split('/').filter(|s| !s.is_empty()).collect();
    let mut out = Vec::with_capacity(raw.len());
    let mut names: Vec<&str> = Vec::new();
    for (i, s) in raw.iter().enumerate() {
        if let Some(inner) = s.strip_prefix('{').and_then(|r| r.strip_suffix('}')) {
            let seg = if let Some(name) = inner.strip_suffix('*') {
                if i != raw.len() - 1 {
                    return Err(RouteError::InvalidPattern(format!(
                        "{pattern:?}: catch-all must be the last segment"
                    )));
                }
                Seg::CatchAll(name)
            } else {
                let (name, kind) = inner.split_once(':').unwrap_or((inner, ""));
                let kind = ParamKind::parse(kind).ok_or_else(|| {
                    RouteError::InvalidPattern(format!("{pattern:?}: unknown type {kind:?}"))
                })?;
                Seg::Param(name, kind)
            };
            let name = match seg {
                Seg::CatchAll(n) | Seg::Param(n, _) => n,
                Seg::Static(_) => unreachable!(),
            };
            if !valid_name(name) {
                return Err(RouteError::InvalidPattern(format!(
                    "{pattern:?}: bad parameter name {name:?}"
                )));
            }
            if names.contains(&name) {
                return Err(RouteError::InvalidPattern(format!(
                    "{pattern:?}: parameter {name:?} repeated"
                )));
            }
            names.push(name);
            out.push(seg);
        } else if s.contains('{') || s.contains('}') {
            return Err(RouteError::InvalidPattern(format!(
                "{pattern:?}: a parameter must fill the whole segment"
            )));
        } else {
            out.push(Seg::Static(s));
        }
    }
    Ok(out)
}

fn normalize_method(m: &str) -> Result<String, RouteError> {
    if m == ANY_METHOD {
        return Ok(m.to_string());
    }
    if m.is_empty() || !m.bytes().all(|b| b.is_ascii_alphabetic()) {
        return Err(RouteError::InvalidMethod(m.to_string()));
    }
    Ok(m.to_ascii_uppercase())
}

fn add_handler(h: &mut Handlers, method: String, id: u32, pattern: &str) -> Result<(), RouteError> {
    if h.iter().any(|(m, _)| *m == method) {
        return Err(RouteError::Duplicate(format!("{method} {pattern}")));
    }
    h.push((method, id));
    Ok(())
}

#[derive(Debug, Default)]
pub struct Router {
    root: Node,
    len: usize,
}

impl Router {
    pub fn new() -> Self {
        Self::default()
    }

    pub fn len(&self) -> usize {
        self.len
    }

    pub fn is_empty(&self) -> bool {
        self.len == 0
    }

    /// Register `pattern` for `method` (or `*`) with an opaque route `id`.
    pub fn insert(&mut self, method: &str, pattern: &str, id: u32) -> Result<(), RouteError> {
        let method = normalize_method(method)?;
        let segs = parse_pattern(pattern)?;
        let mut node = &mut self.root;
        for seg in segs {
            match seg {
                Seg::Static(s) => node = node.statics.entry(s.to_string()).or_default(),
                Seg::Param(name, kind) => {
                    let pos = match node.params.iter().position(|(k, _, _)| *k == kind) {
                        Some(p) => {
                            if node.params[p].1 != name {
                                return Err(RouteError::Conflict(format!(
                                    "{pattern:?}: parameter {name:?} conflicts with {:?} at the same position",
                                    node.params[p].1
                                )));
                            }
                            p
                        }
                        None => {
                            node.params.push((kind, name.to_string(), Node::default()));
                            node.params.sort_by_key(|(k, _, _)| *k);
                            node.params.iter().position(|(k, _, _)| *k == kind).unwrap()
                        }
                    };
                    node = &mut node.params[pos].2;
                }
                Seg::CatchAll(name) => {
                    let (existing, handlers) = node
                        .catch_all
                        .get_or_insert_with(|| (name.to_string(), Vec::new()));
                    if existing != name {
                        return Err(RouteError::Conflict(format!(
                            "{pattern:?}: catch-all {name:?} conflicts with {existing:?}"
                        )));
                    }
                    add_handler(handlers, method, id, pattern)?;
                    self.len += 1;
                    return Ok(());
                }
            }
        }
        add_handler(&mut node.handlers, method, id, pattern)?;
        self.len += 1;
        Ok(())
    }

    /// Match a request. `path` must not contain the query string.
    pub fn find(&self, method: &str, path: &str) -> Match {
        let segs: Vec<&str> = path.split('/').filter(|s| !s.is_empty()).collect();
        let mut params = Vec::new();
        let Some(handlers) = Self::walk(&self.root, &segs, &mut params) else {
            return Match::NotFound;
        };
        let method = method.to_ascii_uppercase();
        let pick = |m: &str| handlers.iter().find(|(hm, _)| hm == m).map(|(_, id)| *id);
        let id = pick(&method)
            .or_else(|| if method == "HEAD" { pick("GET") } else { None })
            .or_else(|| pick(ANY_METHOD));
        match id {
            Some(id) => Match::Found { id, params },
            None => {
                let mut allowed: Vec<String> = handlers.iter().map(|(m, _)| m.clone()).collect();
                if allowed.iter().any(|m| m == "GET") && !allowed.iter().any(|m| m == "HEAD") {
                    allowed.push("HEAD".into());
                }
                allowed.sort();
                Match::MethodNotAllowed { allowed }
            }
        }
    }

    fn walk<'n>(
        node: &'n Node,
        segs: &[&str],
        params: &mut Vec<(String, String)>,
    ) -> Option<&'n Handlers> {
        let Some((first, rest)) = segs.split_first() else {
            if !node.handlers.is_empty() {
                return Some(&node.handlers);
            }
            if let Some((name, h)) = &node.catch_all {
                params.push((name.clone(), String::new()));
                return Some(h);
            }
            return None;
        };
        if let Some(child) = node.statics.get(*first) {
            if let Some(h) = Self::walk(child, rest, params) {
                return Some(h);
            }
        }
        for (kind, name, child) in &node.params {
            if !kind.accepts(first) {
                continue;
            }
            let Some(value) = decode(first) else { continue };
            let mark = params.len();
            params.push((name.clone(), value));
            if let Some(h) = Self::walk(child, rest, params) {
                return Some(h);
            }
            params.truncate(mark);
        }
        if let Some((name, h)) = &node.catch_all {
            let mut parts = Vec::with_capacity(segs.len());
            for s in segs {
                parts.push(decode(s)?);
            }
            params.push((name.clone(), parts.join("/")));
            return Some(h);
        }
        None
    }
}

/// Percent-decode a segment; segments that are not valid UTF-8 never match.
fn decode(seg: &str) -> Option<String> {
    percent_decode_str(seg)
        .decode_utf8()
        .ok()
        .map(|c| c.into_owned())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn shared_fixture() {
        let raw = std::fs::read_to_string(concat!(
            env!("CARGO_MANIFEST_DIR"),
            "/../../tests/fixtures/routes.json"
        ))
        .expect("fixture");
        let fx: serde_json::Value = serde_json::from_str(&raw).unwrap();
        let mut r = Router::new();
        for (i, route) in fx["routes"].as_array().unwrap().iter().enumerate() {
            r.insert(
                route[0].as_str().unwrap(),
                route[1].as_str().unwrap(),
                i as u32,
            )
            .unwrap();
        }
        for case in fx["cases"].as_array().unwrap() {
            let (m, p) = (
                case["method"].as_str().unwrap(),
                case["path"].as_str().unwrap(),
            );
            let got = r.find(m, p);
            let expect = &case["expect"];
            match got {
                Match::Found { id, params } => {
                    assert_eq!(expect["id"].as_u64(), Some(id as u64), "{m} {p}");
                    let want: Vec<(String, String)> = expect["params"]
                        .as_object()
                        .map(|o| {
                            o.iter()
                                .map(|(k, v)| (k.clone(), v.as_str().unwrap().to_string()))
                                .collect()
                        })
                        .unwrap_or_default();
                    let mut got_sorted = params.clone();
                    got_sorted.sort();
                    let mut want_sorted = want;
                    want_sorted.sort();
                    assert_eq!(got_sorted, want_sorted, "{m} {p}");
                }
                Match::MethodNotAllowed { allowed } => {
                    let want: Vec<String> = expect["allowed"]
                        .as_array()
                        .unwrap_or_else(|| panic!("{m} {p}: unexpected 405 {allowed:?}"))
                        .iter()
                        .map(|v| v.as_str().unwrap().to_string())
                        .collect();
                    assert_eq!(allowed, want, "{m} {p}");
                }
                Match::NotFound => assert!(expect.is_null(), "{m} {p}: expected {expect}"),
            }
        }
        for bad in fx["invalid"].as_array().unwrap() {
            let mut r = Router::new();
            let mut err = None;
            for route in bad.as_array().unwrap() {
                if let Err(e) = r.insert(route[0].as_str().unwrap(), route[1].as_str().unwrap(), 0)
                {
                    err = Some(e);
                }
            }
            assert!(err.is_some(), "expected error for {bad}");
        }
    }
}
