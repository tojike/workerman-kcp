# ts-kcp-bench

[中文](README.md) | **English**

Zero-runtime-dependency **TypeScript KCP concurrent load generator & real-time local Web console**, wire-compatible with [`workerman-kcp`](../README_EN.md) and [`kcp-go`](https://github.com/xtaci/kcp-go) v5.

## Features

- **Pure TypeScript, zero runtime dependencies**: Built directly on Node.js `node:dgram`, `node:crypto`, and `node:http` — no `node-gyp` native builds.
- **Full wire protocol support**: KCP stream ARQ, `AES-128/192/256-GCM`, `AES-128/192/256-CFB + CRC32`, `SimpleXOR`, `GF(2^8)` Reed-Solomon FEC, OOB (`0xf3`), and Workerman `Frame`.
- **Multiple load patterns**:
  - `rate`: Fixed per-client packet rate (Hz, e.g. 30Hz/60Hz frame sync)
  - `pingpong`: Closed-loop echo for accurate RTT measurement
  - `burst`: Periodic burst traffic
  - `idle`: High connection count with periodic application heartbeats
- **Local Web Telemetry Console**:
  - Live sliders for **concurrency, rate, payload size, OOB ratio, and mode** without restarting.
  - Real-time HTML5 Canvas charts for **QPS & throughput**, **RTT P50/P95/P99**, and **Linux `SO_REUSEPORT` Worker PID sharding**.
  - **One-click stepped load test** (`20 → 50 → 100 → 150` clients) with multi-run comparison table and **Markdown / standalone HTML (with chart snapshots & RTT histograms) / JSON** report export.

## Requirements

- **Node.js `>= 22.6`** (Node 24+ recommended for native `.ts` execution)

## Usage

```bash
npm install
npm run typecheck

# Start real-time Web UI (http://127.0.0.1:3000)
npm run ui

# Or run CLI load test directly
npm run bench -- \
  --target 127.0.0.1:9000 \
  --clients 30 \
  --mode rate \
  --rate 30 \
  --size 256 \
  --duration 10 \
  --crypto aes-gcm \
  --fec 4:2 \
  --oob-ratio 0.1
```

### Zero-NAT Docker Network Bench

```bash
cd ../docker
docker compose --profile bench run --rm ts-bench
```
