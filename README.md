# php-etcd-discovery

[![Php Version](https://img.shields.io/badge/php-%3E=8.1-brightgreen.svg)](https://secure.php.net/)
[![Workerman Version](https://img.shields.io/badge/workerman-%3E=5.1-brightgreen.svg)](https://github.com/walkor/Workerman)
[![imi License](https://img.shields.io/badge/license-Apache%202.0-brightgreen.svg)](https://github.com/cgpipline/strack/blob/master/LICENSE)


PHP版本，基于Workerman的ETCD服务注册和发现

- 支持http服务
- 支持 text 协议的 rpc 服务（测试）
- 自带熔断器
- 支持 K8S service ip 自动获取，非K8S环境自动获取本地ip

# 架构

![image](./PHP_ETCD.jpg)

### 3.x 可选：按实例熔断

- 在**调用方**配置 `discovery.circuit_breaker = ['mode' => 'adaptive', 'unavailable_codes' => []]`。只影响 `setServerHost()` 的 HTTP 请求。省略配置或显式 `setHost()` 保留旧 URL+方法策略；不会叠加两种熔断，也不自动重试。
- **按 `服务名 + 实例 IPv4:port` 熔断**，状态放在本机 APCu，需要 64 位 PHP、`apc.enable_cli=1` 和同一 Workerman master fork 的 worker；独立 master / Pod 不共享。收到有效成功响应清零，累计 6 个失败（普通业务拒绝既不增加也不清零）后隔离该地址，请求发送前可改选其他实例，不重放 POST。
- **恢复靠真实业务请求，不是等时间到了就全部放开。** 隔离 1 秒后，多 worker 原子竞争同一地址的试探资格；独占试探得到有效 2xx 后再隔 1 秒，连续两次成功才完全放开。失败或仅返回业务拒绝仍隔离。没有来流就不会主动试探；试探 worker 异常退出，租约在请求超时加 1 秒后可重新竞争。APCu 被清空或 master 重启会丢失本机统计。
- 传输失败、HTTP 5xx、以及明确配置的 HTTP 2xx 非零系统码算失败；普通业务拒绝和收到的 4xx（含 408、429）不算下游故障，客户端自身超时仍算失败。不要按消息文字猜测。开路、无节点、下游不可用抛 `teamones\breaker\DownstreamUnavailable`，原数值异常码保留；宿主可单独映射 HTTP 503，不能把所有业务异常都映射为 503。
- 如果页面显示 `Server internal error`，先核对真实 HTTP 状态和响应体。`500/503` 会计失败；`200 + 纯文本错误页` 会报解析错误，但不计为实例故障，也不算恢复成功。生产端应返回真实 5xx，或使用能与一般业务错误区分的非零系统码；不能凭错误文案触发容器重启。
- 熔断只影响调用方的请求选择。本包不提供健康端点，也不触发容器重启；需要自愈时，由业务宿主提供探测端点并由部署平台配置探测与重启策略。
- **启用前提**：3.0.3 不更新内置 Go 客户端。随包的旧客户端只提供 `server_host`，这类部署请保持默认旧模式。仅在独立的发现端已经提供 `server_hosts`，且确认各副本有独立注册 UUID、候选都是真实可达的实例 `IP:port` 时，才能开启 `adaptive`。列表为空时明确报无实例，不回退到 ClusterIP。直连实例绕过 K8s Service 的 readiness，不能用 readiness 代替注册摘除/业务入口排空；请核实 NetworkPolicy、实际监听端口、多网卡地址和鉴权。
- 本版不包含 APCu 实例名单短缓存或 HTTP 连接复用。可选实例熔断使用 APCu 存放熔断状态，与实例名单缓存无关。

回归：`composer test`。在启用 CLI APCu、pcntl 且装有 Composer 依赖的 Linux PHP 8.5 中执行 `php tests/AdaptiveHttpTest.php`，用两个真实 HTTP 实例验证多 worker 熔断共享、健康地址切换、独立 master 隔离、试探失败再试及恢复吞吐；不需要业务 Redis/etcd。

#### 可选：Google SRE 式按实例概率限流

上面「6 次失败开路、两次试探恢复」是 `adaptive` 的默认适配器 `half_open`。也可以只在调用方切换到 `google_sre`，用概率准入替代它，而不是叠加两种策略：

```php
// etcd 配置的 discovery 下
'circuit_breaker' => ['mode' => 'adaptive', 'adapter' => 'google_sre', 'unavailable_codes' => []],
```

- 这是客户端自适应拒绝，不是固定 QPS 配额。在最近 10 秒（40 个 250 ms 桶）里，`T = 有效成功 + 下游故障 + 本地拒绝`，`A = 有效成功`。拒绝概率为 `max(0, (T - 5 - K*A)/(T + 1)) * (1 - working/40)`，其中 `K = max(1.1, 1.5 - 0.4*failing/40)`。按时间从旧到新：有失败的桶归零 working，否则有成功就加一；有成功的桶归零 failing，否则有失败就加一。空桶和只有本地拒绝的桶不改变两者。普通业务拒绝不入窗口。
- 参照 [go-zero v1.11.0 googleBreaker](https://github.com/zeromicro/go-zero/blob/v1.11.0/core/breaker/googlebreaker.go)，适配 APCu 多进程：独立按服务和实例统计；首次进入概率区间便启动保底时钟，超过 1 秒未放行时，有新请求才竞争一次保底放行。它**不独占普通概率放行，也没有硬开路或两次试探的状态**。有效成功和旧数据退出窗口都会降低拒绝率；持续失败时仍可能有请求到达坏实例。
- 本地拒绝只换尚未尝试的候选；没有候选通过就本地返回原异常码 `-500500`。已发送的 POST 不重放。两个适配器各用独立的 APCu 键，切换不迁移历史。可在原 Linux 集成环境运行 `php tests/GoogleSreHttpTest.php` 验证请求实际去向。

灰度回退：删除 `adapter`（或设为 `half_open`）并按宿主流程重载调用方 worker，回到实例级硬熔断。撤销整个 `adaptive` 配置则恢复读取 `server_host` 后再考虑回滚注册端。

# 安装

```
composer require teamones/etcd-discovery
```

# 版本兼容

| 版本 | PHP | Workerman | illuminate/redis | 说明 |
| --- | --- | --- | --- | --- |
| 3.x | >= 8.1 | ^5.1 | ^10.0 \|\| ^11.0 \|\| ^12.0 | 适配 webman 2.x / PHP 8.5 |
| 2.x | >= 7.4 | ^4.0.4 | ~8.20 | 兼容 webman 1.x，后续只做缺陷修复 |

从 2.x 升级到 3.x 的变更点：

- 不再支持 PHP 7.4 / 8.0，最低 PHP 8.1；Workerman 最低 5.1。
- `illuminate/redis` 主版本从 8 提升到 10/11/12。`Illuminate\Redis\RedisManager` 的构造签名（`$app, $driver, $config`）与 `Connections\Connection` 的魔术调用在 10–12 中保持不变，因此 `teamones\cache\Client` 与 `teamones\breaker\RedisAdapter` 的调用方式无需改动。
- 内部所用 Workerman API（`AsyncTcpConnection` 的 `connect/reconnect/cancelReconnect/getStatus`、`Timer::add/del`、`onMessage/onError/onClose/onWebSocketConnect`）在 5.1+ 中均保留，协程模式为可选能力，本组件按非协程方式运行。
- 配置项与 `config-example.php` 未变更，2.x 的 `config/etcd.php` 可直接沿用。

# 配合 webman 框架使用说明

## etcd 配置文件

**.env 增加**
```dotenv
# 当前服务注册到etcd名称
belong_system='project'

# etcd服务地址
etcd_host=10.168.30.25:2379

# webman 服务端口
host_port=8080
```

**/config/etcd.php配置**

```php
<?php
return [
    'discovery' => [
        'etcd_host' => env("etcd_host", ''),
        'server_name' => env("belong_system", ''),
        'server_uuid' => \Webpatser\Uuid\Uuid::generate()->string,
        'server_port' => env("host_port", 8080),
        'discovery_name' => ['im', 'saas', 'log', 'media'], // 要发现的服务名
        'legacy_cache_write' => false, // 全量升级默认关闭；仅在旧新 Worker 共存时临时开启。
        'cache_ttl' => 5, // 每个被发现服务独立缓存的有效期（秒）
        'request_timeout' => 5000, // HTTP 总超时（毫秒）
        'connect_timeout' => 500, // HTTP 连接超时（毫秒）
        'log' => runtime_path() . '/logs/etcd.log',
        'cache' => runtime_path() . '/logs'
    ]
];
```

## etcd-go 服务进程 随着 start.php 启动

**在start.php 增加以下代码**

```php
// Worker::$onMasterReload = function () 上面增加

// 拉起etcd服务
if (class_exists('teamones\process\EtcdGoServer')) {
    \teamones\process\EtcdGoServer::exec();

    // Workerman 关闭杀死 etcd服务
    worker::$onMasterStop = function () {
        \teamones\process\EtcdGoServer::kill();
    };
}
```

## 注册 etcd process worker 进程

**在 /config/process.php中增加**

```php
// etcd 对象
    'etcd' => [
        'handler' => teamones\process\Etcd::class,
        'count' => 1
    ],
```

## 基于 http 协议 curl 服务调用

**默认使用http协议**

```php
<?php

use teamones\Request;

$data = Request::connection()
            ->setHeader([
                'X-Userinfo' => request()->getXUserInfo(), // 一般需要传递用户信息
            ])
            ->setServerHost('im') // 请求服务名
            ->setRoute('options/get_business_mode') // 路由地址
            ->setMethod('POST') // 请求方式
            ->request();
```
