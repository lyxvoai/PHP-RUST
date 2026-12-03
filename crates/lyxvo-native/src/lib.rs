//! Lyxvo Native: the Lyxvo PHP extension, written in Rust.
//!
//! Exposes `Lyxvo\Native\Router`, used automatically by
//! `Lyxvo\Routing\Router` when `extension_loaded('lyxvo')` is true.
//! The PHP fallback implements identical rules, so an app behaves the same
//! with or without the extension.

#![cfg_attr(windows, feature(abi_vectorcall))]

use ext_php_rs::boxed::ZBox;
use ext_php_rs::prelude::*;
use ext_php_rs::types::ZendHashTable;
use lyxvo_router::{Match, Router};

#[php_class]
#[php(name = "Lyxvo\\Native\\Router")]
pub struct NativeRouter {
    inner: Router,
}

#[php_impl]
impl NativeRouter {
    pub fn __construct() -> Self {
        Self {
            inner: Router::new(),
        }
    }

    /// Register a route. Throws on an invalid or duplicate pattern.
    pub fn add(&mut self, method: String, pattern: String, id: i64) -> PhpResult<()> {
        let id = u32::try_from(id)
            .map_err(|_| PhpException::from_message("route id out of range".into()))?;
        self.inner
            .insert(&method, &pattern, id)
            .map_err(|e| PhpException::from_message(e.to_string()))
    }

    /// Returns `['status' => 200, 'id' => int, 'params' => array]`,
    /// `['status' => 405, 'allowed' => list]` or `['status' => 404]`.
    pub fn find(&self, method: String, path: String) -> PhpResult<ZBox<ZendHashTable>> {
        let mut out = ZendHashTable::new();
        match self.inner.find(&method, &path) {
            Match::Found { id, params } => {
                out.insert("status", 200_i64)?;
                out.insert("id", i64::from(id))?;
                let mut p = ZendHashTable::new();
                for (k, v) in params {
                    p.insert(k.as_str(), v)?;
                }
                out.insert("params", p)?;
            }
            Match::MethodNotAllowed { allowed } => {
                out.insert("status", 405_i64)?;
                let mut a = ZendHashTable::new();
                for m in allowed {
                    a.push(m)?;
                }
                out.insert("allowed", a)?;
            }
            Match::NotFound => {
                out.insert("status", 404_i64)?;
            }
        }
        Ok(out)
    }

    pub fn count(&self) -> i64 {
        self.inner.len() as i64
    }
}

/// Version of the native extension, compared with the PHP package at boot.
#[php_function]
pub fn lyxvo_native_version() -> String {
    env!("CARGO_PKG_VERSION").to_string()
}

#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    // Registered as "lyxvo" so PHP sees extension_loaded('lyxvo') / ext-lyxvo.
    module
        .name("lyxvo")
        .class::<NativeRouter>()
        .function(wrap_function!(lyxvo_native_version))
}
