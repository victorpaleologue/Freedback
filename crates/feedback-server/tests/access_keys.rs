//! Access keys for private servers (ADR 0027).

use std::sync::Arc;

use axum::body::Body;
use axum::http::{Request, StatusCode};
use axum::Router;
use freedback_feedback_server::{build_app, AccessKeys, AppState};
use freedback_protocol::{Annotation, Body as FbBody, Creator, Identity, Motivation, Target};
use freedback_storage::MemoryStore;
use http_body_util::BodyExt;
use serde_json::{json, Value};
use tower::ServiceExt;

const APP: &str = "app-key-0123456789abcdef";
const READ: &str = "read-key-0123456789abcdef";

fn server(app: &[&str], read: &[&str]) -> Router {
    let owned = |keys: &[&str]| keys.iter().map(|k| k.to_string()).collect();
    let keys = AccessKeys::new(owned(app), owned(read)).unwrap();
    build_app(
        AppState::new(Arc::new(MemoryStore::new()), "http://test.local")
            .with_cors_permissive(true)
            .with_access_keys(keys),
    )
}

async fn send(
    app: &Router,
    method: &str,
    uri: &str,
    key: Option<&str>,
    body: Option<&Value>,
) -> (StatusCode, axum::http::HeaderMap, Value) {
    let mut req = Request::builder()
        .method(method)
        .uri(uri)
        .header("content-type", "application/json");
    if let Some(key) = key {
        req = req.header("Freedback-Key", key);
    }
    let body = body.map_or(Body::empty(), |b| Body::from(b.to_string()));
    let res = app.clone().oneshot(req.body(body).unwrap()).await.unwrap();
    let (parts, body) = res.into_parts();
    let bytes = body.collect().await.unwrap().to_bytes();
    let json = serde_json::from_slice(&bytes).unwrap_or(Value::Null);
    (parts.status, parts.headers, json)
}

fn signed(identity: &Identity) -> Value {
    let mut ann = Annotation::new(
        Motivation::Assessing,
        Target::Iri("https://example.com/".into()),
        vec![FbBody::star(4.0)],
    )
    .with_created("2026-06-21T10:00:00Z")
    .with_creator(Creator::new(identity.issuer_id().unwrap()));
    identity.sign_annotation(&mut ann).unwrap();
    serde_json::to_value(ann).unwrap()
}

#[tokio::test]
async fn publishing_needs_the_app_key() {
    let app = server(&["another-app-key-0123456789", APP], &[READ]);
    let ann = signed(&Identity::generate());
    for key in [None, Some(""), Some(READ), Some("app-key-0123456789abcdeX")] {
        for body in [ann.clone(), json!([ann])] {
            let (status, _, _) = send(&app, "POST", "/annotations/", key, Some(&body)).await;
            assert_eq!(status, StatusCode::UNAUTHORIZED, "{key:?}");
        }
    }
    for uri in ["/submit/x", "/submit/mangrove/x"] {
        let (status, _, _) = send(&app, "PUT", uri, None, None).await;
        assert_eq!(status, StatusCode::UNAUTHORIZED, "{uri}");
    }
    let (status, _, _) = send(&app, "POST", "/annotations/", Some(APP), Some(&ann)).await;
    assert_eq!(status, StatusCode::CREATED);
}

#[tokio::test]
async fn an_app_key_does_not_replace_the_signature() {
    let app = server(&[APP], &[]);
    let mut ann = signed(&Identity::generate());
    ann.as_object_mut().unwrap().remove("signature");
    let (status, _, _) = send(&app, "POST", "/annotations/", Some(APP), Some(&ann)).await;
    assert_eq!(status, StatusCode::UNAUTHORIZED);
}

#[tokio::test]
async fn reading_needs_the_read_key() {
    let app = server(&[APP], &[READ]);
    let requests = [
        ("GET", "/annotations/"),
        ("HEAD", "/annotations/"),
        ("GET", "/annotations/abc"),
        ("POST", "/annotations/by-id"),
        ("GET", "/tombstones"),
        ("GET", "/sync?target=x"),
        ("POST", "/negentropy"),
        ("GET", "/no-such-route"),
    ];
    for (method, uri) in requests {
        for key in [None, Some(APP)] {
            let (status, _, _) = send(&app, method, uri, key, None).await;
            assert_eq!(status, StatusCode::UNAUTHORIZED, "{method} {uri} {key:?}");
        }
        let (status, _, _) = send(&app, method, uri, Some(READ), None).await;
        assert_ne!(status, StatusCode::UNAUTHORIZED, "{method} {uri}");
    }
    let (_, headers, _) = send(&app, "GET", "/annotations/", Some(READ), None).await;
    assert_eq!(headers["cache-control"], "private, no-cache");
}

#[tokio::test]
async fn erasure_and_discovery_need_no_key() {
    let app = server(&[APP], &[READ]);
    let (_, _, doc) = send(&app, "GET", "/.well-known/freedback", None, None).await;
    assert_eq!(doc["keyRequired"], json!(["publish", "read"]));
    let (status, _, _) = send(&app, "GET", "/", None, None).await;
    assert_eq!(status, StatusCode::OK);
    let (status, _, _) = send(&app, "OPTIONS", "/annotations/", None, None).await;
    assert!(status.is_success());
    // Unsigned, so refused, but by the ownership check and not for want of a key.
    let doc = json!({ "type": "Delete", "annotation": "abc", "created": "2026-06-21T10:00:00Z" });
    let (status, _, _) = send(&app, "DELETE", "/annotations/abc", None, Some(&doc)).await;
    assert_eq!(status, StatusCode::NOT_FOUND);
}

#[tokio::test]
async fn each_side_can_be_closed_alone() {
    let ann = signed(&Identity::generate());
    let publish_only = server(&[APP], &[]);
    let (status, headers, _) = send(&publish_only, "GET", "/annotations/", None, None).await;
    assert_eq!(status, StatusCode::OK);
    assert_eq!(headers["cache-control"], "max-age=30");

    let read_only = server(&[], &[READ]);
    let (status, _, _) = send(&read_only, "POST", "/annotations/", None, Some(&ann)).await;
    assert_eq!(status, StatusCode::CREATED);

    let (_, _, doc) = send(
        &server(&[], &[]),
        "GET",
        "/.well-known/freedback",
        None,
        None,
    )
    .await;
    assert!(doc.get("keyRequired").is_none());
}

#[test]
fn short_keys_are_refused() {
    assert!(AccessKeys::new(vec!["short".into()], vec![]).is_err());
    assert!(AccessKeys::new(vec![], vec![String::new()]).is_err());
}
