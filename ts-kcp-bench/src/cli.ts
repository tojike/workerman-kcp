import { parseArgs } from 'node:util';
import type { CryptoMode } from './crypto.ts';
import { BenchRunner, DEFAULT_BENCH_CONFIG, type BenchMode } from './runner.ts';

const { values } = parseArgs({
  options: {
    target: { type: 'string', default: DEFAULT_BENCH_CONFIG.target },
    clients: { type: 'string', default: String(DEFAULT_BENCH_CONFIG.clients) },
    mode: { type: 'string', default: DEFAULT_BENCH_CONFIG.mode },
    rate: { type: 'string', default: String(DEFAULT_BENCH_CONFIG.rate) },
    'burst-size': { type: 'string', default: String(DEFAULT_BENCH_CONFIG.burstSize) },
    'burst-interval': { type: 'string', default: String(DEFAULT_BENCH_CONFIG.burstIntervalMs) },
    size: { type: 'string', default: String(DEFAULT_BENCH_CONFIG.size) },
    duration: { type: 'string', default: '10' },
    'ramp-up': { type: 'string', default: String(DEFAULT_BENCH_CONFIG.rampUpMs) },
    crypto: { type: 'string', default: DEFAULT_BENCH_CONFIG.crypto },
    pass: { type: 'string', default: DEFAULT_BENCH_CONFIG.pass },
    salt: { type: 'string', default: DEFAULT_BENCH_CONFIG.salt },
    'key-len': { type: 'string', default: String(DEFAULT_BENCH_CONFIG.keyLen) },
    fec: { type: 'string', default: `${DEFAULT_BENCH_CONFIG.fecDs}:${DEFAULT_BENCH_CONFIG.fecPs}` },
    'oob-ratio': { type: 'string', default: String(DEFAULT_BENCH_CONFIG.oobRatio) },
    framed: { type: 'string', default: 'true' },
    mtu: { type: 'string', default: String(DEFAULT_BENCH_CONFIG.mtu) },
    interval: { type: 'string', default: String(DEFAULT_BENCH_CONFIG.interval) },
    nc: { type: 'string', default: 'true' },
  },
});

const [fecDsStr, fecPsStr] = (values.fec ?? '0:0').split(':');
const fecDs = Number(fecDsStr || 0);
const fecPs = Number(fecPsStr || 0);

const cfg = {
  target: values.target!,
  clients: Number(values.clients),
  mode: values.mode as BenchMode,
  rate: Number(values.rate),
  burstSize: Number(values['burst-size']),
  burstIntervalMs: Number(values['burst-interval']),
  size: Number(values.size),
  durationSec: Number(values.duration),
  rampUpMs: Number(values['ramp-up']),
  crypto: values.crypto as CryptoMode,
  pass: values.pass!,
  salt: values.salt!,
  keyLen: Number(values['key-len']),
  fecDs,
  fecPs,
  oobRatio: Number(values['oob-ratio']),
  framed: values.framed !== 'false' && values.framed !== '0',
  mtu: Number(values.mtu),
  interval: Number(values.interval),
  nc: values.nc !== 'false' && values.nc !== '0',
};

console.log(
  `[ts-kcp-bench] target=${cfg.target} clients=${cfg.clients} mode=${cfg.mode} rate=${cfg.rate}/s size=${cfg.size}B duration=${cfg.durationSec}s crypto=${cfg.crypto} fec=${cfg.fecDs}:${cfg.fecPs} oob=${cfg.oobRatio} framed=${cfg.framed} nc=${cfg.nc}`
);

let tickIdx = 0;
const runner = new BenchRunner(cfg, {
  onSnapshot: (s) => {
    tickIdx++;
    if (tickIdx % 2 !== 0) return; // print every 1s
    const pidSummary = Object.entries(s.workerPids)
      .map(([p, c]) => `${p}:${c}`)
      .join(',');
    console.log(
      `[t=${s.elapsedSec.toFixed(1)}s] clients=${s.activeClients} qps=${s.qps.toFixed(0)} tx=${s.txMbps.toFixed(2)}MB/s rx=${s.rxMbps.toFixed(2)}MB/s rtt(p50/p95/p99)=${s.rttP50}/${s.rttP95}/${s.rttP99}ms oob=${s.oobRecv}/${s.oobSent} inflight=${s.inflight} err=${s.errors}${pidSummary ? ` workers=[${pidSummary}]` : ''}`
    );
  },
  onDone: (s) => {
    console.log('\n=== Final Summary ===');
    console.log(`Elapsed:     ${s.elapsedSec}s`);
    console.log(`Messages:    sent=${s.sent} recv=${s.recv} inflight=${s.inflight} errors=${s.errors} seqErr=${s.seqErrors} payloadErr=${s.payloadErrors}`);
    console.log(`OOB:         sent=${s.oobSent} recv=${s.oobRecv}`);
    console.log(`Throughput:  avgQPS=${s.qps} tx=${s.txMbps} MB/s rx=${s.rxMbps} MB/s`);
    console.log(`RTT (ms):    min=${s.rttMin} p50=${s.rttP50} p95=${s.rttP95} p99=${s.rttP99} max=${s.rttMax}`);
    console.log(`Workers PID: ${JSON.stringify(s.workerPids)}`);
    process.exit(s.recv > 0 ? 0 : 1);
  },
});

process.on('SIGINT', () => {
  runner.stop();
});

runner.start();
