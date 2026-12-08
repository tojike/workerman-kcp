import { KcpClient } from './client.ts';
import type { CryptoMode } from './crypto.ts';

export type BenchMode = 'rate' | 'pingpong' | 'burst' | 'idle';

export interface BenchConfig {
  target: string;
  clients: number;
  mode: BenchMode;
  rate: number;          // pkt/sec per client (rate mode)
  burstSize: number;     // packets per client per burst
  burstIntervalMs: number;
  size: number;          // payload bytes (>= 20)
  durationSec: number;   // 0 = run until stopped
  rampUpMs: number;
  crypto: CryptoMode;
  pass: string;
  salt: string;
  keyLen: number;
  fecDs: number;
  fecPs: number;
  oobRatio: number;      // 0..1
  framed: boolean;
  mtu: number;
  interval: number;
  nc: boolean;
}

export interface RttBucket {
  label: string;
  count: number;
}

export interface TimelinePoint {
  t: number;
  clients: number;
  qps: number;
  txMbps: number;
  rxMbps: number;
  rttP50: number;
  rttP95: number;
  rttP99: number;
}

export interface RunReport {
  id: string;
  startedAt: string;
  finishedAt: string;
  config: BenchConfig;
  summary: MetricsSnapshot;
  peakQps: number;
  peakTxMbps: number;
  peakRxMbps: number;
  rttAvg: number;
  rttHistogram: RttBucket[];
  timeline: TimelinePoint[];
}

export interface MetricsSnapshot {
  running: boolean;
  elapsedSec: number;
  activeClients: number;
  targetClients: number;
  mode: BenchMode;
  rate: number;
  size: number;
  oobRatio: number;
  sent: number;
  recv: number;
  oobSent: number;
  oobRecv: number;
  errors: number;
  seqErrors: number;
  payloadErrors: number;
  inflight: number;
  qps: number;
  txMbps: number;
  rxMbps: number;
  rttMin: number;
  rttP50: number;
  rttP95: number;
  rttP99: number;
  rttMax: number;
  workerPids: Record<string, number>;
  timestamp: number;
}

export const DEFAULT_BENCH_CONFIG: BenchConfig = {
  target: '127.0.0.1:9000',
  clients: 20,
  mode: 'rate',
  rate: 30,
  burstSize: 5,
  burstIntervalMs: 250,
  size: 256,
  durationSec: 0,
  rampUpMs: 500,
  crypto: 'aes-gcm',
  pass: 'demo-pass',
  salt: 'demo-salt',
  keyLen: 32,
  fecDs: 4,
  fecPs: 2,
  oobRatio: 0.1,
  framed: true,
  mtu: 1400,
  interval: 20,
  nc: true,
};

const MAGIC = Buffer.from('KCPB', 'ascii');

export function parseHostPort(target: string): { host: string; port: number } {
  const m6 = /^\[([^\]]+)\]:(\d+)$/.exec(target);
  if (m6) return { host: m6[1], port: Number(m6[2]) };
  const idx = target.lastIndexOf(':');
  if (idx <= 0) throw new Error(`Invalid target "${target}", expected host:port`);
  return { host: target.slice(0, idx), port: Number(target.slice(idx + 1)) };
}

function percentile(sorted: number[], p: number): number {
  if (sorted.length === 0) return 0;
  const idx = Math.min(sorted.length - 1, Math.floor(sorted.length * p));
  return sorted[idx];
}

interface VirtualUser {
  id: number;
  client: KcpClient;
  seq: number;
  expectedSeq: number;
  nextSendAt: number;
  awaitingReply: boolean;
}

export class BenchRunner {
  private cfg: BenchConfig;
  private users: VirtualUser[] = [];
  private running = false;
  private startMs = 0;
  private lastSnapMs = 0;
  private tickTimer: NodeJS.Timeout | null = null;
  private snapTimer: NodeJS.Timeout | null = null;
  private stopTimer: NodeJS.Timeout | null = null;

  private sent = 0;
  private recv = 0;
  private oobSent = 0;
  private oobRecv = 0;
  private errors = 0;
  private seqErrors = 0;
  private payloadErrors = 0;
  private lastRecv = 0;
  private lastTxBytes = 0;
  private lastRxBytes = 0;
  private windowRtts: number[] = [];
  private allRtts: number[] = [];
  private workerPids = new Map<number, number>();
  private nextUserId = 1;
  private padBuf: Buffer = Buffer.alloc(0);
  private startedAtIso = '';
  private peakQps = 0;
  private peakTxMbps = 0;
  private peakRxMbps = 0;
  private timeline: TimelinePoint[] = [];
  private lastReport: RunReport | null = null;

  private readonly onSnapshot?: (snap: MetricsSnapshot) => void;
  private readonly onDone?: (summary: MetricsSnapshot, report: RunReport) => void;

  constructor(
    config: Partial<BenchConfig> = {},
    callbacks: {
      onSnapshot?: (snap: MetricsSnapshot) => void;
      onDone?: (summary: MetricsSnapshot, report: RunReport) => void;
    } = {}
  ) {
    this.cfg = { ...DEFAULT_BENCH_CONFIG, ...config };
    this.onSnapshot = callbacks.onSnapshot;
    this.onDone = callbacks.onDone;
    this.rebuildPadBuf();
  }

  public getConfig(): BenchConfig {
    return { ...this.cfg };
  }

  public isRunning(): boolean {
    return this.running;
  }

  public start(override?: Partial<BenchConfig>): void {
    if (this.running) this.stop();
    if (override) this.cfg = { ...this.cfg, ...override };
    this.cfg.size = Math.max(20, this.cfg.size);
    this.cfg.clients = Math.max(1, Math.min(2000, Math.floor(this.cfg.clients)));
    this.cfg.rate = Math.max(0.1, this.cfg.rate);
    this.cfg.oobRatio = Math.max(0, Math.min(1, this.cfg.oobRatio));
    this.rebuildPadBuf();

    this.running = true;
    this.sent = 0;
    this.recv = 0;
    this.oobSent = 0;
    this.oobRecv = 0;
    this.errors = 0;
    this.seqErrors = 0;
    this.payloadErrors = 0;
    this.lastRecv = 0;
    this.lastTxBytes = 0;
    this.lastRxBytes = 0;
    this.windowRtts = [];
    this.allRtts = [];
    this.workerPids.clear();
    this.startedAtIso = new Date().toISOString();
    this.peakQps = 0;
    this.peakTxMbps = 0;
    this.peakRxMbps = 0;
    this.timeline = [];
    this.startMs = performance.now();
    this.lastSnapMs = this.startMs;

    this.adjustClients(this.cfg.clients, this.cfg.rampUpMs);

    // Unified 10ms drive loop for KCP flush + rate/burst/idle pacing
    this.tickTimer = setInterval(() => this.driveTick(), 10);
    this.snapTimer = setInterval(() => {
      const snap = this.buildSnapshot(false);
      if (snap.qps > this.peakQps) this.peakQps = snap.qps;
      if (snap.txMbps > this.peakTxMbps) this.peakTxMbps = snap.txMbps;
      if (snap.rxMbps > this.peakRxMbps) this.peakRxMbps = snap.rxMbps;
      if (this.timeline.length < 600) {
        this.timeline.push({
          t: snap.elapsedSec,
          clients: snap.activeClients,
          qps: snap.qps,
          txMbps: snap.txMbps,
          rxMbps: snap.rxMbps,
          rttP50: snap.rttP50,
          rttP95: snap.rttP95,
          rttP99: snap.rttP99,
        });
      }
      this.onSnapshot?.(snap);
    }, 500);

    if (this.cfg.durationSec > 0) {
      this.stopTimer = setTimeout(() => {
        this.stop();
      }, this.cfg.durationSec * 1000);
    }
  }

  /**
   * Hot-update concurrency/rate/size/mode/oobRatio while running (for Web UI sliders).
   */
  public updateLive(patch: Partial<Pick<BenchConfig, 'clients' | 'rate' | 'size' | 'mode' | 'oobRatio' | 'burstSize' | 'burstIntervalMs'>>): void {
    if (patch.size !== undefined) {
      this.cfg.size = Math.max(20, Math.floor(patch.size));
      this.rebuildPadBuf();
    }
    if (patch.rate !== undefined) this.cfg.rate = Math.max(0.1, Number(patch.rate));
    if (patch.mode !== undefined) {
      this.cfg.mode = patch.mode;
      for (const u of this.users) {
        u.awaitingReply = false;
        u.nextSendAt = performance.now();
      }
    }
    if (patch.oobRatio !== undefined) this.cfg.oobRatio = Math.max(0, Math.min(1, Number(patch.oobRatio)));
    if (patch.burstSize !== undefined) this.cfg.burstSize = Math.max(1, Math.floor(patch.burstSize));
    if (patch.burstIntervalMs !== undefined) this.cfg.burstIntervalMs = Math.max(20, Math.floor(patch.burstIntervalMs));
    if (patch.clients !== undefined) {
      this.cfg.clients = Math.max(1, Math.min(2000, Math.floor(patch.clients)));
      if (this.running) this.adjustClients(this.cfg.clients, 0);
    }
  }

  public stop(): MetricsSnapshot {
    const wasRunning = this.running;
    this.running = false;
    if (this.tickTimer) {
      clearInterval(this.tickTimer);
      this.tickTimer = null;
    }
    if (this.snapTimer) {
      clearInterval(this.snapTimer);
      this.snapTimer = null;
    }
    if (this.stopTimer) {
      clearTimeout(this.stopTimer);
      this.stopTimer = null;
    }

    const summary = this.buildSnapshot(true);
    const report = this.buildReport(summary);
    for (const u of this.users) u.client.close();
    this.users = [];

    if (wasRunning) {
      this.lastReport = report;
      this.onDone?.(summary, report);
    }
    return summary;
  }

  public getLastReport(): RunReport | null {
    return this.lastReport;
  }

  private buildReport(summary: MetricsSnapshot): RunReport {
    const rtts = this.allRtts;
    let sum = 0;
    const buckets: RttBucket[] = [
      { label: '<2ms', count: 0 },
      { label: '2-5ms', count: 0 },
      { label: '5-10ms', count: 0 },
      { label: '10-20ms', count: 0 },
      { label: '20-50ms', count: 0 },
      { label: '50-100ms', count: 0 },
      { label: '>=100ms', count: 0 },
    ];
    for (const r of rtts) {
      sum += r;
      if (r < 2) buckets[0].count++;
      else if (r < 5) buckets[1].count++;
      else if (r < 10) buckets[2].count++;
      else if (r < 20) buckets[3].count++;
      else if (r < 50) buckets[4].count++;
      else if (r < 100) buckets[5].count++;
      else buckets[6].count++;
    }
    const rttAvg = rtts.length > 0 ? Number((sum / rtts.length).toFixed(2)) : 0;
    return {
      id: `run-${Date.now()}`,
      startedAt: this.startedAtIso || new Date().toISOString(),
      finishedAt: new Date().toISOString(),
      config: { ...this.cfg },
      summary,
      peakQps: Number(Math.max(this.peakQps, summary.qps).toFixed(1)),
      peakTxMbps: Number(Math.max(this.peakTxMbps, summary.txMbps).toFixed(2)),
      peakRxMbps: Number(Math.max(this.peakRxMbps, summary.rxMbps).toFixed(2)),
      rttAvg,
      rttHistogram: buckets,
      timeline: this.timeline.slice(),
    };
  }

  public getSnapshot(): MetricsSnapshot {
    return this.buildSnapshot(false);
  }

  private adjustClients(targetCount: number, rampUpMs: number): void {
    const { host, port } = parseHostPort(this.cfg.target);
    const now = performance.now();

    while (this.users.length < targetCount) {
      const idx = this.users.length;
      const delay = rampUpMs > 0 && targetCount > 1 ? (rampUpMs * idx) / targetCount : 0;
      const id = this.nextUserId++;

      const user: VirtualUser = {
        id,
        client: null as unknown as KcpClient,
        seq: 0,
        expectedSeq: 1,
        nextSendAt: now + delay,
        awaitingReply: false,
      };

      user.client = new KcpClient({
        host,
        port,
        cryptoMode: this.cfg.crypto,
        pass: this.cfg.pass,
        salt: this.cfg.salt,
        keyLen: this.cfg.keyLen,
        fecDs: this.cfg.fecDs,
        fecPs: this.cfg.fecPs,
        mtu: this.cfg.mtu,
        framed: this.cfg.framed,
        nodelay: true,
        interval: this.cfg.interval,
        resend: 2,
        nc: this.cfg.nc,
        sndWnd: 256,
        rcvWnd: 256,
        onMessage: (data) => this.handleReply(user, data),
        onOob: () => {
          this.oobRecv++;
        },
        onError: () => {
          this.errors++;
        },
      });

      this.users.push(user);
    }

    while (this.users.length > targetCount) {
      const removed = this.users.pop()!;
      removed.client.close();
    }
  }

  private driveTick(): void {
    if (!this.running) return;
    const now = performance.now();
    const rateIntervalMs = 1000 / Math.max(0.1, this.cfg.rate);

    for (const u of this.users) {
      u.client.tick(now);

      if (this.cfg.mode === 'pingpong') {
        if (!u.awaitingReply && now >= u.nextSendAt) {
          u.awaitingReply = true;
          this.sendPacket(u, now);
        }
      } else if (this.cfg.mode === 'rate') {
        if (now >= u.nextSendAt) {
          this.sendPacket(u, now);
          // Avoid runaway catch-up if event loop lagged
          u.nextSendAt = Math.max(now + 1, u.nextSendAt + rateIntervalMs);
        }
      } else if (this.cfg.mode === 'burst') {
        if (now >= u.nextSendAt) {
          for (let i = 0; i < this.cfg.burstSize; i++) {
            this.sendPacket(u, now);
          }
          u.nextSendAt = now + this.cfg.burstIntervalMs;
        }
      } else if (this.cfg.mode === 'idle') {
        // Application-level heartbeat every 5s
        if (now >= u.nextSendAt) {
          this.sendPacket(u, now);
          u.nextSendAt = now + 5000;
        }
      }
    }
  }

  private sendPacket(u: VirtualUser, now: number): void {
    // Optionally send OOB alongside reliable stream when FEC is enabled
    if (this.cfg.oobRatio > 0 && this.cfg.fecDs > 0 && this.cfg.fecPs > 0 && Math.random() < this.cfg.oobRatio) {
      const oobBuf = Buffer.from(`oob-${u.id}-${u.seq}`);
      if (u.client.sendOob(oobBuf)) this.oobSent++;
    }

    // Backpressure guard so client doesn't OOM when server is saturated
    if (u.client.kcp.waitSnd() > 1024) {
      return;
    }

    const buf = Buffer.allocUnsafe(this.cfg.size);
    const seq = ++u.seq >>> 0;
    MAGIC.copy(buf, 0);
    buf.writeUInt32BE(seq, 4);
    buf.writeDoubleBE(now, 8);
    buf.writeUInt32BE(0, 16); // worker PID slot filled by server pid-echo
    if (this.cfg.size > 20) {
      this.padBuf.copy(buf, 20, 0, this.cfg.size - 20);
      // Tag first & last payload byte with seq-derived check byte to catch truncation/corruption
      const tag = (seq ^ u.id ^ 0x5a) & 0xff;
      buf[20] = tag;
      buf[this.cfg.size - 1] = tag;
    }

    if (u.client.send(buf)) {
      this.sent++;
    }
  }

  private handleReply(u: VirtualUser, data: Buffer): void {
    const now = performance.now();
    this.recv++;
    u.awaitingReply = false;

    if (
      data.length === this.cfg.size &&
      data.length >= 20 &&
      data[0] === 0x4b &&
      data[1] === 0x43 &&
      data[2] === 0x50 &&
      data[3] === 0x42
    ) {
      const seq = data.readUInt32BE(4);
      if (seq !== u.expectedSeq) {
        this.seqErrors++;
      }
      u.expectedSeq = (seq + 1) >>> 0;
      if (this.cfg.size > 20) {
        const tag = (seq ^ u.id ^ 0x5a) & 0xff;
        if (data[20] !== tag || data[this.cfg.size - 1] !== tag) {
          this.payloadErrors++;
        }
      }
      const sentAt = data.readDoubleBE(8);
      const rtt = Math.max(0, now - sentAt);
      this.windowRtts.push(rtt);
      if (this.allRtts.length < 200_000) {
        this.allRtts.push(rtt);
      }
      const workerPid = data.readUInt32BE(16);
      if (workerPid > 0) {
        this.workerPids.set(workerPid, (this.workerPids.get(workerPid) ?? 0) + 1);
      }
    } else {
      this.payloadErrors++;
    }

    if (this.running && this.cfg.mode === 'pingpong') {
      u.awaitingReply = true;
      this.sendPacket(u, now);
    }
  }

  private buildSnapshot(final: boolean): MetricsSnapshot {
    const now = performance.now();
    const dtSec = Math.max(0.001, (now - this.lastSnapMs) / 1000);
    const elapsedSec = this.startMs > 0 ? Math.max(0.001, (now - this.startMs) / 1000) : 0;

    let totalTxBytes = 0;
    let totalRxBytes = 0;
    for (const u of this.users) {
      totalTxBytes += u.client.txUdpBytes;
      totalRxBytes += u.client.rxUdpBytes;
    }

    const qps = final ? this.recv / elapsedSec : (this.recv - this.lastRecv) / dtSec;
    const txMbps = final
      ? totalTxBytes / elapsedSec / (1024 * 1024)
      : Math.max(0, totalTxBytes - this.lastTxBytes) / dtSec / (1024 * 1024);
    const rxMbps = final
      ? totalRxBytes / elapsedSec / (1024 * 1024)
      : Math.max(0, totalRxBytes - this.lastRxBytes) / dtSec / (1024 * 1024);

    if (!final) {
      this.lastSnapMs = now;
      this.lastRecv = this.recv;
      this.lastTxBytes = totalTxBytes;
      this.lastRxBytes = totalRxBytes;
    }

    const rttSrc = final ? this.allRtts : this.windowRtts;
    const sorted = rttSrc.slice().sort((a, b) => a - b);
    if (!final) this.windowRtts = [];

    const pidObj: Record<string, number> = {};
    for (const [pid, cnt] of this.workerPids.entries()) {
      pidObj[String(pid)] = cnt;
    }

    return {
      running: this.running,
      elapsedSec: Number(elapsedSec.toFixed(2)),
      activeClients: this.users.length,
      targetClients: this.cfg.clients,
      mode: this.cfg.mode,
      rate: this.cfg.rate,
      size: this.cfg.size,
      oobRatio: this.cfg.oobRatio,
      sent: this.sent,
      recv: this.recv,
      oobSent: this.oobSent,
      oobRecv: this.oobRecv,
      errors: this.errors,
      seqErrors: this.seqErrors,
      payloadErrors: this.payloadErrors,
      inflight: Math.max(0, this.sent - this.recv),
      qps: Number(qps.toFixed(1)),
      txMbps: Number(txMbps.toFixed(2)),
      rxMbps: Number(rxMbps.toFixed(2)),
      rttMin: Number((sorted[0] ?? 0).toFixed(2)),
      rttP50: Number(percentile(sorted, 0.5).toFixed(2)),
      rttP95: Number(percentile(sorted, 0.95).toFixed(2)),
      rttP99: Number(percentile(sorted, 0.99).toFixed(2)),
      rttMax: Number((sorted[sorted.length - 1] ?? 0).toFixed(2)),
      workerPids: pidObj,
      timestamp: Date.now(),
    };
  }

  private rebuildPadBuf(): void {
    const padLen = Math.max(0, this.cfg.size - 20);
    this.padBuf = Buffer.alloc(padLen, 0x41);
  }
}
