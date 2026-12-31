//! Access keys: closing a server to the public (ADR 0027).
//!
//! Off by default. An *app key* lets a client publish and nothing else; a *read
//! key* lets it read and nothing else. Neither identifies an author: every
//! annotation is still signed (or sent with a bearer token) as usual. Erasure
//! needs no key, because the author's signature already proves the right to it.

use std::sync::Arc;

use axum::extract::{Request, State};
use axum::http::{header, HeaderMap, HeaderValue, Method};
use axum::middleware::Next;
use axum::response::{IntoResponse, Response};

use crate::error::ApiError;

/// The request header that carries an app key or a read key.
pub const KEY_HEADER: &str = "freedback-key";

/// Shorter keys could be guessed.
const MIN_KEY_LEN: usize = 20;

/// The keys that open this server. An empty list leaves that side public.
#[derive(Debug, Clone, Default)]
pub struct AccessKeys {
    app: Vec<String>,
    read: Vec<String>,
}

impl AccessKeys {
    /// Build from the two lists of keys. Fails on a key that is too short.
    pub fn new(app: Vec<String>, read: Vec<String>) -> Result<Self, String> {
        if app.iter().chain(&read).any(|k| k.len() < MIN_KEY_LEN) {
            return Err(format!(
                "access keys must have at least {MIN_KEY_LEN} characters"
            ));
        }
        Ok(Self { app, read })
    }

    /// Whether publishing needs an app key.
    pub fn restricts_publishing(&self) -> bool {
        !self.app.is_empty()
    }

    /// Whether reading needs a read key.
    pub fn restricts_reading(&self) -> bool {
        !self.read.is_empty()
    }
}

/// What a request asks for. Anything unrecognized counts as reading, so that a
/// route added later is closed until someone decides otherwise.
enum Access {
    Open,
    Publish,
    Read,
}

fn access_needed(method: &Method, path: &str) -> Access {
    match path {
        _ if method == Method::OPTIONS || method == Method::DELETE => Access::Open,
        "/" | "/.well-known/freedback" => Access::Open,
        "/annotations/" if method == Method::POST => Access::Publish,
        _ if path.starts_with("/submit/") => Access::Publish,
        _ => Access::Read,
    }
}

/// Compare without revealing, by the time it takes, how much of a key is right.
fn same(a: &str, b: &str) -> bool {
    a.len() == b.len() && a.bytes().zip(b.bytes()).fold(0, |d, (x, y)| d | (x ^ y)) == 0
}

fn has_key(headers: &HeaderMap, keys: &[String]) -> bool {
    let sent = headers.get(KEY_HEADER).and_then(|v| v.to_str().ok());
    sent.is_some_and(|sent| keys.iter().fold(false, |ok, k| same(sent, k) | ok))
}

/// Middleware: refuse a request that lacks the key it needs with a `401`.
pub async fn gate(State(keys): State<Arc<AccessKeys>>, req: Request, next: Next) -> Response {
    let access = access_needed(req.method(), req.uri().path());
    match access {
        Access::Publish if keys.restricts_publishing() && !has_key(req.headers(), &keys.app) => {
            return ApiError::unauthorized("publishing here needs an app key").into_response();
        }
        Access::Read if keys.restricts_reading() && !has_key(req.headers(), &keys.read) => {
            return ApiError::unauthorized("reading here needs a read key").into_response();
        }
        _ => {}
    }
    let mut res = next.run(req).await;
    if keys.restricts_reading() && !matches!(access, Access::Open) {
        // A shared cache must never hand this to someone without the key.
        res.headers_mut().insert(
            header::CACHE_CONTROL,
            HeaderValue::from_static("private, no-cache"),
        );
    }
    res
}
