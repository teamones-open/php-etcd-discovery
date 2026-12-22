use super::*;
use etcd_client::{Compare, CompareOp, PutOptions, Txn, TxnOp};
use std::sync::Weak;
use tokio::task::JoinHandle;

// A connection owns only its own generations. Slots are shared across connections,
// but never across hosts. The registry itself keeps no expired generation alive.
pub(super) type Registrations = HashMap<(String, String), Registration>;
type Slot = Mutex<Weak<Generation>>;
#[derive(Default)]
pub(super) struct Registry(Mutex<HashMap<String, Weak<Slot>>>);

impl Registry {
    async fn slot(&self, key: &str) -> Arc<Slot> {
        let mut slots = self.0.lock().await;
        if let Some(slot) = slots.get(key).and_then(Weak::upgrade) {
            return slot;
        }
        if slots.len() >= slots.capacity() {
            slots.retain(|_, slot| slot.strong_count() > 0);
        }
        let slot = Arc::new(Mutex::new(Weak::new()));
        slots.insert(key.to_owned(), Arc::downgrade(&slot));
        slot
    }
}

struct Generation {
    stop: watch::Sender<bool>,
    task: Mutex<Option<JoinHandle<Result<()>>>>,
}

impl Generation {
    fn cancel(&self) {
        self.stop.send_replace(true);
    }
    async fn wait(&self) -> Result<()> {
        let mut task = self.task.lock().await;
        if let Some(handle) = task.as_mut() {
            let result = handle.await;
            *task = None;
            result??;
        }
        Ok(())
    }
}
pub(super) struct Registration {
    _slot: Arc<Slot>,
    generation: Arc<Generation>,
}

pub(super) async fn close_all(registrations: Registrations) {
    for reg in registrations.values() {
        reg.generation.cancel();
    }
    for ((_, key), reg) in registrations {
        if let Err(err) = reg.generation.wait().await {
            log::warn!("stop {key}: {err:#}");
        }
    }
}
// ---------- register ----------

pub(super) async fn register(
    app: &Arc<AppState>,
    etcd_host: &str,
    param: &str,
    registrations: &mut Registrations,
) -> Result<NodeResponse> {
    let register_param: RegisterParam =
        serde_json::from_str(param).map_err(|err| anyhow!("invalid param: {}", err))?;

    let name = validate_key_segment("server name", &register_param.name)?;
    let uuid = validate_key_segment("server uuid", &register_param.uuid)?;
    let port = validate_port(&register_param.port)?;

    let legacy_ip = match resolve_service_ip(&name).await {
        Some(ip) => ip,
        None => local_ipv4(false)?,
    };
    let instance_ip = local_ipv4(true).ok();

    let node = NodeInfo {
        server_host: format!("{}:{}", legacy_ip, port),
        server_name: name.clone(),
        server_id: format!("{}{}/{}", DISCOVERY_PREFIX, name, uuid),
        instance_host: instance_ip
            .map(|ip| format!("{}:{}", ip, port))
            .unwrap_or_default(),
    };
    let (endpoint, state) = app.host(etcd_host).await?;
    let key = node.server_id.clone();
    let value = serde_json::to_vec(&node)?;
    let slot = state.registry.slot(&key).await;
    let mut current = slot.lock().await;
    let mut client = state.client.clone();
    let lease = publish(&mut client, &key, &value, false)
        .await?
        .context("registration conflict")?;
    // No await between successful publication and installing the new owner.
    let previous = current.upgrade();
    if let Some(old) = &previous {
        old.cancel();
    }
    let (stop, rx) = watch::channel(false);
    let task = tokio::spawn(renew(client, key.clone(), value, lease, rx));
    let generation = Arc::new(Generation {
        stop,
        task: Mutex::new(Some(task)),
    });
    *current = Arc::downgrade(&generation);
    drop(current);
    registrations.insert(
        (endpoint, key),
        Registration {
            _slot: slot,
            generation,
        },
    );
    if let Some(old) = previous {
        if let Err(err) = old.wait().await {
            log::warn!("previous lease cleanup: {err:#}");
        }
    }
    Ok(NodeResponse {
        server_host: node.server_host,
        server_name: node.server_name,
        server_id: node.server_id,
        server_hosts: Vec::new(),
    })
}

const REVOKE: Duration = Duration::from_millis(300);
async fn revoke(client: &mut Client, id: i64) -> Result<()> {
    timeout(REVOKE, client.lease_revoke(id))
        .await
        .context("lease revoke timed out")??;
    Ok(())
}

// A dropped publish future (EOF, timeout, shutdown) must not orphan a known grant.
struct PendingGrant(Option<(Client, i64)>);
impl Drop for PendingGrant {
    fn drop(&mut self) {
        if let Some((mut client, id)) = self.0.take() {
            tokio::spawn(async move {
                if let Err(e) = revoke(&mut client, id).await {
                    log::warn!("unused lease {id}: {e:#}");
                }
            });
        }
    }
}

async fn publish(
    client: &mut Client,
    key: &str,
    value: &[u8],
    recovering: bool,
) -> Result<Option<i64>> {
    let id = client.lease_grant(LEASE_TTL, None).await?.id();
    let mut guard = PendingGrant(Some((client.clone(), id)));
    let options = Some(PutOptions::new().with_lease(id));
    if recovering {
        // Only an explicit registration can supersede an existing owner. A delayed
        // retry may arrive after a newer Put, even when its future was cancelled.
        let txn = Txn::new()
            .when([Compare::version(key, CompareOp::Equal, 0)])
            .and_then([TxnOp::put(key, value, options)]);
        if !client.txn(txn).await?.succeeded() {
            return Ok(None);
        }
    } else {
        client.put(key, value, options).await?;
    }
    guard.0 = None;
    Ok(Some(id))
}

async fn keep_alive(client: &mut Client, id: i64) -> Result<()> {
    let (mut keeper, mut stream) = timeout(REQUEST, client.lease_keep_alive(id)).await??;
    loop {
        tokio::time::sleep(Duration::from_secs(KEEPALIVE_INTERVAL_SECS)).await;
        timeout(REQUEST, async {
            keeper.keep_alive().await?;
            let reply = stream.message().await?.context("keepalive ended")?;
            if reply.ttl() <= 0 || reply.id() != id {
                bail!("lease expired");
            }
            Ok::<_, anyhow::Error>(())
        })
        .await??;
    }
}

async fn renew(
    mut client: Client,
    key: String,
    value: Vec<u8>,
    mut id: i64,
    mut stop: watch::Receiver<bool>,
) -> Result<()> {
    loop {
        tokio::select! {biased;
            _ = stop.changed() => return revoke(&mut client,id).await,
            result = keep_alive(&mut client,id) => log::warn!("{key} keepalive ended: {result:?}"),
        }
        if let Err(err) = revoke(&mut client, id).await {
            log::warn!("lost lease {id}: {err:#}");
        }
        let mut backoff = RE_REGISTER_MIN_BACKOFF_SECS;
        loop {
            let retry = async {
                tokio::time::sleep(Duration::from_secs(backoff)).await;
                timeout(REQUEST, publish(&mut client, &key, &value, true)).await?
            };
            let result = tokio::select! {biased;
                _ = stop.changed() => return Ok(()),
                result = retry => result,
            };
            match result {
                Ok(Some(next)) => {
                    id = next;
                    break;
                }
                Ok(None) => {
                    // If revocation failed, our previous lease may still be live.
                    let read = tokio::select! {biased;
                        _ = stop.changed() => return Ok(()),
                        read = timeout(REQUEST,client.get(key.clone(),None)) => read,
                    };
                    if let Ok(Ok(response)) = read {
                        if let Some(kv) = response.kvs().first() {
                            if kv.lease() != id {
                                return Ok(());
                            }
                            break;
                        }
                    }
                }
                Err(err) => log::warn!("retry {key}: {err:#}"),
            }
            backoff = (backoff * 2).min(RE_REGISTER_MAX_BACKOFF_SECS);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    #[tokio::test]
    async fn only_same_host_and_key_share_a_gate() {
        let a = Registry::default();
        let b = Registry::default();
        let gate = a.slot("key").await;
        let _lock = gate.lock().await;
        assert!(a.slot("key").await.try_lock().is_err());
        assert!(a.slot("other").await.try_lock().is_ok());
        assert!(b.slot("key").await.try_lock().is_ok());
    }
}
