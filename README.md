# Workerman-KCP

**中文** | [English](README_EN.md)

[![PHP](https://img.shields.io/badge/PHP-%3E%3D8.1-777BB4.svg)](https://www.php.net/)
[![Workerman](https://img.shields.io/badge/Workerman-5.x-009688.svg)](https://www.workerman.net/)
[![Packagist](https://img.shields.io/packagist/v/tojike/workerman-kcp.svg)](https://packagist.org/packages/tojike/workerman-kcp)
[![kcp-go Compatible](https://img.shields.io/badge/kcp--go-v5%20Wire%20Compatible-00ADD8.svg)](https://github.com/xtaci/kcp-go)
[![License](https://img.shields.io/badge/License-MIT-blue.svg)](MIT-LICENSE.txt)

基于 **Workerman** 实现的纯 PHP、常驻内存、高并发 **KCP 网络框架**。  
无需依赖外部 Go 网关，完整实现 KCP ARQ、Reed-Solomon FEC、AEAD/CFB 加密、OOB 通道与多进程 `SO_REUSEPORT` 分片，并与 [`xtaci/kcp-go`](https://github.com/xtaci/kcp-go) v5 **逐字节互通**。

---

## 核心特性

- **与 `kcp-go` v5 逐包互通**
  - 完整 KCP ARQ 状态机（24B 小端序头部、ACK、RFC 6298 RTT/RTO、快速重传、早期重传、Reno 拥塞控制、零窗口 `WASK`/`WINS` 探测、32 位序列号回绕、死链检测）。
  - 完整加密兼容：`AES-128/192/256-GCM`（AEAD）、`AES-128/192/256-CFB`（随机 16B Nonce + LE CRC32 + 固定 IV）、`SimpleXOR`（PBKDF2-SHA1）及 `none`。
  - 完整 Reed-Solomon FEC 兼容：采用与 `klauspost/reedsolomon` 一致的 `GF(2^8)`（多项式 `0x11d`）Vandermonde 系统矩阵，利用 PHP C 层 `strtr()` LUT + 字符串异或 `^` 实现高性能编解码与擦除恢复，内置重复包过滤、旧分片淘汰、非连续流量跳过校验和 `autoTune` 自动调参。
  - 支持不可靠 **OOB（Out-of-Band）** 数据路径（`0xf3`），绕过可靠字节流且同步刷新会话活跃时间。
- **原生 Workerman 事件与连接模型**
  - 零修改 Workerman 核心文件，通过 `KcpWorker` 继承 `Workerman\Worker`。
  - 提供稳定的长生命周期 `KcpConnection` / `AsyncKcpConnection`（支持 `onConnect`、`onMessage`、`onOob`、`onClose`、`onError`、`onBufferFull`、`onBufferDrain`）。
  - 字节流模式，默认复用 `Workerman\Protocols\Frame`（4B 大端总长）切分业务帧，也可切换自定义 `ProtocolInterface` 或 `null` 裸流。
- **高并发与多驱动支持**
  - 单进程全局最小堆调度器 `KcpScheduler`（`SplPriorityQueue`），空闲会话自动暂停定时调度，避免每连接独立定时器。
  - 单次可读事件批量排空 `recvBatch()`，兼容 `Event` (`libevent`)、`Select`、`Fiber`、`Swow`。
  - 支持 Linux `SO_REUSEPORT` 多 Worker 分片与无锁进程内会话表。
  - 支持 IPv4 / IPv6 双栈通配监听与多网卡 `IPV6_PKTINFO` / `IP_PKTINFO` 源地址保持（不支持平台下默认显式报错，绝不静默错发源地址）。

---

## 架构概览

```text
UDP Socket (IPv4 / IPv6 Dual-Stack, SO_REUSEPORT, PKTINFO, recvBatch)
  │
  ▼
KcpWorker (会话表: localIp#ifIndex|remoteAddr -> KcpSession, conv 重置规则)
  │
  ├── KcpCrypto    (AES-GCM AEAD / AES-CFB + CRC32 / SimpleXOR)
  ├── KcpFec       (GF(2^8) Reed-Solomon 编码/恢复 + autoTune + OOB 0xf3)
  ├── KcpCodec     (24B LE 分段编解码与解复用)
  ├── KcpState     (KCP ARQ 状态机: 发送/接收窗口、ACK、RTO、拥塞控制)
  └── KcpSession   (字节流缓冲 + Frame 业务帧 + 收发背压 + 空闲超时)
        │
        ├──> KcpConnection (onConnect / onMessage / onOob / onClose / onError)
        └──> KcpScheduler  (单进程全局最小堆定时调度 + 空闲会话清理)
```

---

## 目录结构

```text
workerman-kcp/
├── src/
│   └── Kcp/
│       ├── KcpConfig.php           # 协议、FEC、加密、背压、超时与地址策略配置
│       ├── KcpCodec.php            # 24B 小端序 KCP 头部编解码与解复用
│       ├── KcpSegment.php          # KCP 分段定长结构体（免 HashTable 分配）
│       ├── KcpState.php            # KCP ARQ 核心状态机
│       ├── KcpCrypto.php           # AES-GCM / AES-CFB+CRC32 / SimpleXOR
│       ├── KcpFec.php              # GF(2^8) Reed-Solomon FEC + autoTune + OOB
│       ├── KcpScheduler.php        # 全局最小堆 deadline 调度器与空闲清理
│       ├── KcpSnmp.php             # 进程/连接级 SNMP 统计与指标快照（对齐 kcp-go/snmp.go）
│       ├── KcpUdpSocket.php        # IPv4/IPv6、PKTINFO 源地址保持、SO_RCVBUF/SNDBUF/DSCP、批量收包
│       ├── KcpSession.php          # 会话封装（字节流缓冲、Frame 切帧、背压）
│       ├── KcpConnection.php       # 稳定的服务端连接对象
│       ├── KcpWorker.php           # Workerman 服务端 Worker 子类
│       └── AsyncKcpConnection.php  # Workerman 客户端异步 KCP 连接
├── docker/
│   ├── Dockerfile                  # Linux PHP 8.3 (OPcache Tracing JIT) + ext-event + sockets/pcntl/posix
│   ├── docker-compose.yml          # 一键启动 4 Workers ext-event KCP 服务
│   └── server.php                  # 环境变量驱动的常驻 KCP 测试/演示服务端
├── tests/
│   ├── kcp_unit_test.php           # Golden Vector + ARQ + FEC + 生命周期与护栏单测
│   ├── kcp_interop_test.php        # 7 组 PHP <-> kcp-go 双向实网互通测试
│   ├── kcp_bench.php               # 本机吞吐、RTT 与千级空闲会话内存基准
│   ├── fixtures/golden_vectors.json
│   └── interop/main.go             # Go 侧 Golden Vector 生成 / 互通测试 / 压测工具
└── ts-kcp-bench/                   # 零依赖 TypeScript 并发压测客户端与本地实时可视化控制台
```

---

## 安装

```bash
composer require tojike/workerman-kcp
```

### 运行要求

- **PHP** `>= 8.1`（推荐 PHP 8.3+ 并开启 OPcache Tracing JIT）
- **核心依赖**：自动安装 `workerman/workerman` `^5.0`
- **必需扩展**：`openssl`、`sockets`、`json`
- **生产 Linux 强烈推荐**：`ext-event`（`libevent`，替代 `Select`）、`pcntl`、`posix`
  > 注意：加载 `ext-event` 时，`event.so` 必须在 `sockets.so` 之后加载（例如写入 `conf.d/zz-event.ini`）。

---

## 快速开始

### 1. KCP 服务端（Workerman + `ext-event` + 4 Workers）

```php
<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use Workerman\Events\Event;
use Workerman\Kcp\KcpConnection;
use Workerman\Kcp\KcpCrypto;
use Workerman\Kcp\KcpWorker;
use Workerman\Protocols\Frame;
use Workerman\Worker;

// Linux 生产环境强制使用 ext-event 驱动
Worker::$eventLoopClass = Event::class;

// Linux 下监听双栈 [::] 可同时接收 IPv4/IPv6，并统一开启 IPV6_PKTINFO 源地址保持
$worker = new KcpWorker('udp://[::]:9000');
$worker->count = 4;
$worker->reusePort = true;
$worker->eventLoop = Event::class;
$worker->protocol = Frame::class; // 设为 null 则直接收发裸字节流

$key = KcpCrypto::pbkdf2Key('demo-pass', 'demo-salt', 1024, 32);
$worker->kcp
    ->setMtu(1400)
    ->setNoDelay(true, 20, 2, true)
    ->setWindowSize(256, 256)
    ->setAckNoDelay(true)
    ->setFec(4, 2)
    ->setCrypto(KcpCrypto::MODE_AES_GCM, $key)
    ->setReadBuffer(4194304)
    ->setWriteBuffer(4194304)
    ->setDscp(46)
    ->setIdleTimeout(30.0)
    ->setMaxSessions(10000);

// 如需接入 Prometheus 或定时监控，可随时获取本 Worker 的 SNMP 指标快照：
// $snmp = $worker->getSnmpSnapshot(); // pkts / bytes / retransSegs / fecRecovered / inCsumErrors ...

$worker->onConnect = static function (KcpConnection $conn): void {
    echo "Connected: conv={$conn->getConv()} remote={$conn->getRemoteAddress()}\n";
};

$worker->onMessage = static function (KcpConnection $conn, string $data): void {
    // 完整业务帧回显
    $conn->send($data);
};

$worker->onOob = static function (KcpConnection $conn, string $payload): void {
    // 不可靠 OOB 通道（需开启 FEC）
    $conn->sendOob('oob-echo:' . $payload);
};

$worker->onClose = static function (KcpConnection $conn): void {
    echo "Closed: conv={$conn->getConv()}\n";
};

$worker->onError = static function (KcpConnection $conn, int $code, string $msg): void {
    echo "Error ({$code}): {$msg}\n";
};

Worker::runAll();
```

### 2. PHP 异步客户端（`AsyncKcpConnection`）

```php
<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use Workerman\Kcp\AsyncKcpConnection;
use Workerman\Kcp\KcpConfig;
use Workerman\Kcp\KcpConnection;
use Workerman\Kcp\KcpCrypto;
use Workerman\Worker;

$worker = new Worker();
$worker->onWorkerStart = static function (): void {
    $cfg = (new KcpConfig())
        ->setNoDelay(true, 20, 2, true)
        ->setFec(4, 2)
        ->setCrypto(KcpCrypto::MODE_AES_GCM, KcpCrypto::pbkdf2Key('demo-pass', 'demo-salt', 1024, 32));

    $client = new AsyncKcpConnection('udp://127.0.0.1:9000', $cfg);
    $client->onConnect = static function (AsyncKcpConnection $conn): void {
        $conn->send('hello workerman kcp');
        $conn->sendOob('fast-oob-ping');
    };
    $client->onMessage = static function (KcpConnection $conn, string $data): void {
        echo "Recv: {$data}\n";
    };
    $client->onOob = static function (KcpConnection $conn, string $data): void {
        echo "OOB: {$data}\n";
    };
    $client->connect();
};

Worker::runAll();
```

### 3. `kcp-go` 客户端互通示例

```go
key := pbkdf2.Key([]byte("demo-pass"), []byte("demo-salt"), 1024, 32, sha1.New)
block, _ := kcp.NewAESGCMCrypt(key)

sess, err := kcp.DialWithOptions("127.0.0.1:9000", block, 4, 2)
sess.SetStreamMode(true)
sess.SetNoDelay(1, 20, 2, 1)
sess.SetWindowSize(256, 256)
// 若 PHP 侧开启 Frame 协议，写入 4 字节大端总长度前缀 + payload；若 PHP 侧 protocol = null 则直接 Write 原始字节流
```

---

## Docker 一键启动（Linux + `ext-event`）

内置了即开即用的 Linux `ext-event` Docker 环境，默认组合为 **`AES-256-GCM + FEC(4,2) + Frame + 4 Workers`**：

```bash
cd docker
docker compose up -d --build kcp-server
docker logs -f workerman-kcp-event
```

### 支持的环境变量

| 环境变量 | 默认值 | 说明 |
| --- | --- | --- |
| `LISTEN` | `udp://[::]:9000` | 监听地址（Linux 下 `[::]` 双栈同时兼容 IPv4/IPv6 与 `IPV6_PKTINFO`） |
| `WORKERS` | `4` | Worker 进程数 |
| `REUSE_PORT` | `1` | 开启 `SO_REUSEPORT` 内核五元组分片 |
| `CRYPTO` | `aes-gcm` | `none` / `aes-gcm` / `aes-cfb` / `xor` |
| `CRYPTO_PASS` / `CRYPTO_SALT` | `demo-pass` / `demo-salt` | PBKDF2-SHA1 密钥派生参数（`xor` 模式直接使用 `CRYPTO_PASS`） |
| `CRYPTO_KEY_LEN` | `32` | 密钥字节数：`16` / `24` / `32`（对应 AES-128/192/256） |
| `FEC_DS` / `FEC_PS` | `4` / `2` | Reed-Solomon 数据分片 / 校验分片数（均设 `0` 关闭 FEC） |
| `MTU` | `1400` | 外层 UDP 负载 MTU（内部自动扣除加密与 FEC 头开销） |
| `NODELAY` / `INTERVAL` / `RESEND` / `NC` | `1` / `20` / `2` / `1` | KCP `NoDelay` 参数 |
| `SND_WND` / `RCV_WND` | `256` / `256` | 发送/接收窗口（分段数） |
| `IDLE_TIMEOUT` | `30` | 空闲会话超时清理秒数（`0` 关闭） |
| `READ_BUF` / `WRITE_BUF` | `4194304` / `4194304` | UDP 内核收发缓冲区 `SO_RCVBUF`/`SO_SNDBUF`（字节，Compose 默认 4MB，`0` 保持系统默认） |
| `DSCP` | `0` | DiffServ QoS 优先级标记（`0~63`，如 EF=`46`，`0` 不设置） |
| `FRAMED` | `1` | `1` 使用 Workerman `Frame` 协议，`0` 为裸字节流 |
| `ECHO_MODE` | `pid-echo` | `echo` / `pid-echo`（压测包回写 Worker PID）/ `sink` |

---

## 性能基准数据

测试环境：**Intel Core Ultra 5 245K** · Linux Docker 内网（零 NAT）· PHP 8.3.37（**OPcache + Tracing JIT 开启**）+ `ext-event` + `SO_REUSEPORT` + `IPV6_PKTINFO` + `SO_RCVBUF/SO_SNDBUF=4MB` · 统一开启 **`AES-256-GCM + FEC(4,2) + Frame`** · 全部测试 **`err = 0`**：

| 测试项（闭环 `pingpong`） | Workerman PHP（4 Workers） | Workerman PHP（8 Workers） |
| --- | --- | --- |
| **256B 小包 QPS** | `105,149 QPS`（`51.34 MB/s` 双向） | **`171,314 QPS`**（`83.65 MB/s` 双向） |
| **256B RTT (P50 / P99)** | `0.67 / 1.90 ms` | `0.63 / 2.43 ms` |
| **2048B 中包 QPS / 双向吞吐** | `43,505 QPS` / `169.94 MB/s` | **`78,181 QPS`** / **`305.40 MB/s`** |
| **2048B RTT (P50 / P99)** | `1.54 / 4.81 ms` | **`1.08 / 3.30 ms`** |
| **4096B 大包 QPS / 双向吞吐** | `26,387 QPS` / `206.15 MB/s` | **`45,561 QPS`** / **`355.94 MB/s`** |
| **4096B RTT (P50 / P99)** | `2.87 / 6.01 ms` | **`1.92 / 5.34 ms`** |
| **内存占用** | ~`4 MB / Worker`（空闲会话 **`4.16 KB / 连接`**） | ~`4 MB / Worker`（8 进程共 32 MB） |

> **说明**：开启 PHP 8.3 Tracing JIT、定长结构体 `KcpSegment` 及 `4MB` UDP 内核缓冲区后，8 进程通过 `SO_REUSEPORT` 无锁分片在全加密 + RS-FEC 下可稳定达到 **17.1 万 QPS** 与 **355 MB/s 双向吞吐**，且 4096B 大包 `P99` 稳定压在 **`5.34 ms`**。若 `onMessage` 存在重度 CPU 计算，建议通过 Task Worker / 异步队列解耦。

### 弱网实测（Linux `tc netem` 双向对称损伤）

固定 **`AES-256-GCM + Frame + 4 Workers (ext-event) + 4MB UDP Buf + NoDelay(1,20,2,1) + ackNoDelay=1 + sndWnd/rcvWnd=256`**，使用 `ts-kcp-bench` 异步持续流（`32 clients × 30 Hz`，每组 15s 约 14,185 条消息），在客户端与服务端容器 `eth0` **双端对称**注入 `tc qdisc netem`（每组均以内核 `tc -s qdisc` 核验真实丢包率）。全部 24 组实测均保持 **`err = 0`、`inCsumErrors = 0`**、零断连。

#### 1. 256B 小包弱网矩阵（模拟帧同步 / 高频状态同步）

| 网络档位（双向等效） | FEC 配置 | RTT P50 / P95 / P99 (ms) | P99 降幅 | 双向 UDP 带宽 | 服务端重传 (`retrans`) | FEC 恢复 (`fecRec`) |
| --- | --- | --- | --- | --- | --- | --- |
| **N0 内网基线**<br>`~1ms / 0%` | `0:0` | `0.63 / 1.05 / 1.44` | 基线 | `0.66 MB/s` | `0` | `0` |
| | `4:2` | `0.54 / 0.90 / 1.29` | `-10.4%` | `1.26 MB/s` | `0` | `0` |
| | `10:3` | `0.52 / 0.86 / 1.23` | `-14.6%` | `1.02 MB/s` | `0` | `0` |
| **N1 4G / 跨城正常**<br>`~40ms / ~1%` | `0:0` | `40.55 / 53.74 / 93.77` | 基线 | `0.66 MB/s` | `705` | `0` |
| | `4:2` | **`38.83 / 50.91 / 59.50`** | **`-36.5%`** | `1.32 MB/s` | `529` (`-25.0%`) | `5,654` |
| | `10:3` | `39.72 / 52.47 / 74.18` | `-20.9%` | `1.06 MB/s` | `680` (`-3.5%`) | `2,561` |
| **N2 跨国 / 高抖动**<br>`~100ms / ~5%` | `0:0` | `104.76 / 221.17 / 266.48` | 基线 | `0.69 MB/s` | `2,235` | `0` |
| | `4:2` | **`98.07 / 125.02 / 150.39`** | **`-43.6%`** | `1.33 MB/s` | `1,219` (`-45.5%`) | `6,433` |
| | `10:3` | `101.12 / 162.23 / 219.37` | `-17.7%` | `1.08 MB/s` | `1,596` (`-28.6%`) | `3,225` |
| **N3 地铁 / 突发弱网**<br>`~120ms / ~10%` | `0:0` | `141.04 / 307.12 / 424.14` | 基线 | `0.73 MB/s` | `3,854` | `0` |
| | `4:2` | **`120.28 / 166.86 / 228.99`** | **`-46.0%`** | `1.35 MB/s` | `1,878` (`-51.3%`) | `7,371` |
| | `10:3` | `126.27 / 227.58 / 279.35` | `-34.1%` | `1.12 MB/s` | `2,475` (`-35.8%`) | `4,053` |
| **N4 极端弱网 + 乱序**<br>`~160ms / ~19% + 乱序` | `0:0` | `309.18 / 597.67 / 757.08` | 基线 | `0.79 MB/s` | `7,047` | `0` |
| | `4:2` | **`169.71 / 310.48 / 386.86`** | **`-48.9%`** | `1.37 MB/s` | `2,902` (`-58.8%`) | `8,371` |
| | `10:3` | `186.73 / 346.15 / 444.56` | `-41.3%` | `1.19 MB/s` | `4,235` (`-39.9%`) | `4,942` |

#### 2. 2048B 大包弱网对照（单消息跨 2 个 MTU 分片）

| 网络档位（双向等效） | FEC 配置 | RTT P50 / P95 / P99 (ms) | P99 降幅 | 双向 UDP 带宽 | 服务端重传 (`retrans`) | FEC 恢复 (`fecRec`) |
| --- | --- | --- | --- | --- | --- | --- |
| **N0 内网基线**<br>`~1ms / 0%` | `0:0` | `0.65 / 1.02 / 1.43` | 基线 | `4.08 MB/s` | `0` | `0` |
| | `4:2` | `0.81 / 1.27 / 1.73` | `+21.0%` | `9.18 MB/s` | `0` | `0` |
| | `10:3` | `0.84 / 1.32 / 1.96` | `+37.1%` | `7.16 MB/s` | `0` | `0` |
| **N2 跨国 / 高抖动**<br>`~100ms / ~5%` | `0:0` | `118.84 / 233.93 / 283.99` | 基线 | `4.82 MB/s` | `8,372` | `0` |
| | `4:2` | **`106.58 / 127.43 / 142.05`** | **`-50.0%`** | `9.93 MB/s` | `4,791` (`-42.8%`) | `17,066` |
| | `10:3` | `110.58 / 145.74 / 176.08` | `-38.0%` | `8.11 MB/s` | `5,697` (`-32.0%`) | `8,707` |
| **N3 地铁 / 突发弱网**<br>`~120ms / ~10%` | `0:0` | `179.78 / 353.07 / 454.47` | 基线 | `5.26 MB/s` | `12,767` | `0` |
| | `4:2` | `131.89 / 178.57 / 266.14` | `-41.4%` | `10.08 MB/s` | `6,627` (`-48.1%`) | `19,386` |
| | `10:3` | **`139.08 / 198.68 / 258.83`** | **`-43.0%`** | **`8.41 MB/s`** | `7,835` (`-38.6%`) | `10,868` |

<details>
<summary>展开查看复现用 <code>tc netem</code> 对称损伤参数（双端容器均执行 <code>del + add</code>，突发丢包使用标准 Gilbert-Elliott <code>gemodel</code>）</summary>

```bash
# N1 (~40ms RTT / ~1% 双向丢包，实测单向 0.46%~0.57%)
tc qdisc add dev eth0 root netem limit 10000 delay 20ms 5ms distribution normal loss 0.5%

# N2 (~100ms RTT / ~5% 双向丢包，实测单向 2.23%~2.60%)
tc qdisc add dev eth0 root netem limit 10000 delay 50ms 10ms distribution normal loss 2.5%

# N3 (~120ms RTT / ~10% 双向突发丢包，25% 连续突发，实测单向 4.82%~5.16%)
tc qdisc add dev eth0 root netem limit 10000 delay 60ms 15ms distribution normal loss gemodel 3.95% 75%

# N4 (~160ms RTT / ~19% 双向突发丢包 + 乱序，实测单向 9.88%~10.27%)
tc qdisc add dev eth0 root netem limit 10000 delay 80ms 20ms distribution normal loss gemodel 8.33% 75% reorder 5% 50%
```

</details>

> **弱网分析与选型建议**：
> 1. **极端弱网抗队头阻塞**：在 `N4`（~19% 双向突发丢包 + 乱序）下，关闭 FEC 时 ARQ 重传拖累 P50 飙升至 `309.18 ms`（接近物理 RTT 的 2 倍）、P99 达 `757.08 ms`；开启 `FEC(4,2)` 后 P50 直接回落至 **`169.71 ms`**（贴近 160ms 物理基线），P99 骤降 **48.9%** 至 **`386.86 ms`**，服务端重传数下降 **58.8%**。
> 2. **抖动削峰（Hedged Recovery）**：在 `N1`（~1% 丢包）下 `fecRec` 达 `5,654`——当正常抖动导致校验分片先于晚到的数据分片抵达时，RS-FEC 直接提前还原，使 `FEC(4,2)` 不仅将 P99 压低 **36.5%**，还把 P50 压到略低于裸网中位数（`38.83 ms` vs `40.55 ms`）。
> 3. **实测带宽放大与大包拐点**：由于短 ACK 与数据帧（以及 2048B 拆分出的满 MTU + 尾包）共享 FEC 块，校验分片需按块内最大包长补齐，实测线速带宽放大约 **`1.9×~2.2×`（`4:2`）** 与 **`1.5×~1.8×`（`10:3`）**。在 `2048B` + `N3` 突发丢包下，`FEC(10,3)` 凭借更宽的 10 分片条带分散连续突发丢包，P99（`258.83 ms`）与 `FEC(4,2)`（`266.14 ms`）持平且节省约 **17%** UDP 带宽。
> 4. **参数建议**：内网/专线设 `FEC(0,0)`；公网帧同步与低延迟实时交互默认 **`FEC(4,2)`**；带宽敏感或以 2KB+ 大包为主的弱网业务推荐 **`FEC(10,3)`**。

---

## 测试与压测

```bash
# 0. 安装依赖（首次克隆仓库后执行）
composer install

# 1. 单元测试与 kcp-go Golden Vector 校验（160 项断言）
composer test

# 2. PHP <-> kcp-go 双向实网互通测试（7 组全覆盖：AES-GCM/CFB/XOR + FEC + OOB + IPv4/IPv6）
cd tests/interop && go build -o interop . && cd ../..
composer test:interop

# 3. 本机基础基准与千级空闲会话内存测试
composer bench
```

仓库内置了零运行时依赖的 TypeScript 并发压测与本地实时可视化控制台（详见 [ts-kcp-bench/README.md](ts-kcp-bench/README.md)），支持拖动滑块实时调节并发与频率、一键阶梯压测、以及导出 Markdown / 带曲线截图的独立 HTML / JSON 压测报告：

```bash
cd ts-kcp-bench
npm install
npm run ui   # 打开 http://127.0.0.1:3000
```

---

## 分布式部署建议

1. **避免在 `onMessage` 中执行同步阻塞 I/O**：在 `ext-event` 驱动下，阻塞调用会拖慢同 Worker 内所有会话的 ACK 和重传；需落库的写入请走异步队列/Task Worker，或改用 `Swow` 驱动。
2. **分布式水平扩展**（KCP 为有状态协议，同一会话需稳定命中固定节点）：
   - **调度直连（推荐）**：登录/匹配服通过 HTTPS 返回目标 KCP 节点的直连 `IP:Port + Token`，客户端直连节点（零四层代理损耗，房间内广播走本机）。
   - **四层 UDP LB**：使用支持 UDP 五元组一致性哈希的 LVS / 云厂商 NLB。
   - **网关/业务分离**：多台 `KcpWorker` 节点作为接入层，Redis 维护 `uid -> {node, worker, conn_id}` 路由表，配合 Redis Pub/Sub 或 NATS 实现跨节点推送。
3. **不跨机同步 KCP 内部状态**：节点重启、缩容或移动端切网（NAT 端口变更）均视为断连，靠**应用级心跳 + 自动重连 + 业务 Token 恢复**；滚动发布时先摘除新流量并向存量连接下发业务重连指令。
4. **公网安全与内核调优**：
   - 公网固定使用 `AES-256-GCM`，在解密验签层直接拦截伪造 UDP 包。
   - 调大 Linux UDP 缓冲区：`sysctl -w net.core.rmem_max=26214400 net.core.wmem_max=26214400`。

---

## 协议与致谢

- 基于 [Workerman](https://github.com/walkor/workerman)（MIT License）。
- 协议设计及互通验证参照 [kcp-go](https://github.com/xtaci/kcp-go) 与 [KCP](https://github.com/skywind3000/kcp)（MIT License）。
- 本项目以 **MIT License** 开源，详见 [MIT-LICENSE.txt](MIT-LICENSE.txt)
