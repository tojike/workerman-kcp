# Workerman-KCP

[中文](README.md) | **English**

[![PHP](https://img.shields.io/badge/PHP-%3E%3D8.1-777BB4.svg)](https://www.php.net/)
[![Workerman](https://img.shields.io/badge/Workerman-5.x-009688.svg)](https://www.workerman.net/)
[![Packagist](https://img.shields.io/packagist/v/tojike/workerman-kcp.svg)](https://packagist.org/packages/tojike/workerman-kcp)
[![kcp-go Compatible](https://img.shields.io/badge/kcp--go-v5%20Wire%20Compatible-00ADD8.svg)](https://github.com/xtaci/kcp-go)
[![License](https://img.shields.io/badge/License-MIT-blue.svg)](MIT-LICENSE.txt)

A pure-PHP, resident-memory, high-concurrency **KCP networking framework** built on **Workerman**.  
No external Go gateway required — implements KCP ARQ, Reed-Solomon FEC, AEAD/CFB packet encryption, OOB channel, and Linux `SO_REUSEPORT` multi-worker sharding with **bit-for-bit wire compatibility** with [`xtaci/kcp-go`](https://github.com/xtaci/kcp-go) v5.

---

## Key Features

- **Wire-Compatible with `kcp-go` v5**
  - Complete KCP ARQ state machine (24B little-endian header, ACK, RFC 6298 RTT/RTO, fast & early retransmit, Reno congestion control, zero-window `WASK`/`WINS` probing, 32-bit sequence wraparound, dead-link detection).
  - Full crypto compatibility: `AES-128/192/256-GCM` (AEAD), `AES-128/192/256-CFB` (16B random nonce + LE CRC32 + fixed IV), `SimpleXOR` (PBKDF2-SHA1), and `none`.
  - Full Reed-Solomon FEC compatibility: `GF(2^8)` (`0x11d`) Vandermonde systematic matrix matching `klauspost/reedsolomon`, accelerated in pure PHP via C-level `strtr()` 256-byte LUT + native string XOR (`^`), with duplicate filtering, completed-group skipping, stale shard-set eviction, RTO-based parity skipping, and `autoTune`.
  - Unreliable **OOB (Out-of-Band)** channel (`0xf3`) bypassing the reliable byte stream while refreshing session liveness.
- **Native Workerman Programming Model**
  - Zero modifications to Workerman core — `KcpWorker` cleanly extends `Workerman\Worker`.
  - Stable, long-lived `KcpConnection` and `AsyncKcpConnection` objects (`onConnect`, `onMessage`, `onOob`, `onClose`, `onError`, `onBufferFull`, `onBufferDrain`).
  - Reliable byte-stream mode with Workerman's `Frame` (4-byte big-endian total length) framing by default, or pluggable `ProtocolInterface` / `null` raw stream.
- **High Concurrency & Multi-Driver Architecture**
  - Single global min-heap deadline scheduler (`KcpScheduler` backed by `SplPriorityQueue`) with automatic idle-session suspension and heap compaction — zero per-session timer/coroutine explosion.
  - Batched UDP socket draining (`recvBatch()`) per readable event, compatible with `Event` (`libevent`), `Select`, `Fiber`, and `Swow`.
  - Linux `SO_REUSEPORT` multi-worker sharding with lock-free per-worker session ownership and configurable `maxSessions` flood guard.
  - IPv4/IPv6 dual-stack wildcard listening with `IPV6_PKTINFO`/`IP_PKTINFO` local source-address & interface preservation (fails loudly under `strictLocalAddress = true` when unsupported rather than silently misrouting replies).

---

## Architecture

```text
UDP Socket (IPv4 / IPv6 Dual-Stack, SO_REUSEPORT, PKTINFO, recvBatch)
  │
  ▼
KcpWorker (Session Map: localIp#ifIndex|remoteAddr -> KcpSession, conv reset guard)
  │
  ├── KcpCrypto    (AES-GCM AEAD / AES-CFB + CRC32 / SimpleXOR)
  ├── KcpFec       (GF(2^8) Reed-Solomon encode/recover + autoTune + OOB 0xf3)
  ├── KcpCodec     (24B LE segment codec & packet demux)
  ├── KcpState     (KCP ARQ state machine: windows, ACK, RTO, congestion control)
  └── KcpSession   (Stream recv buffer + Frame framing + backpressure + idle timeout)
        │
        ├──> KcpConnection (onConnect / onMessage / onOob / onClose / onError)
        └──> KcpScheduler  (Global min-heap deadline scheduler + idle reaper)
```

---

## Directory Structure

```text
workerman-kcp/
├── src/
│   └── Kcp/
│       ├── KcpConfig.php           # Protocol, FEC, crypto, backpressure, timeout & address config
│       ├── KcpCodec.php            # 24B LE KCP header codec & packet inspection
│       ├── KcpSegment.php          # Typed KCP segment struct (avoids HashTable allocation)
│       ├── KcpState.php            # KCP ARQ state machine
│       ├── KcpCrypto.php           # AES-GCM / AES-CFB+CRC32 / SimpleXOR
│       ├── KcpFec.php              # GF(2^8) Reed-Solomon FEC + autoTune + OOB
│       ├── KcpScheduler.php        # Global min-heap deadline scheduler & idle reaper
│       ├── KcpSnmp.php             # Worker/client SNMP metrics & snapshot (aligned with kcp-go/snmp.go)
│       ├── KcpUdpSocket.php        # IPv4/IPv6, PKTINFO source preservation, SO_RCVBUF/SNDBUF/DSCP, batch recv
│       ├── KcpSession.php          # Session pipeline (stream buffer, framing, backpressure)
│       ├── KcpConnection.php       # Stable Workerman server connection
│       ├── KcpWorker.php           # Workerman UDP/KCP server worker
│       └── AsyncKcpConnection.php  # Workerman async KCP client connection
├── docker/
│   ├── Dockerfile                  # Linux PHP 8.3 (OPcache Tracing JIT) + ext-event + sockets/pcntl/posix
│   ├── docker-compose.yml          # One-command 4-worker ext-event KCP server
│   └── server.php                  # Env-configurable resident KCP server
├── tests/
│   ├── kcp_unit_test.php           # Golden vectors + ARQ + FEC + lifecycle unit tests
│   ├── kcp_interop_test.php        # 7 live bidirectional PHP <-> kcp-go interop tests
│   ├── kcp_bench.php               # Local throughput, RTT & idle-session memory benchmark
│   ├── fixtures/golden_vectors.json
│   └── interop/main.go             # Go golden-vector generator / interop / bench tool
└── ts-kcp-bench/                   # Zero-dep TypeScript concurrent load tester & Web UI
```

---

## Installation

```bash
composer require tojike/workerman-kcp
```

### Requirements

- **PHP** `>= 8.1` (PHP 8.3+ with OPcache Tracing JIT recommended)
- **Dependency**: `workerman/workerman` `^5.0` (installed automatically)
- **Required extensions**: `openssl`, `sockets`, `json`
- **Recommended for Linux production**: `ext-event` (`libevent`), `pcntl`, `posix`
  > Note: `event.so` must be loaded **after** `sockets.so` (e.g. via `conf.d/zz-event.ini`).

---

## Quick Start

### 1. KCP Server (Workerman + `ext-event` + 4 Workers)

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

// Force ext-event on Linux production
Worker::$eventLoopClass = Event::class;

// Dual-stack [::] accepts both IPv4 & IPv6 on Linux with full IPV6_PKTINFO source preservation
$worker = new KcpWorker('udp://[::]:9000');
$worker->count = 4;
$worker->reusePort = true;
$worker->eventLoop = Event::class;
$worker->protocol = Frame::class; // Set null for raw byte stream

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

// Export live per-worker SNMP counters (Prometheus / periodic logging):
// $snmp = $worker->getSnmpSnapshot(); // pkts / bytes / retransSegs / fecRecovered / inCsumErrors ...

$worker->onConnect = static function (KcpConnection $conn): void {
    echo "Connected: conv={$conn->getConv()} remote={$conn->getRemoteAddress()}\n";
};

$worker->onMessage = static function (KcpConnection $conn, string $data): void {
    $conn->send($data);
};

$worker->onOob = static function (KcpConnection $conn, string $payload): void {
    $conn->sendOob('oob-echo:' . $payload);
};

$worker->onClose = static function (KcpConnection $conn): void {
    echo "Closed: conv={$conn->getConv()}\n";
};

Worker::runAll();
```

### 2. Async PHP Client (`AsyncKcpConnection`)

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

### 3. Interop with `kcp-go`

```go
key := pbkdf2.Key([]byte("demo-pass"), []byte("demo-salt"), 1024, 32, sha1.New)
block, _ := kcp.NewAESGCMCrypt(key)

sess, err := kcp.DialWithOptions("127.0.0.1:9000", block, 4, 2)
sess.SetStreamMode(true)
sess.SetNoDelay(1, 20, 2, 1)
sess.SetWindowSize(256, 256)
// Prefix messages with 4-byte big-endian total length when PHP uses Frame::class,
// or write raw bytes directly when PHP sets $worker->protocol = null.
```

---

## Docker Deployment (Linux + `ext-event`)

Default stack: **`AES-256-GCM + FEC(4,2) + Frame + 4 Workers`** (`Workerman\Events\Event`, refuses to fall back to `Select`):

```bash
cd docker
docker compose up -d --build kcp-server
docker logs -f workerman-kcp-event
```

| Env Variable | Default | Description |
| --- | --- | --- |
| `LISTEN` | `udp://[::]:9000` | Listen address (`[::]` dual-stack enables `IPV6_PKTINFO` for both IPv4 & IPv6 on Linux) |
| `WORKERS` | `4` | Number of worker processes |
| `REUSE_PORT` | `1` | Enable `SO_REUSEPORT` kernel 5-tuple sharding |
| `CRYPTO` | `aes-gcm` | `none` / `aes-gcm` / `aes-cfb` / `xor` |
| `CRYPTO_PASS` / `CRYPTO_SALT` | `demo-pass` / `demo-salt` | PBKDF2-SHA1 key derivation inputs (`xor` uses `CRYPTO_PASS` directly) |
| `CRYPTO_KEY_LEN` | `32` | Key length in bytes (`16` / `24` / `32` for AES-128/192/256) |
| `FEC_DS` / `FEC_PS` | `4` / `2` | Reed-Solomon data / parity shards (`0` / `0` disables FEC) |
| `MTU` | `1400` | Outer UDP payload MTU (crypto + FEC headers subtracted automatically) |
| `NODELAY` / `INTERVAL` / `RESEND` / `NC` | `1` / `20` / `2` / `1` | KCP `NoDelay` parameters |
| `SND_WND` / `RCV_WND` | `256` / `256` | Send / receive window sizes (segments) |
| `IDLE_TIMEOUT` | `30` | Idle session timeout in seconds (`0` disables reaping) |
| `READ_BUF` / `WRITE_BUF` | `4194304` / `4194304` | UDP kernel `SO_RCVBUF`/`SO_SNDBUF` in bytes (Compose default 4MB; `0` keeps OS default) |
| `DSCP` | `0` | DiffServ QoS DSCP value (`0..63`, e.g. EF=`46`; `0` keeps default) |
| `FRAMED` | `1` | `1` = Workerman `Frame`, `0` = raw byte stream |
| `ECHO_MODE` | `pid-echo` | `echo` / `pid-echo` (stamps handling worker PID for sharding checks) / `sink` |

---

## Benchmarks

Environment: **Intel Core Ultra 5 245K** · Linux Docker internal bridge (zero NAT) · PHP 8.3.37 (**OPcache + Tracing JIT enabled**) + `ext-event` + `SO_REUSEPORT` + `IPV6_PKTINFO` + `SO_RCVBUF/SO_SNDBUF=4MB` · **`AES-256-GCM + FEC(4,2) + Frame`** · **`err = 0`** across all runs:

| Workload (Closed-loop `pingpong`) | Workerman PHP (4 Workers) | Workerman PHP (8 Workers) |
| --- | --- | --- |
| **256B QPS** | `105,149 QPS` (`51.34 MB/s` bi-dir) | **`171,314 QPS`** (`83.65 MB/s` bi-dir) |
| **256B RTT (P50 / P99)** | `0.67 / 1.90 ms` | `0.63 / 2.43 ms` |
| **2048B QPS / Bi-dir Throughput** | `43,505 QPS` / `169.94 MB/s` | **`78,181 QPS`** / **`305.40 MB/s`** |
| **2048B RTT (P50 / P99)** | `1.54 / 4.81 ms` | **`1.08 / 3.30 ms`** |
| **4096B QPS / Bi-dir Throughput** | `26,387 QPS` / `206.15 MB/s` | **`45,561 QPS`** / **`355.94 MB/s`** |
| **4096B RTT (P50 / P99)** | `2.87 / 6.01 ms` | **`1.92 / 5.34 ms`** |
| **Memory** | ~`4 MB / worker` (**`4.16 KB` / idle session**) | ~`4 MB / worker` (32 MB total) |

### Weak-Network Benchmarks (Symmetric Linux `tc netem`)

Fixed stack: **`AES-256-GCM + Frame + 4 Workers (ext-event) + 4MB UDP Buf + NoDelay(1,20,2,1) + ackNoDelay=1 + sndWnd/rcvWnd=256`**. Workload: `ts-kcp-bench` async continuous stream (`32 clients × 30 Hz`, 15s per run, ~14,185 messages), with Linux `tc qdisc netem` applied **symmetrically** on both client and server `eth0` interfaces (actual per-direction kernel drop rates audited via `tc -s qdisc` on every run). All 24 runs completed with **`err = 0`**, **`inCsumErrors = 0`**, and zero disconnects.

#### 1. 256B Small-Packet Matrix (Game Frame-Sync / State-Sync Workload)

| Network Profile (Bi-dir Equiv.) | FEC (`ds:ps`) | RTT P50 / P95 / P99 (ms) | P99 Delta | Bi-dir UDP Wire | Server `retrans` | Server `fecRec` |
| --- | --- | --- | --- | --- | --- | --- |
| **N0 LAN Baseline**<br>`~1ms / 0%` | `0:0` | `0.63 / 1.05 / 1.44` | baseline | `0.66 MB/s` | `0` | `0` |
| | `4:2` | `0.54 / 0.90 / 1.29` | `-10.4%` | `1.26 MB/s` | `0` | `0` |
| | `10:3` | `0.52 / 0.86 / 1.23` | `-14.6%` | `1.02 MB/s` | `0` | `0` |
| **N1 4G / Metro**<br>`~40ms / ~1%` | `0:0` | `40.55 / 53.74 / 93.77` | baseline | `0.66 MB/s` | `705` | `0` |
| | `4:2` | **`38.83 / 50.91 / 59.50`** | **`-36.5%`** | `1.32 MB/s` | `529` (`-25.0%`) | `5,654` |
| | `10:3` | `39.72 / 52.47 / 74.18` | `-20.9%` | `1.06 MB/s` | `680` (`-3.5%`) | `2,561` |
| **N2 Cross-Region / Jitter**<br>`~100ms / ~5%` | `0:0` | `104.76 / 221.17 / 266.48` | baseline | `0.69 MB/s` | `2,235` | `0` |
| | `4:2` | **`98.07 / 125.02 / 150.39`** | **`-43.6%`** | `1.33 MB/s` | `1,219` (`-45.5%`) | `6,433` |
| | `10:3` | `101.12 / 162.23 / 219.37` | `-17.7%` | `1.08 MB/s` | `1,596` (`-28.6%`) | `3,225` |
| **N3 Subway / Bursty Weak**<br>`~120ms / ~10%` | `0:0` | `141.04 / 307.12 / 424.14` | baseline | `0.73 MB/s` | `3,854` | `0` |
| | `4:2` | **`120.28 / 166.86 / 228.99`** | **`-46.0%`** | `1.35 MB/s` | `1,878` (`-51.3%`) | `7,371` |
| | `10:3` | `126.27 / 227.58 / 279.35` | `-34.1%` | `1.12 MB/s` | `2,475` (`-35.8%`) | `4,053` |
| **N4 Extreme + Reorder**<br>`~160ms / ~19% + reorder` | `0:0` | `309.18 / 597.67 / 757.08` | baseline | `0.79 MB/s` | `7,047` | `0` |
| | `4:2` | **`169.71 / 310.48 / 386.86`** | **`-48.9%`** | `1.37 MB/s` | `2,902` (`-58.8%`) | `8,371` |
| | `10:3` | `186.73 / 346.15 / 444.56` | `-41.3%` | `1.19 MB/s` | `4,235` (`-39.9%`) | `4,942` |

#### 2. 2048B Large-Packet Comparison (Multi-MTU Segmented Messages)

| Network Profile (Bi-dir Equiv.) | FEC (`ds:ps`) | RTT P50 / P95 / P99 (ms) | P99 Delta | Bi-dir UDP Wire | Server `retrans` | Server `fecRec` |
| --- | --- | --- | --- | --- | --- | --- |
| **N0 LAN Baseline**<br>`~1ms / 0%` | `0:0` | `0.65 / 1.02 / 1.43` | baseline | `4.08 MB/s` | `0` | `0` |
| | `4:2` | `0.81 / 1.27 / 1.73` | `+21.0%` | `9.18 MB/s` | `0` | `0` |
| | `10:3` | `0.84 / 1.32 / 1.96` | `+37.1%` | `7.16 MB/s` | `0` | `0` |
| **N2 Cross-Region / Jitter**<br>`~100ms / ~5%` | `0:0` | `118.84 / 233.93 / 283.99` | baseline | `4.82 MB/s` | `8,372` | `0` |
| | `4:2` | **`106.58 / 127.43 / 142.05`** | **`-50.0%`** | `9.93 MB/s` | `4,791` (`-42.8%`) | `17,066` |
| | `10:3` | `110.58 / 145.74 / 176.08` | `-38.0%` | `8.11 MB/s` | `5,697` (`-32.0%`) | `8,707` |
| **N3 Subway / Bursty Weak**<br>`~120ms / ~10%` | `0:0` | `179.78 / 353.07 / 454.47` | baseline | `5.26 MB/s` | `12,767` | `0` |
| | `4:2` | `131.89 / 178.57 / 266.14` | `-41.4%` | `10.08 MB/s` | `6,627` (`-48.1%`) | `19,386` |
| | `10:3` | **`139.08 / 198.68 / 258.83`** | **`-43.0%`** | **`8.41 MB/s`** | `7,835` (`-38.6%`) | `10,868` |

<details>
<summary>Reproducible <code>tc netem</code> commands (applied symmetrically on both client &amp; server via <code>del + add</code>; bursty loss uses Gilbert-Elliott <code>gemodel</code>)</summary>

```bash
# N1 (~40ms RTT / ~1% bi-dir loss; kernel-verified 0.46%–0.57% per dir)
tc qdisc add dev eth0 root netem limit 10000 delay 20ms 5ms distribution normal loss 0.5%

# N2 (~100ms RTT / ~5% bi-dir loss; kernel-verified 2.23%–2.60% per dir)
tc qdisc add dev eth0 root netem limit 10000 delay 50ms 10ms distribution normal loss 2.5%

# N3 (~120ms RTT / ~10% bi-dir bursty loss, 25% burst correlation; kernel-verified 4.82%–5.16% per dir)
tc qdisc add dev eth0 root netem limit 10000 delay 60ms 15ms distribution normal loss gemodel 3.95% 75%

# N4 (~160ms RTT / ~19% bi-dir bursty loss + reorder; kernel-verified 9.88%–10.27% per dir)
tc qdisc add dev eth0 root netem limit 10000 delay 80ms 20ms distribution normal loss gemodel 8.33% 75% reorder 5% 50%
```

</details>

> **Key Takeaways**:
> 1. **Eliminating HoL Stalls Under Extreme Loss**: Under `N4` (~19% bi-dir bursty loss + reorder), `FEC(0,0)` stalls to `309.18 ms` P50 (~2× physical RTT) and `757.08 ms` P99. `FEC(4,2)` restores P50 to **`169.71 ms`** (near the 160ms physical floor), cuts P99 by **48.9%** (`386.86 ms`), and reduces server ARQ retransmissions by **58.8%**.
> 2. **Hedged Jitter-Shaving**: Even at ~1% loss (`N1`), `fecRec` reaches `5,654` — whenever a parity shard beats a jitter-delayed data shard, Reed-Solomon reconstructs it immediately, cutting P99 by **36.5%** and pushing P50 slightly below raw network median (`38.83 ms` vs `40.55 ms`).
> 3. **Real Wire Overhead & Large-Packet Sweet Spot**: Because short `ackNoDelay` ACKs (and 2048B MTU + tail segments) share FEC stripes and parity shards pad to the stripe's max packet length, actual UDP wire amplification is ~**`1.9×–2.2×` (`4:2`)** and ~**`1.5×–1.8×` (`10:3`)**. On `2048B` under bursty `N3` loss, `FEC(10,3)` spreads bursts across a wider 10-shard window, matching `FEC(4,2)` on P99 (`258.83 ms` vs `266.14 ms`) while saving **~17%** UDP bandwidth.
> 4. **Recommended Defaults**: Use `FEC(0,0)` on LAN/private links, **`FEC(4,2)`** for public real-time/frame-sync traffic, and **`FEC(10,3)`** for bandwidth-sensitive or 2KB+ payload workloads.

---

## Testing & Load Generation

```bash
# 0. Install dependencies (after cloning the repository)
composer install

# 1. Unit tests & kcp-go golden vectors (160 assertions)
composer test

# 2. Live bidirectional PHP <-> kcp-go interop tests (7 scenarios)
cd tests/interop && go build -o interop . && cd ../..
composer test:interop

# 3. Local throughput & idle-session memory benchmark
composer bench

# 4. TypeScript concurrent load tester & real-time Web UI (http://127.0.0.1:3000)
cd ts-kcp-bench && npm install && npm run ui
```

See [ts-kcp-bench/README_EN.md](ts-kcp-bench/README_EN.md) for live concurrency sliders, stepped load tests, and Markdown/HTML/JSON report export.

---

## Production & Distributed Deployment Notes

1. **Keep `onMessage` non-blocking**: Under `ext-event`, synchronous DB/HTTP calls stall KCP ACKs and retransmits for all sessions on that worker. Offload writes to async queues/Task workers or switch to the `Swow` event loop when blocking I/O is unavoidable.
2. **Horizontal Scaling**: Because KCP is stateful at the transport layer, pin each session to one node/worker:
   - **Dispatch-then-direct (recommended)**: Auth/matchmaking over HTTPS returns a specific KCP node `IP:Port + Token`; clients connect directly over UDP with zero L4 proxy overhead.
   - **L4 UDP Load Balancer**: Use LVS or cloud NLB with UDP 5-tuple consistent hashing.
   - **Gateway/Logic Split**: Run stateless business logic behind KCP gateway nodes with a Redis `uid -> {node, worker, conn_id}` routing table and Redis Pub/Sub or NATS.
3. **Never replicate KCP state across nodes**: Treat node restart or mobile NAT rebind as a disconnect; rely on app-level heartbeats + client reconnect + token-based business session recovery.
4. **Hardening**: Use `AES-256-GCM` on public networks, configure `setMaxSessions()`, and tune Linux UDP buffers (`net.core.rmem_max=26214400`, `net.core.wmem_max=26214400`).

---

## License

MIT License — see [MIT-LICENSE.txt](MIT-LICENSE.txt). Built on [Workerman](https://github.com/walkor/workerman) and wire-aligned with [kcp-go](https://github.com/xtaci/kcp-go).
