# Workerman-KCP Weak-Network & Congestion Benchmark Report

[中文](WEAK_NETWORK.md) | **English**

This report evaluates Workerman-KCP (pure PHP 8.3 Tracing JIT + `ext-event`) under symmetric Linux kernel `tc qdisc netem` / `tbf` impairments — covering random loss, true multi-packet bursty loss, reordering, complete network blackouts, bandwidth-bottlenecked congestion (`NC=0` Reno vs `NC=1`), real `kcp-go` v5 cross-implementation interop, and a same-condition Workerman `TCP_NODELAY + Frame` baseline.

- Raw dataset (136 runs): [weaknet/results.json](weaknet/results.json)
- Reproducible test harness: [weaknet/run_weaknet.ps1](weaknet/run_weaknet.ps1) (with [tcp_echo_server.php](weaknet/tcp_echo_server.php), [tcp_bench_client.mjs](weaknet/tcp_bench_client.mjs), [blackout_client.ts](weaknet/blackout_client.ts))

---

## 1. Environment & Methodology

### 1.1 Fixed Stack & Test Harness
- **Server**: Linux Docker (`docker-kcp-server:latest`, PHP 8.3.37 OPcache Tracing JIT + `ext-event` + `4 Workers` + `SO_REUSEPORT` + `IPV6_PKTINFO` + `SO_RCVBUF/SO_SNDBUF=4MB`)
- **Fixed Wire Stack**: **`AES-256-GCM + Frame + MTU=1400 + ackNoDelay=1 + sndWnd/rcvWnd=256`**; `NoDelay(1, 20, 2, 1)` unless noted in Section 6.2
- **Clients**:
  - Core, burst, large-packet, blackout, and congestion matrices use the in-repo TypeScript async load generator [`ts-kcp-bench`](../ts-kcp-bench/src/runner.ts) (**PHP server ↔ in-repo TS client**, `32 clients × 30 Hz ≈ 960 msg/s`);
  - Section 7 verifies **real `xtaci/kcp-go` v5 client ↔ PHP server** ([`tests/interop/main.go`](../tests/interop/main.go) `async-rate` mode) under severe loss, burst, and reordering;
  - Section 8 measures an external **Workerman TCP (`TCP_NODELAY + Frame`, plaintext, 4 Workers)** baseline inside the exact same containers and `tc netem` rules.
- **Repetitions**: Matrix cells are repeated **3× independently** (fresh PHP server restart + `tc qdisc del && add` per run, zero counter carryover). Tables report **median (min–max)**; `N0` runs 5s/rep, weak-network profiles run 10s/rep (~28,000 RTT samples per cell across 3 reps).

### 1.2 Counter & Integrity Definitions
- **End-to-end Application Integrity (`errors / seqErr / payloadErr / csumErr`)**:
  - `errors`: client transport/framing errors;
  - `seqErr`: strict per-stream monotonic sequence check (`seq === expectedSeq`) detecting any gap, duplicate, or out-of-order delivery;
  - `payloadErr`: validates `KCPB` magic, exact message length, and seq-derived head/tail check bytes;
  - `inCsumErrors`: server AES-256-GCM authentication failures.
  - **All 132 non-blackout runs completed with `errors = seqErr = payloadErr = inCsumErrors = 0`**.
- **FEC Recovery Split (`fecRec = fecLoss + fecLate`)**:
  - `fecRec` (`KcpSnmp::$fecRecovered`, aligned with `kcp-go`): total data shards reconstructed by Reed-Solomon;
  - `fecLate` (`KcpSnmp::$fecRecoveredLate`): subset where the original data shard arrived late within `MAX_SHARD_SETS` after FEC already reconstructed it (**jitter/reorder hedged recovery**, not packet loss);
  - `fecLoss` (`fecRec - fecLate`): **true packet-loss recoveries** where the original never arrived — cross-checked directly against Linux kernel `tc -s qdisc` drop counts (e.g., `N2 FEC 4:2` kernel dropped `755` client packets → expected dropped data shards `755 × 4/6 ≈ 503`, measured `fecLoss = 514`, ~98% match).
- **ARQ Retransmission Split (`retrans = L + F + E`)**:
  - `L` (`lostSegs`): RTO timeouts; `F` (`fastRetransSegs`): fast retransmits (`fastack >= 2`); `E` (`earlyRetransSegs`): early retransmits (`fastack > 0 && newSegs == 0`). Under normal jitter, out-of-order ACKs trigger spurious `E/F` retransmits alongside aggressive `minRto=30ms` timeouts.
- **Server CPU**: Measured via PHP `getrusage()` (user + sys CPU time across all 4 workers), reported as **4-worker total %** (and per-worker average %).

---

## 2. Network Profiles (Symmetric `tc qdisc netem`)

| ID | Scenario | Per-Direction `tc netem` Rule (applied on both client & server `eth0`) | Bi-dir Equivalent |
| --- | --- | --- | --- |
| **N0** | LAN Baseline | none | ~1 ms / 0% |
| **N1** | 4G / Metro | `delay 20ms 5ms distribution normal loss 0.5%` | ~40 ms / ~1% random |
| **N2** | Cross-Region / Jitter | `delay 50ms 10ms distribution normal loss 2.5%` | ~100 ms / ~5% random |
| **N3** | High Loss / Short Burst | `delay 60ms 15ms distribution normal loss gemodel 3.95% 75%` | ~120 ms / ~10% (mean burst 1.33 pkts) |
| **N4** | Extreme + Reorder | `delay 80ms 20ms distribution normal loss gemodel 8.33% 75% reorder 5% 50%` | ~160 ms / ~19% + 5% reorder |
| **B1** | True Burst 10% | `delay 60ms 15ms distribution normal loss gemodel 1.32% 25%` | ~120 ms / ~10% (**mean burst 4.0 pkts**) |
| **B2** | True Burst 19% | `delay 80ms 20ms distribution normal loss gemodel 2.78% 25%` | ~160 ms / ~19% (**mean burst 4.0 pkts**) |

> Note: Linux `sch_netem`'s legacy `loss X% Y%` correlation is biased; all burst profiles therefore use the standard two-state Gilbert-Elliott model `loss gemodel p r` (steady-state loss $p/(p+r)$, mean burst length $1/r$), with every run audited via `tc -s qdisc`.

---

## 3. Core Matrix: 256B Small Packets (`N0–N4`, 3× Median & Range)

Workload: `ts-kcp-bench` `32 clients × 30 Hz`; all 45 runs achieved `errors = seqErr = payloadErr = csumErr = 0`.

| Profile | FEC | RTT P50 (ms) | RTT P99 (ms) | P99 Delta | Bi-dir UDP | Kernel Drops (Cli/Srv) | Server `retrans` (`L/F/E`) | FEC Rec (`loss / late`) | Server CPU (4W / per-W) |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| **N0** | `0:0` | `0.59` (`0.56–0.60`) | `1.19` (`1.10–1.37`) | baseline | `0.64 MB/s` | `0 / 0` | `0` | `0` | `10.4%` (`2.6%`) |
| | `4:2` | `0.60` (`0.56–0.63`) | `1.38` (`1.24–1.41`) | `+16%` *(noise/FEC enc)* | `1.22 MB/s` | `0 / 0` | `0` | `0` | `11.1%` (`2.8%`) |
| | `10:3` | `0.63` (`0.59–0.64`) | `1.31` (`1.29–1.41`) | `+10%` *(noise/FEC enc)* | `1.00 MB/s` | `0 / 0` | `0` | `0` | `11.2%` (`2.8%`) |
| **N1** | `0:0` | `40.50` (`40.41–40.55`) | `84.52` (`83.55–92.47`) | baseline | `0.66 MB/s` | `97 / 90` (`0.5%`) | `478` (`456/4/29`) | `0` | `11.5%` (`2.9%`) |
| | `4:2` | **`38.66`** (`38.64–38.76`) | **`58.72`** (`57.70–61.51`) | **`-30.5%`** | `1.31 MB/s` | `148 / 181` (`0.5%`) | `386` (`380/2/7`) | `3,756` (**`104`** / `3,646`) | `16.7%` (`4.2%`) |
| | `10:3` | `39.79` (`39.53–39.84`) | `76.82` (`73.27–81.18`) | `-9.1%` | `1.04 MB/s` | `121 / 126` (`0.5%`) | `424` (`400/10/13`) | `1,668` (**`95`** / `1,580`) | `15.4%` (`3.8%`) |
| **N2** | `0:0` | `105.44` (`105.14–105.54`) | `264.80` (`261.37–273.90`) | baseline | `0.68 MB/s` | `491 / 537` (`2.5%`) | `1,501` (`819/106/585`) | `0` | `11.5%` (`2.9%`) |
| | `4:2` | **`97.96`** (`97.93–98.41`) | **`153.15`** (`147.63–156.13`) | **`-42.2%`** | `1.32 MB/s` | `755 / 827` (`2.5%`) | `879` (`650/27/186`) | `4,303` (**`514`** / `3,795`) | `16.3%` (`4.1%`) |
| | `10:3` | `101.46` (`101.04–101.50`) | `226.96` (`221.27–227.09`) | `-14.3%` | `1.08 MB/s` | `675 / 706` (`2.6%`) | `1,126` (`658/45/417`) | `2,146` (**`511`** / `1,643`) | `15.7%` (`3.9%`) |
| **N3** | `0:0` | `140.84` (`139.28–142.83`) | `411.43` (`397.82–424.20`) | baseline | `0.71 MB/s` | `955 / 1,031` (`4.8%`) | `2,592` (`772/243/1585`) | `0` | `11.9%` (`3.0%`) |
| | `4:2` | **`120.50`** (`119.98–120.51`) | **`240.40`** (`232.15–246.65`) | **`-41.6%`** | `1.33 MB/s` | `1,584 / 1,672` (`5.0%`) | `1,271` (`599/81/586`) | `4,912` (**`974`** / `3,944`) | `16.9%` (`4.2%`) |
| | `10:3` | `126.75` (`126.69–127.35`) | `279.17` (`277.87–280.78`) | `-32.1%` | `1.10 MB/s` | `1,302 / 1,424` (`5.0%`) | `1,719` (`641/135/958`) | `2,667` (**`953`** / `1,719`) | `16.0%` (`4.0%`) |
| **N4** | `0:0` | `302.23` (`301.71–308.16`) | `770.98` (`731.95–785.40`) | baseline | `0.78 MB/s` | `2,187 / 2,204` (`10.3%`) | `4,597` (`887/499/3188`) | `0` | `12.1%` (`3.0%`) |
| | `4:2` | **`169.99`** (`169.23–170.41`) | **`386.90`** (`383.35–398.96`) | **`-49.8%`** | `1.35 MB/s` | `3,234 / 3,287` (`9.9%`) | `2,094` (`656/177/1237`) | `5,484` (**`1,881`** / `3,574`) | `16.7%` (`4.2%`) |
| | `10:3` | `185.58` (`185.24–186.74`) | `436.13` (`407.16–442.15`) | `-43.4%` | `1.18 MB/s` | `2,789 / 2,890` (`10.1%`) | `2,787` (`712/262/1805`) | `3,296` (**`1,903`** / `1,383`) | `15.8%` (`4.0%`) |

**Key Observations**:
1. **Repeats separate signal from noise**: On `N0` LAN, FEC adds an expected ~`0.1–0.2 ms` encoding overhead. On `N1`, `FEC(4:2)` P50 (`38.64–38.76 ms`) and `0:0` (`40.41–40.55 ms`) have zero overlap across all 3 runs, confirming hedged jitter-shaving alongside `-30.5%` P99 reduction.
2. **Reconciled FEC counters**: True loss recoveries (`fecLoss`: `104 / 514 / 974 / 1,881`) closely match theoretical dropped data shards (`tcCliDropped × ds/(ds+ps)`: `99 / 503 / 1,056 / 2,156`), while `fecLate` (`3,500–3,900`) accounts cleanly for jitter-delayed originals arriving after parity.
3. **Low PHP CPU footprint**: Under `N4` (960 msg/s + active RS-FEC recovery + AES-256-GCM), total 4-worker CPU is only **`16.7%`** (`4.2% / worker`, ~`+1.2% / worker` over `FEC 0:0`).

---

## 4. True Multi-Packet Burst Loss (`B1 / B2`, `r = 25%`, Mean Burst 4.0 Pkts, 3× Median)

| Profile | FEC | RTT P50 (ms) | RTT P99 (ms) | P99 Delta | Bi-dir UDP | Kernel Drops (Cli/Srv) | Server `retrans` (`L/F/E`) | FEC True-Loss Recovery | Server CPU |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| **B1**<br>10% 4-pkt burst | `0:0` | `141.71` (`139.49–141.95`) | `406.33` (`405.67–414.46`) | baseline | `0.71 MB/s` | `1,109 / 1,064` | `2,717` (`838/254/1640`) | — | `11.7%` |
| | `4:2` | **`122.02`** (`121.57–122.05`) | **`287.12`** (`285.72–291.44`) | **`-29.3%`** | `1.35 MB/s` | `1,589 / 1,641` | `1,477` (`613/114/745`) | `820 / ~1,059` (**`77.4%`**) | `16.9%` |
| | `10:3` | `128.40` (`127.84–128.93`) | `301.42` (`295.89–313.16`) | `-25.8%` | `1.13 MB/s` | `1,361 / 1,405` | `1,815` (`653/135/1055`) | `981 / ~1,047` (**`93.7%`**) | `16.5%` |
| **B2**<br>19% 4-pkt burst | `0:0` | `281.93` (`278.05–301.69`) | `758.63` (`711.43–788.50`) | baseline | `0.78 MB/s` | `2,006 / 2,160` | `4,564` (`1019/509/3063`) | — | `12.1%` |
| | `4:2` | **`177.26`** (`177.12–181.09`) | **`492.72`** (`474.04–520.06`) | **`-35.0%`** | `1.38 MB/s` | `3,226 / 3,454` | `2,596` (`735/282/1579`) | `1,580 / ~2,151` (**`73.5%`**) | `17.4%` |
| | `10:3` | `191.31` (`190.35–194.22`) | `506.87` (`494.41–514.83`) | `-33.2%` | `1.20 MB/s` | `2,718 / 2,914` | `3,079` (`779/276/1992`) | `1,619 / ~2,091` (**`77.4%`**) | `16.2%` |

Under true 4-packet bursts (`B1`), 3–4 consecutive drops exceed `FEC(4:2)`'s 2-parity budget per 6-shard block: its true-loss recovery rate drops from **92.2%** (`N3`) to **77.4%** (`B1`), while `FEC(10:3)` sustains **93.7%** across its wider 13-shard block with ~16% less UDP bandwidth.

---

## 5. 2048B Large-Packet Comparison (`N0 / N2 / N3 / B1`, 3× Median)

> Note: Each 2048B message splits into 2 KCP segments (full MTU + tail). `N0`, `N2`, `N3`, and `B1` cover zero-loss, 5% random, 10% short-burst, and 10% 4-packet burst regimes (`N1` has minor impact; high-load bottleneck behavior is isolated in Section 6.2).

| Profile | FEC | RTT P50 (ms) | RTT P99 (ms) | P99 Delta | Bi-dir UDP | Kernel Drops (Cli/Srv) | Server `retrans` (`L/F/E`) | FEC Rec (`loss / late`) | Server CPU (4W / per-W) |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| **N0** | `0:0` | `0.73` (`0.70–0.75`) | `1.44` (`1.43–1.53`) | baseline | `3.94 MB/s` | `0 / 0` | `0` | `0` | `12.9%` (`3.2%`) |
| | `4:2` | `0.97` (`0.93–1.02`) | `1.96` (`1.87–2.29`) | `+36%` *(enc)* | `8.90 MB/s` | `0 / 0` | `0` | `0` | `18.2%` (`4.6%`) |
| | `10:3` | `0.94` (`0.87–0.97`) | `2.05` (`2.02–2.19`) | `+42%` *(enc)* | `6.92 MB/s` | `0 / 0` | `0` | `0` | `16.9%` (`4.2%`) |
| **N2** | `0:0` | `119.09` (`118.71–119.42`) | `301.80` (`290.23–302.88`) | baseline | `4.79 MB/s` | `1,066 / 1,163` | `5,857` (`1327/742/3806`) | `0` | `19.5%` (`4.9%`) |
| | `4:2` | **`106.71`** (`106.55–106.80`) | **`142.29`** (`142.04–143.02`) | **`-52.9%`** | `9.83 MB/s` | `1,644 / 1,753` | `3,290` (`1120/350/1807`) | `11,256` (**`1,108`** / `10,164`) | `31.9%` (`8.0%`) |
| | `10:3` | `110.57` (`110.38–110.87`) | `176.50` (`173.85–176.84`) | `-41.5%` | `8.03 MB/s` | `1,434 / 1,462` | `3,971` (`1178/439/2345`) | `5,809` (**`1,106`** / `4,697`) | `29.2%` (`7.3%`) |
| **N3** | `0:0` | `182.15` (`179.63–184.86`) | `459.49` (`440.32–503.34`) | baseline | `5.20 MB/s` | `2,344 / 2,529` | `8,654` (`1235/1204/6264`) | `0` | `20.3%` (`5.1%`) |
| | `4:2` | `132.03` (`131.76–132.55`) | `261.83` (`259.50–267.85`) | `-43.0%` | `9.98 MB/s` | `3,579 / 3,710` | `4,510` (`1016/582/2896`) | `12,828` (**`2,241`** / `10,587`) | `32.2%` (`8.0%`) |
| | `10:3` | **`138.65`** (`138.64–138.91`) | **`247.76`** (`243.21–254.52`) | **`-46.1%`** | **`8.29 MB/s`** | `2,973 / 3,088` | `5,234` (`1126/565/3524`) | `7,080` (**`2,149`** / `4,928`) | `29.7%` (`7.4%`) |
| **B1** | `0:0` | `159.51` (`158.34–159.93`) | `445.95` (`443.54–448.08`) | baseline | `5.14 MB/s` | `2,383 / 2,453` | `8,204` (`1385/1139/5624`) | `0` | `20.1%` (`5.0%`) |
| | `4:2` | `134.18` (`134.14–134.64`) | `306.97` (`305.80–355.30`) | `-31.2%` | `10.14 MB/s` | `3,523 / 3,774` | `5,484` (`1123/766/3473`) | `12,861` (**`1,788`** / `11,074`) | `32.3%` (`8.1%`) |
| | `10:3` | **`139.28`** (`139.21–139.77`) | **`304.47`** (`297.03–312.84`) | **`-31.7%`** | **`8.39 MB/s`** | `3,046 / 3,025` | `5,624` (`1219/676/3781`) | `6,983` (**`1,985`** / `4,998`) | `30.3%` (`7.6%`) |

- Actual UDP wire amplification spans **`1.73×–2.26×` (`4:2`)** and **`1.51×–1.76×` (`10:3`)**, because short `ackNoDelay` ACKs and 2048B tail segments share stripes with full-MTU segments and parity shards pad to the stripe's max length.
- Under 2048B + 10% loss (`N3` / `B1`), `FEC(10:3)` matches or beats `FEC(4:2)` on P99 while saving **~17%** UDP bandwidth and ~7% CPU.

---

## 6. Blackout Recovery & `NC=0` (Reno) Congestion Bottleneck

### 6.1 Complete Link Blackout (`loss 100%`, `FEC 4:2`, `NoDelay(1,20,2,1)`, `deadLink=20`)

8 concurrent sessions at 20 Hz on `N1` baseline; inject 100% packet drop on both ends after 3s for the stated duration, then restore `N1`:

| Blackout | Survived | Hit `deadLink` | Recovery P50 / Max (restore → 1st reply) | `errors / seqErr / payloadErr` | Behavior |
| --- | --- | --- | --- | --- | --- |
| **`200 ms`** | **`8 / 8`** | `0` | `267.5 / 332.9 ms` | `0 / 0 / 0` | Seamless lossless resume |
| **`1,000 ms`** | **`8 / 8`** | `0` | `417.6 / 465.3 ms` | `0 / 0 / 0` | Seamless lossless resume |
| **`5,000 ms`** | `2 / 8` | **`6`** | `518.0 / 527.4 ms` (survivors) | `0 / 0 / 0` | Reaches `NoDelay(1,20,2,1)` + `deadLink=20` ~5s threshold |
| **`10,000 ms`** | `0 / 8` | **`8`** | — | `0 / 0 / 0` | All sessions cleanly trigger `deadLink` disconnect |

> With `NoDelay(1,20,2,1)` (`minRto=30ms`, 1.5× backoff) and default `deadLink=20`, 20 consecutive failed transmits exhaust in ~4.5–5.5s. If mobile clients must survive 10s elevator/tunnel blackouts without reconnecting, raise `setDeadLink(40)` or pair app-level reconnect with token-based session resume.

### 6.2 Reno Congestion Control (`NC=0` vs `NC=1`) & 4 Mbps `tc tbf` Bottleneck

| Scenario | Config (`FEC`, `NC`) | QPS | RTT P50 / P95 / P99 (ms) | Bi-dir UDP | Server `retrans` (`L` RTO) | CPU (4W) |
| --- | --- | --- | --- | --- | --- | --- |
| **Uncongested `N2`**<br>256B `32c×30Hz` | `0:0`, `NC=1` | `925.1` | `105.29 / 221.97 / 262.97` | `0.68 MB/s` | `1,564` (`L=871`) | `11.5%` |
| | `0:0`, `NC=0` (Reno) | `924.2` | `115.39 / 272.57 / 410.33` | `0.66 MB/s` | `1,417` (`L=687`) | `10.7%` |
| | `4:2`, `NC=1` | `927.9` | `98.11 / 125.85 / 154.17` | `1.32 MB/s` | `907` (`L=671`) | `17.5%` |
| | `4:2`, `NC=0` (Reno) | `927.7` | `100.06 / 155.12 / 245.71` | `1.33 MB/s` | `926` (`L=638`) | `16.3%` |
| **4 Mbps `tbf` + `N2`**<br>2048B `8c×25Hz` | `0:0`, `NC=1` | `98.7` | `1757.86 / 5275.63 / 6170.47` | `1.05 MB/s` | `1,971` (`L=1,561`) | `6.8%` |
| | **`0:0`, `NC=0` (Reno)** | **`161.9` (+64%)** | **`1159.94 / 2324.86 / 2626.99` (-57%)** | `0.85 MB/s` | `1,037` (**`L=296`**, -81%) | `6.2%` |
| | `4:2`, `NC=1` | `38.4` | `2118.98 / 8619.59 / 9407.17` | `1.51 MB/s` | `1,189` (`L=1,184`) | `7.0%` |
| | `4:2`, `NC=0` (Reno) | `87.2` (+127%) | `3286.40 / 6214.56 / 6666.68` | `0.89 MB/s` | `414` (`L=165`, -86%) | `6.2%` |

On a bandwidth-saturated 4 Mbps link, `NC=1` + `FEC(4:2)` triggers severe bufferbloat (P99 `9.4s`, `38.4 QPS`). Enabling **Reno (`NC=0`) without FEC** delivers **4.2× higher throughput** (`161.9 QPS`) and **3.6× lower P99** (`2.6s`), directly exercising and validating `KcpState`'s Reno path.

---

## 7. Real `kcp-go` v5 ↔ Workerman PHP Weak-Network Interop

Real [`xtaci/kcp-go` v5](../tests/interop/main.go) (`-bench-mode async-rate -clients 16 -rate 30 -duration 10 -crypto aes-gcm -framed=true`) against Workerman PHP server:

| Profile | Size | FEC | QPS | `err / seqErr / payloadErr / csumErr` | RTT P50 / P95 / P99 (ms) | Server FEC (`loss / late`) | CPU (4W) |
| --- | --- | --- | --- | --- | --- | --- | --- |
| **N3** | 256B | `4:2` | `473.6` | **`0 / 0 / 0 / 0`** | `120.19 / 174.64 / 242.53` | `2,460` (`461` / `1,999`) | `10.1%` |
| **N3** | 256B | `10:3` | `472.7` | **`0 / 0 / 0 / 0`** | `126.45 / 224.91 / 272.33` | `1,386` (`530` / `856`) | `9.8%` |
| **B1** | 256B | `4:2` | `472.5` | **`0 / 0 / 0 / 0`** | `121.03 / 198.90 / 276.15` | `2,507` (`454` / `2,053`) | `11.6%` |
| **B1** | 256B | `10:3` | `471.4` | **`0 / 0 / 0 / 0`** | `126.43 / 236.66 / 283.64` | `1,338` (`436` / `902`) | `10.6%` |
| **N4** | 256B | `4:2` | `471.0` | **`0 / 0 / 0 / 0`** | `170.02 / 314.46 / 395.21` | `2,804` (`900` / `1,904`) | `11.0%` |
| **B1** | 2048B | `4:2` | `472.5` | **`0 / 0 / 0 / 0`** | `135.02 / 261.40 / 349.47` | `6,634` (`894` / `5,740`) | `19.8%` |
| **B1** | 2048B | `10:3` | `471.6` | **`0 / 0 / 0 / 0`** | `138.79 / 221.90 / 292.82` | `3,545` (`905` / `2,640`) | `17.8%` |

All 7 weak-network interop runs passed with **zero errors, zero sequence gaps, zero payload corruption, and zero AEAD failures** across **4,580+ true-loss Reed-Solomon recoveries**. Under `2048B + B1` (4-pkt bursts), `FEC(10:3)` outperforms `FEC(4:2)` on P99 (`292.82` vs `349.47 ms`, `-16.2%`).

---

## 8. External Baseline: Plaintext `TCP_NODELAY + Frame` (256B, 3× Median)

Workerman 4-worker `ext-event` TCP server (`TCP_NODELAY=1`, `Frame`, **plaintext** — giving TCP a CPU/wire advantage) vs encrypted Workerman-KCP (`AES-256-GCM + Frame`):

| Profile | Plaintext TCP P50 / P99 (ms) | KCP `FEC(0:0)` P50 / P99 (ms) | KCP `FEC(4:2)` P50 / P99 (ms) | KCP `4:2` vs TCP P99 |
| --- | --- | --- | --- | --- |
| **N0** (LAN 0%) | **`0.12 / 0.32`** (`0.30–0.33`) | `0.59 / 1.19` | `0.60 / 1.38` | TCP wins on lossless LAN |
| **N1** (~40ms / 1%) | `40.56 / 105.80` (`104.3–108.3`) | `40.50 / 84.52` | **`38.66 / 58.72`** | **`-44.5%`** (1.8× lower) |
| **N2** (~100ms / 5%) | `109.60 / 332.53` (`300.7–347.7`) | `105.44 / 264.80` | **`97.96 / 153.15`** | **`-53.9%`** (2.2× lower) |
| **N3** (~120ms / 10%) | `175.33 / 545.21` (`535.4–598.5`) | `140.84 / 411.43` | **`120.50 / 240.40`** | **`-55.9%`** (2.3× lower) |
| **B1** (~120ms / 10% 4-pkt burst) | `172.50 / 606.80` (`583.8–623.9`) | `141.71 / 406.33` | **`122.02 / 287.12`** | **`-52.7%`** (2.1× lower) |
| **N4** (~160ms / 19% + reorder) | `388.98 / 1,461.18` (`1282–2696`) | `302.23 / 770.98` | **`169.99 / 386.90`** | **`-73.5%`** (**3.8× lower**, P50 **2.3× faster**) |

---

## 9. Reproducing the Benchmarks

```powershell
# Run all 7 sections (3 repeats per matrix cell; writes docs/weaknet/results.json)
.\docs\weaknet\run_weaknet.ps1 -Section all -Repeats 3

# Or run individual sections (core | burst | large | blackout | congestion | kcpgo | tcp | cleanup)
.\docs\weaknet\run_weaknet.ps1 -Section kcpgo
.\docs\weaknet\run_weaknet.ps1 -Section cleanup
```

<details>
<summary>Manual single-run CLI &amp; <code>tc netem</code>/<code>tbf</code> commands</summary>

```bash
# 1. ts-kcp-bench client (256B, FEC 4:2, NC=1)
node src/cli.ts --target <SERVER_IP>:9000 --clients 32 --mode rate --rate 30 --duration 10 \
  --size 256 --crypto aes-gcm --key-len 32 --fec 4:2 --oob-ratio 0 --framed true \
  --mtu 1400 --interval 20 --ramp-up 500 --nc true

# 2. Native kcp-go v5 interop client (2048B, FEC 10:3)
./bench-linux -mode bench -bench-mode async-rate -addr <SERVER_IP>:9000 -clients 16 -rate 30 \
  -duration 10 -size 2048 -crypto aes-gcm -pass demo-pass -salt demo-salt -key-len 32 \
  -ds 10 -ps 3 -framed=true

# 3. Symmetric tc netem rule (always del before add)
tc qdisc del dev eth0 root 2>/dev/null || true
tc qdisc add dev eth0 root netem limit 10000 delay 60ms 15ms distribution normal loss gemodel 1.32% 25%   # B1 (10% bi-dir, 4-pkt burst)

# 4. 4 Mbps TBF bottleneck + 2.5% loss (Section 6.2)
tc qdisc del dev eth0 root 2>/dev/null || true
tc qdisc add dev eth0 root handle 1: tbf rate 4mbit burst 32kb latency 100ms
tc qdisc add dev eth0 parent 1:1 handle 10: netem limit 10000 delay 50ms 10ms distribution normal loss 2.5%
```

</details>
