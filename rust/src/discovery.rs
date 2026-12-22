use super::*;
use etcd_client::{EventType, GetOptions, WatchOptions};
use std::collections::HashSet;
use tokio::sync::OnceCell;
use tokio::time::Instant;

const PROGRESS: Duration = Duration::from_secs(2);
const MAX_AGE: Duration = Duration::from_secs(5);

#[derive(Default)]
struct Snapshot {
    nodes: Vec<NodeInfo>,
    hosts: Vec<String>,
}
impl Snapshot {
    fn from_nodes(nodes: &HashMap<String, NodeInfo>) -> Self {
        let mut hosts: Vec<_> = nodes
            .values()
            .filter(|n| !n.server_host.is_empty() && !n.instance_host.is_empty())
            .map(|n| n.instance_host.clone())
            .collect();
        hosts.sort_unstable();
        hosts.dedup();
        Self {
            nodes: nodes.values().cloned().collect(),
            hosts,
        }
    }
    fn pick(&self) -> NodeResponse {
        let node = &self.nodes[rand::thread_rng().gen_range(0..self.nodes.len())];
        NodeResponse {
            server_name: node.server_name.clone(),
            server_host: node.server_host.clone(),
            server_id: node.server_id.clone(),
            server_hosts: self.hosts.clone(),
        }
    }
}

type Nodes = HashMap<String, HashMap<String, NodeInfo>>;
enum Status {
    Pending,
    Failed,
    Ready(Instant, HashMap<String, Snapshot>),
}
impl Status {
    fn pick(&self, name: String) -> Result<NodeResponse> {
        if let Self::Ready(last, services) = self {
            if last.elapsed() < MAX_AGE {
                return Ok(match services.get(&name) {
                    Some(s) => s.pick(),
                    None => NodeResponse {
                        server_name: name,
                        ..Default::default()
                    },
                });
            }
        }
        bail!("etcd discovery not synchronized")
    }
}

#[derive(Default)]
pub(super) struct Discovery(OnceCell<watch::Receiver<Status>>);

pub(super) async fn discover(
    app: &Arc<AppState>,
    etcd_host: &str,
    param: &str,
) -> Result<NodeResponse> {
    let request: RegisterParam = serde_json::from_str(param)?;
    let name = validate_key_segment("server name", &request.name)?;
    let (_, host) = app.host(etcd_host).await?;
    let mut rx = host
        .discovery
        .0
        .get_or_init(|| async {
            let (tx, rx) = watch::channel(Status::Pending);
            let mut shutdown = app.shutdown.subscribe();
            let mut client = host.client.clone();
            // A cancelled first caller must not leave an initialized but unserviced cache.
            tokio::spawn(async move {
                tokio::select! {
                    _ = shutdown.wait_for(|v|*v) => (),
                    _ = synchronize(&mut client,&tx) => (),
                    _ = tx.closed() => (),
                }
            });
            rx
        })
        .await
        .clone();
    let status = timeout(REQUEST, rx.wait_for(|v| !matches!(v, Status::Pending))).await??;
    status.pick(name)
}

async fn synchronize(client: &mut Client, tx: &watch::Sender<Status>) {
    let mut delay = 1;
    loop {
        if let Err(err) = sync_once(client, tx).await {
            let previous = tx.send_replace(Status::Failed);
            if matches!(previous, Status::Ready(..)) {
                delay = 1;
            }
            log::warn!("etcd discovery failed, resync in {delay}s: {err:#}");
        }
        tokio::time::sleep(Duration::from_secs(delay)).await;
        delay = (delay * 2).min(5);
    }
}

async fn sync_once(client: &mut Client, tx: &watch::Sender<Status>) -> Result<()> {
    let reply = timeout(
        REQUEST,
        client.get(DISCOVERY_PREFIX, Some(GetOptions::new().with_prefix())),
    )
    .await??;
    let start = reply
        .header()
        .context("missing snapshot revision")?
        .revision()
        + 1;
    let mut nodes = Nodes::new();
    for kv in reply.kvs() {
        if let Some(n) = decode_node(
            std::str::from_utf8(kv.key()).unwrap_or_default(),
            kv.value(),
        ) {
            nodes
                .entry(n.server_name.clone())
                .or_default()
                .insert(n.server_id.clone(), n);
        }
    }
    follow(client, tx, nodes, start).await
}

async fn follow(
    client: &mut Client,
    tx: &watch::Sender<Status>,
    mut nodes: Nodes,
    start: i64,
) -> Result<()> {
    let options = WatchOptions::new().with_prefix().with_start_revision(start);
    let mut stream = timeout(REQUEST, client.watch(DISCOVERY_PREFIX, Some(options))).await??;
    let mut created = false;
    loop {
        let message = match timeout(PROGRESS, stream.message()).await {
            Ok(response) => response?,
            Err(_) => timeout(PROGRESS, async {
                stream.request_progress().await?;
                stream.message().await
            })
            .await
            .context("watch progress timed out")??,
        }
        .context("watch closed")?;
        if message.canceled() || message.compact_revision() > 0 {
            bail!(
                "watch cancelled; compact revision {}",
                message.compact_revision()
            );
        }
        if message.created() {
            created = true;
            let services = nodes
                .iter()
                .map(|(k, v)| (k.clone(), Snapshot::from_nodes(v)))
                .collect();
            tx.send_replace(Status::Ready(Instant::now(), services));
        }
        if !created {
            bail!("watch not created");
        }
        let mut dirty = HashSet::new();
        for event in message.events() {
            let Some(kv) = event.kv() else { continue };
            let Ok(key) = std::str::from_utf8(kv.key()) else {
                continue;
            };
            let Some((name, _)) = key
                .strip_prefix(DISCOVERY_PREFIX)
                .and_then(|k| k.split_once('/'))
            else {
                continue;
            };
            dirty.insert(name);
            let entry = nodes.entry(name.to_owned()).or_default();
            if let Some(node) =
                decode_node(key, kv.value()).filter(|_| event.event_type() == EventType::Put)
            {
                entry.insert(key.to_owned(), node);
            } else {
                entry.remove(key);
                if entry.is_empty() {
                    nodes.remove(name);
                }
            }
        }
        let changes: Vec<_> = dirty
            .into_iter()
            .map(|name| (name, nodes.get(name).map(Snapshot::from_nodes)))
            .collect();
        tx.send_modify(|status| {
            if let Status::Ready(last, services) = status {
                *last = Instant::now();
                for (name, snapshot) in changes {
                    if let Some(s) = snapshot {
                        services.insert(name.to_owned(), s);
                    } else {
                        services.remove(name);
                    }
                }
            }
        });
    }
}
pub(super) fn decode_node(key: &str, value: &[u8]) -> Option<NodeInfo> {
    let node: NodeInfo = serde_json::from_slice(value).ok()?;
    let parts: Vec<&str> = key.split('/').collect();
    if parts.len() != 3
        || format!("{}/", parts[0]) != DISCOVERY_PREFIX
        || parts[1].is_empty()
        || parts[2].is_empty()
        || node.server_name != parts[1]
        || node.server_id != key
    {
        return None;
    }

    let mut node = node;
    if !node.instance_host.is_empty() && !valid_instance_addr(&node.instance_host) {
        node.instance_host.clear();
    }
    Some(node)
}

#[cfg(test)]
mod tests {
    use super::*;
    #[cfg(unix)]
    #[tokio::test]
    #[ignore = "requires a local ETCD_BIN; starts a disposable, loopback-only server"]
    async fn compacted_watch_resyncs_and_keeps_following() -> Result<()> {
        use std::process::{Child, Command};
        struct Fixture(Child, std::path::PathBuf);
        impl Drop for Fixture {
            fn drop(&mut self) {
                let _ = self.0.kill();
                let _ = self.0.wait();
                let _ = std::fs::remove_dir_all(&self.1);
            }
        }
        let bin = std::env::var("ETCD_BIN")?;
        let client_port = TcpListener::bind("127.0.0.1:0").await?;
        let peer_port = TcpListener::bind("127.0.0.1:0").await?;
        let endpoint = format!("http://{}", client_port.local_addr()?);
        let peer = format!("http://{}", peer_port.local_addr()?);
        let dir = std::env::temp_dir().join(format!("sidecar-{}", rand::random::<u64>()));
        std::fs::create_dir(&dir)?;
        drop((client_port, peer_port));
        let child = Command::new(bin)
            .env_clear()
            .arg("--data-dir")
            .arg(&dir)
            .args([
                "--name",
                "local",
                "--listen-client-urls",
                &endpoint,
                "--advertise-client-urls",
                &endpoint,
                "--listen-peer-urls",
                &peer,
                "--initial-advertise-peer-urls",
                &peer,
                "--initial-cluster",
                &format!("local={peer}"),
                "--log-level",
                "error",
            ])
            .spawn()?;
        let mut fixture = Fixture(child, dir);
        timeout(Duration::from_secs(15), async {
            let mut cli = Client::connect([&endpoint], None).await?;
            loop {
                if fixture.0.try_wait()?.is_some() {
                    bail!("fixture exited");
                }
                if cli.status().await.is_ok() {
                    break;
                }
                tokio::time::sleep(Duration::from_millis(100)).await;
            }
            let key = "discovery/orders/abc";
            let payload = |host: &str| {
                serde_json::json!({"server_name":"orders","server_host":host,"server_id":key})
                    .to_string()
            };
            let start = cli
                .put(key, payload("one"), None)
                .await?
                .header()
                .unwrap()
                .revision();
            let latest = cli
                .put(key, payload("two"), None)
                .await?
                .header()
                .unwrap()
                .revision();
            cli.compact(latest, None).await?;
            let (tx, mut rx) = watch::channel(Status::Pending);
            let err = follow(&mut cli, &tx, Nodes::new(), start)
                .await
                .unwrap_err();
            assert!(err.to_string().contains("watch cancelled"), "{err}");
            tx.send_replace(Status::Failed);
            let mut reader = cli.clone();
            let task = tokio::spawn(async move { synchronize(&mut reader, &tx).await });
            for expected in ["two", "three", ""] {
                if expected == "three" {
                    cli.put(key, payload(expected), None).await?;
                }
                if expected.is_empty() {
                    cli.delete(key, None).await?;
                }
                let _seen = rx
                    .wait_for(|state| {
                        state
                            .pick("orders".into())
                            .is_ok_and(|v| v.server_host == expected)
                    })
                    .await?;
            }
            task.abort();
            Ok::<_, anyhow::Error>(())
        })
        .await?
    }
    #[test]
    fn only_fresh_snapshot_can_report_empty() {
        for state in [
            Status::Pending,
            Status::Failed,
            Status::Ready(Instant::now() - MAX_AGE, HashMap::new()),
        ] {
            assert!(state.pick("svc".into()).is_err());
        }
        let empty = Status::Ready(Instant::now(), HashMap::new())
            .pick("svc".into())
            .unwrap();
        assert_eq!(empty.server_name, "svc");
        assert!(serde_json::to_value(empty)
            .unwrap()
            .get("server_hosts")
            .is_none());
    }
    #[test]
    fn distinct_candidates_do_not_change_registration_weights() {
        let mut nodes = HashMap::new();
        for (i, ip) in ["b", "a", "a", ""].iter().enumerate() {
            nodes.insert(
                i.to_string(),
                NodeInfo {
                    instance_host: ip.to_string(),
                    server_host: "service".into(),
                    ..Default::default()
                },
            );
        }
        let s = Snapshot::from_nodes(&nodes);
        assert_eq!(s.nodes.len(), 4);
        s.pick().server_hosts.clear();
        assert_eq!(s.pick().server_hosts, ["a", "b"]);
    }
}
