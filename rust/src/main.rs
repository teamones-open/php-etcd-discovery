use std::collections::HashMap;
use std::net::{IpAddr, Ipv4Addr, SocketAddr};
use std::sync::Arc;
use std::time::Duration;

use anyhow::{anyhow, bail, Context, Result};
use etcd_client::{Client, ConnectOptions};
use futures_util::{SinkExt, StreamExt};
use rand::Rng;
use serde::{Deserialize, Serialize};
use tokio::net::{TcpListener, TcpStream};
use tokio::sync::{mpsc, watch, Mutex};
use tokio::time::timeout;
use tokio_tungstenite::tungstenite::Message;
mod discovery;
mod registration;
use discovery::{discover, Discovery};
use registration::{register, Registrations, Registry};

const LISTEN_ADDR: &str = "127.0.0.1:8083";
const DISCOVERY_PREFIX: &str = "discovery/";
const LEASE_TTL: i64 = 10;
const KEEPALIVE_INTERVAL_SECS: u64 = 3;
const RE_REGISTER_MIN_BACKOFF_SECS: u64 = 1;
const RE_REGISTER_MAX_BACKOFF_SECS: u64 = 5;
const REQUEST: Duration = Duration::from_secs(5);
const IDLE: Duration = Duration::from_secs(30);
const SHUTDOWN_GRACE: Duration = Duration::from_millis(400);

// ---------- 线上协议（与 Go 版逐字对齐） ----------

#[derive(Deserialize)]
struct WsMsgBody {
    #[serde(default)]
    method: String,
    #[serde(default)]
    etcd_host: String,
    #[serde(default)]
    param: String,
}

#[derive(Serialize, Deserialize, Clone, Default)]
struct NodeInfo {
    #[serde(default)]
    server_host: String,
    #[serde(default)]
    server_name: String,
    #[serde(default)]
    server_id: String,
    #[serde(default, skip_serializing_if = "String::is_empty")]
    instance_host: String,
}

#[derive(Serialize, Deserialize, Clone, Default)]
struct NodeResponse {
    #[serde(default)]
    server_host: String,
    #[serde(default)]
    server_name: String,
    #[serde(default)]
    server_id: String,
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    server_hosts: Vec<String>,
}

#[derive(Serialize)]
struct WsResponse {
    method: String,
    code: i32,
    msg: String,
    data: NodeResponse,
}

#[derive(Deserialize)]
struct RegisterParam {
    #[serde(default)]
    uuid: String,
    #[serde(default)]
    name: String,
    #[serde(default)]
    port: String,
}

// ---------- 共享状态 ----------

struct HostState {
    client: Client,
    discovery: Discovery,
    registry: Registry,
}

struct AppState {
    hosts: Mutex<HashMap<String, Arc<HostState>>>,
    shutdown: watch::Sender<bool>,
}

impl AppState {
    async fn host(&self, etcd_host: &str) -> Result<(String, Arc<HostState>)> {
        let normalized = normalize_etcd_host(etcd_host)?;

        if let Some(state) = self.hosts.lock().await.get(&normalized) {
            return Ok((normalized, state.clone()));
        }
        if normalized.starts_with("https://") {
            bail!("HTTPS requires TLS support; this build has no TLS transport");
        }
        let options = ConnectOptions::new().with_connect_timeout(REQUEST);
        let client = timeout(REQUEST, Client::connect([&normalized], Some(options)))
            .await?
            .with_context(|| format!("create etcd client {}", normalized))?;
        let mut hosts = self.hosts.lock().await;
        let state = hosts
            .entry(normalized.clone())
            .or_insert_with(|| {
                Arc::new(HostState {
                    client,
                    discovery: Discovery::default(),
                    registry: Registry::default(),
                })
            })
            .clone();
        Ok((normalized, state))
    }
}

// ---------- 入口 ----------

fn main() -> Result<()> {
    let runtime = tokio::runtime::Builder::new_multi_thread()
        .enable_all()
        .build()?;
    let result = runtime.block_on(serve());
    // A cancelled lookup_host can still be in a blocking system resolver.
    runtime.shutdown_timeout(Duration::from_millis(25));
    result
}

async fn serve() -> Result<()> {
    env_logger::Builder::from_env(env_logger::Env::default().default_filter_or("info")).init();

    let listener = TcpListener::bind(LISTEN_ADDR)
        .await
        .with_context(|| format!("bind {}", LISTEN_ADDR))?;
    log::info!("php etcd client listening on {}", LISTEN_ADDR);

    let (shutdown_tx, _shutdown_rx) = watch::channel(false);
    let app = Arc::new(AppState {
        hosts: Mutex::new(HashMap::new()),
        shutdown: shutdown_tx.clone(),
    });

    let mut connections = tokio::task::JoinSet::new();
    let signal = shutdown_signal();
    tokio::pin!(signal);
    loop {
        tokio::select! {
            _ = &mut signal => {
                log::info!("shutdown signal received");
                let _ = shutdown_tx.send(true);
                break;
            }
            Some(Err(err)) = connections.join_next(), if !connections.is_empty() => log::warn!("connection task: {err}"),
            accepted = listener.accept() => {
                match accepted {
                    Ok((stream, peer)) => {
                        let app = app.clone();
                        let shutdown = app.shutdown.subscribe();
                        connections.spawn(async move {
                            if let Err(err) = handle_connection(stream, peer, app, shutdown).await {
                                log::debug!("connection {} closed: {}", peer, err);
                            }
                        });
                    }
                    Err(err) => log::warn!("accept err: {}", err),
                }
            }
        }
    }

    drop(listener);
    // PHP 的故障重启宽限为 500ms。清理完成即退出，远端失联时依靠 TTL。
    if timeout(SHUTDOWN_GRACE, async {
        while let Some(result) = connections.join_next().await {
            if let Err(err) = result {
                log::warn!("shutdown: {err}");
            }
        }
    })
    .await
    .is_err()
    {
        log::warn!("shutdown deadline reached; pending leases will expire");
    }
    log::info!("stopped");
    Ok(())
}

async fn shutdown_signal() {
    #[cfg(unix)]
    {
        use tokio::signal::unix::{signal, SignalKind};
        let mut term = match signal(SignalKind::terminate()) {
            Ok(stream) => stream,
            Err(_) => {
                let _ = tokio::signal::ctrl_c().await;
                return;
            }
        };
        tokio::select! {
            _ = tokio::signal::ctrl_c() => {}
            _ = term.recv() => {}
        }
    }
    #[cfg(not(unix))]
    {
        let _ = tokio::signal::ctrl_c().await;
    }
}

async fn handle_connection(
    stream: TcpStream,
    peer: SocketAddr,
    app: Arc<AppState>,
    mut shutdown: watch::Receiver<bool>,
) -> Result<()> {
    // 与 Go 版一致：只接受本机回环连接
    if !peer.ip().is_loopback() {
        bail!("non-loopback client rejected: {}", peer);
    }

    use tokio_tungstenite::tungstenite::protocol::WebSocketConfig;
    let config = WebSocketConfig {
        max_message_size: Some(64 * 1024),
        max_frame_size: Some(64 * 1024),
        ..Default::default()
    };
    let ws = tokio::select! {
        _ = shutdown.wait_for(|v| *v) => return Ok(()),
        socket = timeout(REQUEST, tokio_tungstenite::accept_async_with_config(stream,Some(config))) => socket??,
    };
    let (mut write, mut read) = ws.split();
    let (tx, mut rx) = mpsc::channel(64);
    let mut registrations = Registrations::default();
    // Read independently of the ordered request loop so EOF cancels a stalled RPC.
    let reader = async {
        loop {
            match timeout(IDLE, read.next())
                .await
                .context("websocket idle timeout")?
            {
                Some(Ok(Message::Close(_))) | None => return Ok(()),
                Some(Ok(message)) => tx
                    .try_send(message)
                    .map_err(|_| anyhow!("request backlog exceeded"))?,
                Some(Err(e)) => return Err(e.into()),
            }
        }
    };
    let writer = async {
        timeout(REQUEST, write.send(Message::Text("PONG".into()))).await??;
        while let Some(frame) = rx.recv().await {
            let reply = match frame {
                Message::Ping(bytes) => Message::Pong(bytes),
                Message::Text(_) | Message::Binary(_) => {
                    let Ok(text) = frame.into_text() else {
                        continue;
                    };
                    let body = if text.trim().eq_ignore_ascii_case("PING") {
                        "PONG".to_owned()
                    } else {
                        handle_message(&app, &text, &mut registrations).await
                    };
                    Message::Text(body)
                }
                _ => continue,
            };
            timeout(REQUEST, write.send(reply)).await??;
        }
        Ok(())
    };
    let result = tokio::select! {
        _ = shutdown.wait_for(|v| *v) => Ok(()),
        status = reader => status,
        status = writer => status,
    };
    registration::close_all(registrations).await;
    result
}

async fn handle_message(
    app: &Arc<AppState>,
    text: &str,
    registrations: &mut Registrations,
) -> String {
    let request: WsMsgBody = match serde_json::from_str(text) {
        Ok(body) => body,
        Err(err) => {
            return json(&WsResponse {
                method: String::new(),
                code: -4000000,
                msg: format!("invalid request: {}", err),
                data: NodeResponse::default(),
            });
        }
    };

    let result = timeout(REQUEST, async {
        match request.method.as_str() {
            "register" => register(app, &request.etcd_host, &request.param, registrations).await,
            "discovery" => discover(app, &request.etcd_host, &request.param).await,
            _ => Err(anyhow!("Method does not exist")),
        }
    })
    .await
    .unwrap_or_else(|_| Err(anyhow!("etcd operation timed out")));

    match result {
        Ok(data) => json(&WsResponse {
            method: request.method,
            code: 200,
            msg: String::new(),
            data,
        }),
        Err(err) => {
            log::warn!("method {} err: {}", request.method, err);
            json(&WsResponse {
                method: request.method,
                code: -4000000,
                msg: err.to_string(),
                data: NodeResponse::default(),
            })
        }
    }
}

fn json(response: &WsResponse) -> String {
    serde_json::to_string(response).unwrap_or_else(|_| {
        "{\"method\":\"\",\"code\":-4000000,\"msg\":\"marshal error\",\"data\":{\"server_host\":\"\",\"server_name\":\"\",\"server_id\":\"\"}}".to_string()
    })
}

// ---------- 工具 ----------

fn validate_key_segment(label: &str, value: &str) -> Result<String> {
    let value = value.trim();
    if value.is_empty() {
        bail!("{} does not exist", label);
    }
    if value.len() > 255 || value.contains('/') || value.chars().any(|c| c.is_control()) {
        bail!("invalid {}: {:?}", label, value);
    }
    Ok(value.to_string())
}

fn validate_port(value: &str) -> Result<u16> {
    let port: u16 = value
        .trim()
        .parse()
        .map_err(|_| anyhow!("invalid server port: {:?}", value))?;
    if port == 0 {
        bail!("invalid server port: {:?}", value);
    }
    Ok(port)
}

fn normalize_etcd_host(raw: &str) -> Result<String> {
    let value = raw.trim();
    let (scheme, addr) = value.split_once("://").unwrap_or(("http", value));
    let scheme = scheme.to_ascii_lowercase();
    let addr = addr.strip_suffix('/').unwrap_or(addr);
    if !matches!(scheme.as_str(), "http" | "https")
        || addr.contains(['/', '?', '#', '@'])
        || addr.chars().any(char::is_whitespace)
    {
        bail!("invalid etcd endpoint");
    }
    let (host, port) = split_host_port(addr)?;
    let host = if addr.starts_with('[') {
        format!("[{}]", host.parse::<std::net::Ipv6Addr>()?)
    } else {
        if host.is_empty()
            || !host
                .bytes()
                .all(|c| c.is_ascii_alphanumeric() || matches!(c, b'-' | b'_' | b'.'))
        {
            bail!("invalid etcd hostname")
        }
        host.to_ascii_lowercase()
    };
    if !port.bytes().all(|b| b.is_ascii_digit()) {
        bail!("invalid etcd port")
    }
    Ok(format!("{scheme}://{host}:{}", validate_port(&port)?))
}

fn split_host_port(value: &str) -> Result<(String, String)> {
    if let Some(rest) = value.strip_prefix('[') {
        let (host, port) = rest
            .split_once("]:")
            .ok_or_else(|| anyhow!("invalid Etcd host: {:?}", value))?;
        return Ok((host.to_string(), port.to_string()));
    }
    let (host, port) = value
        .rsplit_once(':')
        .ok_or_else(|| anyhow!("invalid Etcd host: {:?}", value))?;
    Ok((host.to_string(), port.to_string()))
}

fn valid_instance_addr(addr: &str) -> bool {
    let (host, port) = match split_host_port(addr) {
        Ok(pair) => pair,
        Err(_) => return false,
    };
    let ok_ip = host
        .parse::<Ipv4Addr>()
        .map(|ip| {
            !ip.is_loopback() && !ip.is_unspecified() && !ip.is_multicast() && !ip.is_link_local()
        })
        .unwrap_or(false);
    let ok_port = port.parse::<u16>().map(|p| p > 0).unwrap_or(false);
    ok_ip && ok_port
}

async fn resolve_service_ip(name: &str) -> Option<Ipv4Addr> {
    if name.trim().is_empty() {
        return None;
    }
    let addrs = tokio::net::lookup_host((name, 0)).await.ok()?;
    addrs.into_iter().find_map(|addr| match addr.ip() {
        IpAddr::V4(ip) => Some(ip),
        IpAddr::V6(_) => None,
    })
}

fn local_ipv4(instance: bool) -> Result<Ipv4Addr> {
    let interfaces = if_addrs::get_if_addrs().context("enumerate interfaces")?;
    let mut selected: Option<Ipv4Addr> = None;

    for interface in interfaces {
        if interface.is_loopback() {
            continue;
        }
        let IpAddr::V4(ip) = interface.ip() else {
            continue;
        };
        if ip.is_loopback() || ip.is_link_local() || ip.is_unspecified() {
            continue;
        }

        if instance {
            if let Some(previous) = selected {
                if previous != ip {
                    bail!("multiple local IPv4 addresses");
                }
            }
            selected = Some(ip);
        } else {
            return Ok(ip);
        }
    }

    selected.ok_or_else(|| anyhow!("未连接网络"))
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::discovery::decode_node;

    fn app() -> Arc<AppState> {
        Arc::new(AppState {
            hosts: Mutex::new(HashMap::new()),
            shutdown: watch::channel(false).0,
        })
    }

    #[test]
    fn endpoint_identity() {
        assert_eq!(
            normalize_etcd_host("ETCD:02379").unwrap(),
            normalize_etcd_host("http://etcd:2379/").unwrap()
        );
        assert_ne!(
            normalize_etcd_host("https://etcd:2379").unwrap(),
            normalize_etcd_host("etcd:2379").unwrap()
        );
    }

    #[tokio::test]
    async fn failed_pull_is_not_an_empty_service() {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap().to_string();
        drop(listener);
        assert!(discover(&app(), &addr, r#"{"name":"orders"}"#)
            .await
            .is_err());
    }

    #[tokio::test]
    async fn pending_pull_is_not_an_empty_service() {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let addr = listener.local_addr().unwrap().to_string();
        let state = app();
        let first = {
            let state = state.clone();
            let addr = addr.clone();
            tokio::spawn(async move { discover(&state, &addr, r#"{"name":"orders"}"#).await })
        };
        let _peer = tokio::time::timeout(Duration::from_secs(2), listener.accept())
            .await
            .unwrap()
            .unwrap();
        let next = tokio::time::timeout(
            Duration::from_millis(100),
            discover(&state, &addr, r#"{"name":"orders"}"#),
        )
        .await;
        first.abort();
        assert!(!matches!(next, Ok(Ok(_))));
    }

    #[test]
    fn key_segment_validation() {
        assert!(validate_key_segment("server name", "teamones-saas").is_ok());
        assert!(validate_key_segment("server name", "  ").is_err());
        assert!(validate_key_segment("server name", "a/b").is_err());
        assert!(validate_key_segment("server name", "a\nb").is_err());
        assert!(validate_key_segment("server name", &"a".repeat(256)).is_err());
    }

    #[test]
    fn port_validation() {
        assert_eq!(validate_port("8080").unwrap(), 8080);
        assert!(validate_port("0").is_err());
        assert!(validate_port("65536").is_err());
        assert!(validate_port("abc").is_err());
    }

    #[test]
    fn etcd_host_normalization() {
        assert!(normalize_etcd_host("127.0.0.1:2379").is_ok());
        assert!(normalize_etcd_host("http://etcd:2379").is_ok());
        assert!(normalize_etcd_host("https://etcd:2379/").is_ok());
        assert!(normalize_etcd_host("").is_err());
        assert!(normalize_etcd_host("etcd").is_err());
        assert!(normalize_etcd_host("http://etcd:2379/path").is_err());
        assert!(normalize_etcd_host("http://etcd:2379?x=1").is_err());
        assert!(normalize_etcd_host("ftp://etcd:2379").is_err());
        assert!(normalize_etcd_host("etcd:0").is_err());
    }

    #[test]
    fn endpoint_adds_scheme() {
        assert_eq!(
            normalize_etcd_host("etcd:2379").unwrap(),
            "http://etcd:2379"
        );
        assert_eq!(
            normalize_etcd_host("http://etcd:2379").unwrap(),
            "http://etcd:2379"
        );
    }

    #[test]
    fn instance_addr_validation() {
        assert!(valid_instance_addr("10.0.0.5:8080"));
        assert!(!valid_instance_addr("127.0.0.1:8080"));
        assert!(!valid_instance_addr("10.0.0.5:0"));
        assert!(!valid_instance_addr("10.0.0.5"));
    }

    #[test]
    fn decode_node_checks_identity() {
        let node = NodeInfo {
            server_host: "10.0.0.5:8080".into(),
            server_name: "saas".into(),
            server_id: "discovery/saas/u1".into(),
            instance_host: String::new(),
        };
        let value = serde_json::to_vec(&node).unwrap();
        assert!(decode_node("discovery/saas/u1", &value).is_some());
        assert!(decode_node("discovery/other/u1", &value).is_none());
        assert!(decode_node("discovery/saas/u2", &value).is_none());
    }

    #[test]
    fn invalid_instance_host_is_dropped() {
        let node = NodeInfo {
            server_host: "10.0.0.5:8080".into(),
            server_name: "saas".into(),
            server_id: "discovery/saas/u1".into(),
            instance_host: "127.0.0.1:8080".into(),
        };
        let value = serde_json::to_vec(&node).unwrap();
        let decoded = decode_node("discovery/saas/u1", &value).unwrap();
        assert!(decoded.instance_host.is_empty());
    }
}
