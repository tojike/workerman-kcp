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
├── docs/
│   ├── WEAK_NETWORK.md             # 完整弱网、突发、黑洞、拥塞与 kcp-go/TCP 对照实测报告（中文）
│   ├── WEAK_NETWORK_EN.md          # Full weak-network & congestion benchmark report (English)
│   └── weaknet/                    # 一键复现脚本与 136 组原始 JSON 结果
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

### 弱网实测摘要（Linux `tc netem` 双向对称损伤，3× 重复中位数）

固定 **`AES-256-GCM + Frame + 4 Workers (ext-event) + 4MB UDP Buf`**，`ts-kcp-bench` 异步持续流（`32 clients × 30 Hz`，256B），并与同条件 **Workerman 明文 `TCP_NODELAY + Frame`** 基线对照；全套 136 组实测（含 2048B 大包、平均 4 包长突发 `gemodel r=25%`、黑洞断网恢复、`NC=0` Reno 限速瓶颈、以及真 **`kcp-go` v5 ↔ PHP 弱网互通**）详见完整报告 **[docs/WEAK_NETWORK.md](docs/WEAK_NETWORK.md)**（原始数据：[docs/weaknet/results.json](docs/weaknet/results.json)，复现脚本：[docs/weaknet/run_weaknet.ps1](docs/weaknet/run_weaknet.ps1)）。

| 网络条件（双端 `tc netem` 双向等效） | 明文 TCP P50 / P99 | KCP `FEC(0:0)` P50 / P99 | KCP `FEC(4:2)` P50 / P99 | KCP `FEC(10:3)` P50 / P99 | KCP `4:2` vs TCP (P99) |
| --- | --- | --- | --- | --- | --- |
| **N0 内网基线** (`~1ms / 0%`) | **`0.12 / 0.32 ms`** | `0.59 / 1.19 ms` | `0.60 / 1.38 ms` | `0.63 / 1.31 ms` | 无损内网 TCP 更低 |
| **N1 4G 正常** (`~40ms / ~1%`) | `40.56 / 105.80 ms` | `40.50 / 84.52 ms` | **`38.66 / 58.72 ms`** | `39.79 / 76.82 ms` | **`-44.5%`** (1.8×) |
| **N2 跨国高抖动** (`~100ms / ~5%`) | `109.60 / 332.53 ms` | `105.44 / 264.80 ms` | **`97.96 / 153.15 ms`** | `101.46 / 226.96 ms` | **`-53.9%`** (2.2×) |
| **N3 高丢包短突发** (`~120ms / ~10%`) | `175.33 / 545.21 ms` | `140.84 / 411.43 ms` | **`120.50 / 240.40 ms`** | `126.75 / 279.17 ms` | **`-55.9%`** (2.3×) |
| **B1 真 4 包突发** (`~120ms / ~10%, r=25%`) | `172.50 / 606.80 ms` | `141.71 / 406.33 ms` | **`122.02 / 287.12 ms`** | `128.40 / 301.42 ms` | **`-52.7%`** (2.1×) |
| **N4 极端 + 乱序** (`~160ms / ~19% + 乱序`) | `388.98 / 1,461.18 ms` | `302.23 / 770.98 ms` | **`169.99 / 386.90 ms`** | `185.58 / 436.13 ms` | **`-73.5%`** (**3.8×**) |

> **核心结论**（详情、3× 极差、计数器对账与 2048B/CPU/黑洞/拥塞明细见 [docs/WEAK_NETWORK.md](docs/WEAK_NETWORK.md)）：
> - **端到端完整性与真 `kcp-go` v5 弱网互通**：全部非断网实测（含 7 组原生 `kcp-go` v5 ↔ PHP 在 `N3 / B1 / N4` 下的 `256B` & `2048B` 互通）均达成 **`errors = seqErr = payloadErr = inCsumErrors = 0`**；纯 PHP 4 Workers 在 `N4` 256B 仅占 **`16.7%` 总 CPU**（`4.2%/Worker`），2048B `B1` 下仅占 **`32.3%` 总 CPU**（`8.1%/Worker`）。
> - **带宽放大与选型**：实测线速 UDP 放大为 **`1.7×~2.3×`（`4:2`）** 与 **`1.5×~1.8×`（`10:3`）**。低延迟小包弱网推荐 `FEC(4:2)`；2KB+ 大包或长突发（4 包连续丢）下 `FEC(10:3)` P99 持平甚至更优且省 ~17% 带宽；在 **4 Mbps 带宽受限瓶颈**下，开启 Reno（`NC=0`）+ 关闭 FEC 相比 `NC=1 + FEC(4:2)` 吞吐提升 **4.2×**、P99 降 **3.6×**。
> - **断网恢复边界**：`NoDelay(1,20,2,1)` + 默认 `deadLink=20` 下，`200ms / 1s` 全断网黑洞 **100% 存活无损续传**，持续 `5s+` 全断网按预期触及 `deadLink` 断链（如需无重连抗 10s 黑洞，可调高 `setDeadLink()`）。

---

## 测试与压测

本版复用无状态时钟，并由 KCP 状态机批量切分流模式数据。上表保留历史基准。Windows PHP 8.3.37 本机运行 `composer bench` 时，1,000 个 AES-GCM + FEC(4,2) 空闲会话的 PHP 堆增量从 4.06 MiB 降到 2.90 MiB。该值不含操作系统套接字缓冲区或在途数据。

服务端不会因尾随 ACK 或单独的窗口控制包创建会话。已有会话的 conv 冲突时，仅允许以完整的 PUSH 首段（sn 为 0）发起替换。乱序到达的数据首包、ACK 与数据合包以及 OOB 首包仍可创建新会话。

```bash
# 0. 安装依赖（首次克隆仓库后执行）
composer install

# 1. 单元测试与 kcp-go Golden Vector 校验（175 项断言）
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

## 开发建议

在 `ext-event` 驱动下，`KcpWorker` 单进程内所有会话共享同一个事件循环，**`onMessage` 中切忌执行同步阻塞 I/O**（如同步 PDO、同步 `curl` / `phpredis`），否则会拖慢同 Worker 内所有连接的 KCP ACK 与重传调度。

`KcpWorker` 与原生 Workerman 一样，会自动把持久连接注册到 `$worker->connections[$conn->id]`。但需注意：**`$conn->id` 仅在单个 Worker 进程内自增**，多进程（`count > 1` + `reusePort = true`）下连接对象归属于各自进程，跨进程回发需拼装全局 `client_id`（建议格式：`"{$nodeId}:{$worker->id}:{$pid}:{$conn->id}"`，附带 `$pid` 防止 Worker 重启后 `id` 归零造成旧回包串号）。

### 1. 跨进程异步投递与 `client_id` 回发（类 GatewayWorker 模式，推荐）

适合存在 MySQL 落库、第三方 HTTP、重 CPU 计算或跨节点推送的业务：`onMessage` 仅做解包与非阻塞投递，由独立业务 Worker 消费并按 `client_id` 推回所属 `KcpWorker`。

```php
<?php

use Workerman\Kcp\KcpConnection;
use Workerman\Kcp\KcpWorker;
use Workerman\Redis\Client as AsyncRedis;

$nodeId = 'kcp-1';

$worker->onWorkerStart = static function (KcpWorker $w) use ($nodeId): void {
    $pid = getmypid();
    $channel = "kcp:push:{$nodeId}:{$w->id}";

    // 1. 使用非阻塞异步客户端订阅本 Worker 专属回发通道（也可用 workerman/channel 或内部 AsyncTcpConnection）
    $sub = new AsyncRedis('redis://127.0.0.1:6379');
    $sub->subscribe([$channel], static function (string $ch, string $raw) use ($w, $pid): void {
        [$targetPid, $connId, $payload] = json_decode($raw, true);
        if ((int)$targetPid !== $pid) {
            return; // 丢弃 Worker 重启前的过期任务，防止串号
        }
        $conn = $w->connections[(int)$connId] ?? null;
        if ($conn instanceof KcpConnection && !$conn->isClosed()) {
            $conn->send($payload); // 不可靠低延迟数据可用 $conn->sendOob($payload)
        }
    });

    // 2. 复用的异步投递客户端（切勿在 onMessage 中使用同步 Redis/PDO）
    $w->asyncPub = new AsyncRedis('redis://127.0.0.1:6379');
};

$worker->onMessage = static function (KcpConnection $conn, string $data) use ($nodeId): void {
    /** @var KcpWorker $w */
    $w = $conn->worker;
    $clientId = "{$nodeId}:{$w->id}:" . getmypid() . ":{$conn->id}";

    // 非阻塞投递给独立业务 Worker，立即返回，不阻塞事件循环
    $w->asyncPub->lPush('biz:tasks', json_encode([
        'client_id' => $clientId,
        'payload'   => $data,
    ], JSON_UNESCAPED_UNICODE));
};
```

> 业务 Worker 消费 `biz:tasks` 完成慢查询/落库后，按 `explode(':', $clientId)` 拆出 `[$nodeId, $workerId, $pid, $connId]`，向 `kcp:push:{$nodeId}:{$workerId}` 执行 `PUBLISH` 即可安全回发。

### 2. 同进程内直接使用 Workerman 异步 I/O 客户端（最轻量）

对于简单的缓存查询、异步鉴权或内部微服务调用，可直接在 `onMessage` 中使用 `workerman/redis`、`workerman/http-client` 或 `AsyncTcpConnection`，在回调中闭包捕获 `$conn` 回发（发送前务必判 `!$conn->isClosed()`）：

```php
$worker->onMessage = static function (KcpConnection $conn, string $data) use ($asyncRedis): void {
    $asyncRedis->get("token:{$data}", static function (?string $uid) use ($conn): void {
        if (!$conn->isClosed()) {
            $conn->send($uid !== null ? "ok:{$uid}" : 'unauthorized');
        }
    });
};
```

### 3. 高频帧同步 / 房间服：纯内存热路径 + 异步结算落库

- **登录/匹配走 HTTP**：认证、查库、发 Token 与分配目标 KCP 节点在常规 HTTP 接口完成，对局热路径不碰数据库。
- **进程内内存广播**：在 `KcpWorker` 内维护 `$rooms[$roomId][$conn->id] = $conn`（`onClose` 时清理），`onMessage` 纯内存收帧，`Timer::repeat` 定时遍历房间内连接调用 `$c->send()` / `$c->sendOob()`。
- **异步结算落库**：对局结束或关键事件再通过方式 1 异步扔进队列落库。
- **遗留同步代码兼容**：若现有业务强依赖同步 PDO/ORM 难以改造，可将事件循环切换为 `Workerman\Events\Swow` 驱动，在协程中执行 I/O 以避免阻塞 KCP 定时调度；但超高频低延迟场景仍优先推荐 **`ext-event` + 异步解耦**。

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
- 本项目以 **MIT License** 开源，详见 [MIT-LICENSE.txt](MIT-LICENSE.txt)。[🌙](https://github.com/tojike/workerman-kcp/tree/main/tests/compare/54279050 "还有一帧，留给翻到这里的你")
