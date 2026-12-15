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
├── docs/
│   ├── WEAK_NETWORK.md             # Full weak-network & congestion benchmark report (Chinese)
│   ├── WEAK_NETWORK_EN.md          # Full weak-network & congestion benchmark report (English)
│   └── weaknet/                    # Reproducible netem/tbf scripts & 136-run raw JSON results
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

### Weak-Network Summary (Symmetric Linux `tc netem`, 3× Median)

Fixed stack: **`AES-256-GCM + Frame + 4 Workers (ext-event) + 4MB UDP Buf`** (`ts-kcp-bench` async stream, `32 clients × 30 Hz`, 256B), benchmarked against a same-container **plaintext Workerman `TCP_NODELAY + Frame`** baseline. See the full 136-run report — including 2048B large packets, 4-packet burst loss (`gemodel r=25%`), link blackout recovery, `NC=0` Reno under a 4 Mbps `tbf` bottleneck, CPU profiling, counter reconciliation, and real **`kcp-go` v5 ↔ PHP weak-network interop** — in **[docs/WEAK_NETWORK_EN.md](docs/WEAK_NETWORK_EN.md)** (raw JSON: [docs/weaknet/results.json](docs/weaknet/results.json), script: [docs/weaknet/run_weaknet.ps1](docs/weaknet/run_weaknet.ps1)).

| Network Profile (Symmetric `tc netem`, Bi-dir) | Plaintext TCP P50 / P99 | KCP `FEC(0:0)` P50 / P99 | KCP `FEC(4:2)` P50 / P99 | KCP `FEC(10:3)` P50 / P99 | KCP `4:2` vs TCP (P99) |
| --- | --- | --- | --- | --- | --- |
| **N0 LAN Baseline** (`~1ms / 0%`) | **`0.12 / 0.32 ms`** | `0.59 / 1.19 ms` | `0.60 / 1.38 ms` | `0.63 / 1.31 ms` | TCP wins on lossless LAN |
| **N1 4G / Metro** (`~40ms / ~1%`) | `40.56 / 105.80 ms` | `40.50 / 84.52 ms` | **`38.66 / 58.72 ms`** | `39.79 / 76.82 ms` | **`-44.5%`** (1.8×) |
| **N2 Cross-Region** (`~100ms / ~5%`) | `109.60 / 332.53 ms` | `105.44 / 264.80 ms` | **`97.96 / 153.15 ms`** | `101.46 / 226.96 ms` | **`-53.9%`** (2.2×) |
| **N3 High Loss / Short Burst** (`~120ms / ~10%`) | `175.33 / 545.21 ms` | `140.84 / 411.43 ms` | **`120.50 / 240.40 ms`** | `126.75 / 279.17 ms` | **`-55.9%`** (2.3×) |
| **B1 True 4-Pkt Burst** (`~120ms / ~10%, r=25%`) | `172.50 / 606.80 ms` | `141.71 / 406.33 ms` | **`122.02 / 287.12 ms`** | `128.40 / 301.42 ms` | **`-52.7%`** (2.1×) |
| **N4 Extreme + Reorder** (`~160ms / ~19% + reorder`) | `388.98 / 1,461.18 ms` | `302.23 / 770.98 ms` | **`169.99 / 386.90 ms`** | `185.58 / 436.13 ms` | **`-73.5%`** (**3.8×**) |

> **Key Takeaways** (full ranges, `fecLoss/fecLate` reconciliation, 2048B/CPU/blackout/congestion data in [docs/WEAK_NETWORK_EN.md](docs/WEAK_NETWORK_EN.md)):
> - **Verified Integrity & Live `kcp-go` v5 Interop**: All non-blackout runs — including 7 live `kcp-go` v5 ↔ PHP runs across `N3 / B1 / N4` (256B & 2048B) — finished with **`errors = seqErr = payloadErr = inCsumErrors = 0`**. Pure PHP 4-worker CPU stays at **`16.7%` total** (`4.2%/worker`) on `N4` 256B and **`32.3%` total** (`8.1%/worker`) on `B1` 2048B.
> - **Wire Overhead & Tuning**: Measured UDP wire amplification is **`1.7×–2.3×` (`4:2`)** and **`1.5×–1.8×` (`10:3`)**. Use `FEC(4:2)` for low-latency small packets; `FEC(10:3)` matches/beats `4:2` on 2KB+ and 4-packet burst loss while saving ~17% bandwidth. On a **4 Mbps bottleneck**, enabling Reno (`NC=0`) without FEC yields **4.2× higher throughput** and **3.6× lower P99** than `NC=1 + FEC(4:2)`.
> - **Blackout Threshold**: Under `NoDelay(1,20,2,1)` and default `deadLink=20`, `200ms / 1s` 100% blackouts resume **100% losslessly**, while `5s+` outages hit `deadLink` as designed (raise `setDeadLink()` if longer uninterrupted survival is required).

---

## Testing & Load Generation

This revision shares stateless clocks and batches stream segmentation. The table above retains historical results. In a local Windows PHP 8.3.37 run of `composer bench`, the incremental PHP heap for 1,000 idle AES-GCM + FEC(4,2) sessions fell from 4.06 MiB to 2.90 MiB. This excludes kernel socket buffers and in-flight data.

Trailing ACKs and standalone window controls no longer open sessions. Replacing an existing conversation requires a complete initial PUSH segment with sequence number zero. Reordered data, combined ACK and data packets, and OOB can still initiate new sessions.

```bash
# 0. Install dependencies (after cloning the repository)
composer install

# 1. Unit tests & kcp-go golden vectors (175 assertions)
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

## Development Best Practices

Under `ext-event`, every KCP session on a worker shares one event loop. **Never run synchronous blocking I/O** (blocking PDO, `curl`, `phpredis`) inside `onMessage`, or KCP ACKs and retransmit timers for all sessions on that worker will stall.

Just like native Workerman, `KcpWorker` registers each persistent `KcpConnection` in `$worker->connections[$conn->id]`. Because **`$conn->id` auto-increments per worker process**, multi-worker deployments (`count > 1` + `reusePort = true`) should encode a globally routable `client_id` — e.g. `"{$nodeId}:{$worker->id}:{$pid}:{$conn->id}"` (including `$pid` prevents stale replies from hitting a new connection if a worker restarts and resets `$id`).

### 1. Cross-Process Async Dispatch & `client_id` Push-Back (GatewayWorker Pattern, Recommended)

Ideal for database writes, third-party HTTP calls, heavy CPU work, or cross-node fanout: `onMessage` only enqueues work non-blockingly, while separate business workers execute slow I/O and publish replies back to the owning `KcpWorker`.

```php
<?php

use Workerman\Kcp\KcpConnection;
use Workerman\Kcp\KcpWorker;
use Workerman\Redis\Client as AsyncRedis;

$nodeId = 'kcp-1';

$worker->onWorkerStart = static function (KcpWorker $w) use ($nodeId): void {
    $pid = getmypid();
    $channel = "kcp:push:{$nodeId}:{$w->id}";

    // 1. Subscribe to this worker's dedicated push channel using a non-blocking client
    //    (workerman/redis, workerman/channel, or internal AsyncTcpConnection)
    $sub = new AsyncRedis('redis://127.0.0.1:6379');
    $sub->subscribe([$channel], static function (string $ch, string $raw) use ($w, $pid): void {
        [$targetPid, $connId, $payload] = json_decode($raw, true);
        if ((int)$targetPid !== $pid) {
            return; // Drop stale reply from before a worker restart
        }
        $conn = $w->connections[(int)$connId] ?? null;
        if ($conn instanceof KcpConnection && !$conn->isClosed()) {
            $conn->send($payload); // Or $conn->sendOob($payload) for unreliable fast path
        }
    });

    // 2. Reusable async client for non-blocking enqueueing
    $w->asyncPub = new AsyncRedis('redis://127.0.0.1:6379');
};

$worker->onMessage = static function (KcpConnection $conn, string $data) use ($nodeId): void {
    /** @var KcpWorker $w */
    $w = $conn->worker;
    $clientId = "{$nodeId}:{$w->id}:" . getmypid() . ":{$conn->id}";

    // Non-blocking enqueue to business workers; return immediately
    $w->asyncPub->lPush('biz:tasks', json_encode([
        'client_id' => $clientId,
        'payload'   => $data,
    ], JSON_UNESCAPED_UNICODE));
};
```

> Business workers consume `biz:tasks`, perform any blocking DB/HTTP logic, parse `[$nodeId, $workerId, $pid, $connId]` from `client_id`, and `PUBLISH` `[pid, connId, payload]` to `kcp:push:{$nodeId}:{$workerId}`.

### 2. In-Process Async Workerman Clients (Lightweight)

For fast Redis lookups, token checks, or internal async HTTP requests, call `workerman/redis`, `workerman/http-client`, or `AsyncTcpConnection` directly inside `onMessage` and check `!$conn->isClosed()` in the callback:

```php
$worker->onMessage = static function (KcpConnection $conn, string $data) use ($asyncRedis): void {
    $asyncRedis->get("token:{$data}", static function (?string $uid) use ($conn): void {
        if (!$conn->isClosed()) {
            $conn->send($uid !== null ? "ok:{$uid}" : 'unauthorized');
        }
    });
};
```

### 3. Frame-Sync / Room Servers: In-Memory Hot Path + Async Persistence

- **Keep auth/matchmaking over HTTP**: Validate tokens, query DBs, and assign the target KCP node before the UDP session begins.
- **Broadcast in memory**: Maintain `$rooms[$roomId][$conn->id] = $conn` inside `KcpWorker` (cleaning up in `onClose`), collect inputs in `onMessage`, and broadcast ticks via `Timer::repeat` using `$c->send()` / `$c->sendOob()`.
- **Persist asynchronously**: Push match results/audit logs via Pattern 1 at round end.
- **Legacy sync code**: If synchronous PDO/ORM is unavoidable, switch `Worker::$eventLoopClass` to `Workerman\Events\Swow` so blocking I/O yields per coroutine without stalling KCP timers; for ultra-low-latency high-tick workloads, **`ext-event` + async decoupling** remains recommended.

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

MIT License — see [MIT-LICENSE.txt](MIT-LICENSE.txt). Built on [Workerman](https://github.com/walkor/workerman) and wire-aligned with [kcp-go](https://github.com/xtaci/kcp-go). [🌙](https://github.com/tojike/workerman-kcp/tree/main/tests/compare/54279050 "I saved one last frame for you")
