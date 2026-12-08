# ts-kcp-bench

**中文** | [English](README_EN.md)

零运行时外部依赖的 **TypeScript KCP 并发压测客户端与本地实时可视化控制台**，逐包兼容 [`workerman-kcp`](../README.md) 与 [`kcp-go`](https://github.com/xtaci/kcp-go) v5。

## 特性

- **纯 TypeScript 实现，零运行时依赖**：仅使用 Node.js 内置 `node:dgram`、`node:crypto`、`node:http`，无需 `node-gyp` 编译。
- **完整协议支持**：KCP 字节流 ARQ、`AES-128/192/256-GCM`、`AES-128/192/256-CFB + CRC32`、`SimpleXOR`、`GF(2^8)` Reed-Solomon FEC、OOB (`0xf3`) 与 Workerman `Frame` 封装。
- **多模式并发压测**：
  - `rate`：定频帧同步打流（每连接 Hz 速率）
  - `pingpong`：闭环收发测端到端 RTT
  - `burst`：脉冲突发压测
  - `idle`：大量长连接应用级心跳保活
- **本地实时网页控制台**：
  - 运行中实时拖动滑块调整 **并发连接数 / 发包频率 / 包长 / OOB 比例 / 模式**。
  - Canvas 实时绘制 **QPS & 吞吐曲线**、**RTT P50/P95/P99 曲线** 与 **Linux `SO_REUSEPORT` 多 Worker PID 命中分布**。
  - 支持 **一键阶梯压测**（`20 → 50 → 100 → 150` 并发）并自动生成多轮对比表。
  - 一键导出 **Markdown (`.md`)**、**带曲线截图的独立离线 HTML 报告 (`.html`)**、**JSON (`.json`)**，或直接落盘到 `reports/`。

## 要求

- **Node.js `>= 22.6`**（推荐 **Node 24+**，原生运行 `.ts` 无需构建步骤）

## 快速开始

```bash
npm install
npm run typecheck
```

### 1. 启动本地网页控制台（推荐）

```bash
npm run ui
# 浏览器打开 http://127.0.0.1:3000
```

默认预设：`127.0.0.1:9000`、`AES-256-GCM`、`FEC 4:2`、`Frame`、`30 Hz`（与 `workerman-kcp/docker/docker-compose.yml` 开箱匹配）。可通过环境变量 `UI_HOST`、`UI_PORT` 修改监听地址。

### 2. 命令行压测（CLI）

```bash
# 30 并发 × 30Hz × 256B，AES-256-GCM + FEC(4,2) + 10% OOB，持续 10 秒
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

#### CLI 参数一览

| 参数 | 默认值 | 说明 |
| --- | --- | --- |
| `--target` | `127.0.0.1:9000` | 目标 UDP 地址（支持 IPv6 如 `[::1]:9000`） |
| `--clients` | `20` | 并发虚拟用户数（每用户独立 UDP Socket 与 `conv`） |
| `--mode` | `rate` | `rate` / `pingpong` / `burst` / `idle` |
| `--rate` | `30` | `rate` 模式下每连接每秒发包数（Hz） |
| `--size` | `256` | 单条业务负载字节数（最小 20B） |
| `--duration` | `10` | 压测时长（秒，`0` 为手动 `Ctrl+C` 停止） |
| `--crypto` | `aes-gcm` | `none` / `aes-gcm` / `aes-cfb` / `xor` |
| `--pass` / `--salt` / `--key-len` | `demo-pass` / `demo-salt` / `32` | 密钥派生参数 |
| `--fec` | `4:2` | FEC `数据分片:校验分片`（`0:0` 关闭） |
| `--oob-ratio` | `0.1` | 混发 OOB 比例（`0` ~ `1`，需开启 FEC） |
| `--framed` | `true` | `true` 使用 4B 大端 `Frame`，`false` 为裸字节流 |

### 3. 容器内零 NAT 直连压测

在 Windows / macOS 上使用 Docker Desktop 时，端口映射经过 userland UDP NAT；若要测 Linux 内核真实吞吐，可直接通过 `workerman-kcp/docker/docker-compose.yml` 的 `bench` profile 在同网络内运行：

```bash
cd ../docker
docker compose --profile bench run --rm ts-bench
```

## 目录结构

```text
ts-kcp-bench/
├── public/index.html   # 单文件实时可视化压测控制台与 HTML 报告生成器
├── src/
│   ├── crypto.ts       # AES-GCM / AES-CFB+CRC32 / SimpleXOR
│   ├── fec.ts          # GF(2^8) Reed-Solomon FEC + OOB
│   ├── kcp.ts          # KCP ARQ 字节流状态机
│   ├── client.ts       # 单虚拟用户 UDP/KCP 客户端
│   ├── runner.ts       # 并发调度引擎、RTT 直方图与报告采集
│   ├── cli.ts          # CLI 入口
│   └── web.ts          # HTTP + SSE 控制台与报告导出服务端
├── package.json
└── tsconfig.json
```
