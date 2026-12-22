use futures_util::{SinkExt, StreamExt};
use tokio_tungstenite::tungstenite::Message;

#[tokio::main]
async fn main() -> anyhow::Result<()> {
    let url = std::env::args()
        .nth(1)
        .unwrap_or_else(|| "ws://127.0.0.1:8083".to_string());
    let mut payload = std::env::args()
        .nth(2)
        .unwrap_or_else(|| "PING".to_string());
    if let Some(path) = payload.strip_prefix('@') {
        payload = std::fs::read_to_string(path)?;
    }

    use anyhow::{ensure, Context};
    use tokio::time::{timeout, Duration};
    let mut ws = timeout(Duration::from_secs(9), async {
        let (mut ws, _) = tokio_tungstenite::connect_async(url).await?;
        let greeting = ws.next().await.context("missing greeting")??;
        ensure!(greeting.to_text()? == "PONG", "invalid greeting");
        println!("greeting: PONG");
        let ping = payload.trim().eq_ignore_ascii_case("PING");
        ws.send(Message::Text(payload)).await?;
        let reply = ws.next().await.context("missing reply")??;
        let text = reply.to_text()?;
        println!("response: {text}");
        if ping {
            ensure!(text == "PONG", "invalid heartbeat");
        } else {
            ensure!(
                serde_json::from_str::<serde_json::Value>(text)?["code"] == 200,
                "request failed"
            );
        }
        Ok::<_, anyhow::Error>(ws)
    })
    .await??;

    // 可选：保持连接 N 秒（验证注册在连接存活期间是否持续）
    let hold: u64 = std::env::args()
        .nth(3)
        .and_then(|v| v.parse().ok())
        .unwrap_or(0);
    if hold > 0 {
        let deadline = tokio::time::Instant::now() + std::time::Duration::from_secs(hold);
        loop {
            let left = deadline.saturating_duration_since(tokio::time::Instant::now());
            if left.is_zero() {
                break;
            }
            match timeout(left.min(Duration::from_secs(10)), ws.next()).await {
                Ok(Some(Ok(Message::Close(_)))) | Ok(None) => {
                    anyhow::bail!("connection closed early")
                }
                Ok(Some(Ok(_))) => {}
                Ok(Some(Err(e))) => return Err(e.into()),
                Err(_) if left > Duration::from_secs(10) => {
                    timeout(Duration::from_secs(3), async {
                        ws.send(Message::Text("PING".into())).await?;
                        ensure!(
                            ws.next().await.context("disconnected")??.to_text()? == "PONG",
                            "heartbeat failed"
                        );
                        Ok::<_, anyhow::Error>(())
                    })
                    .await??;
                }
                Err(_) => break,
            }
        }
        println!("held {}s", hold);
    }

    timeout(Duration::from_secs(2), ws.close(None)).await??;
    Ok(())
}
