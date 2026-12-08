import net from 'node:net';
import { parseArgs } from 'node:util';

const { values } = parseArgs({
  options: {
    host: { type: 'string', default: '127.0.0.1' },
    port: { type: 'string', default: '9001' },
    clients: { type: 'string', default: '32' },
    rate: { type: 'string', default: '30' },
    size: { type: 'string', default: '256' },
    duration: { type: 'string', default: '10' },
  },
});

const host = values.host;
const port = Number(values.port);
const numClients = Number(values.clients);
const rate = Number(values.rate);
const size = Math.max(20, Number(values.size));
const durationSec = Number(values.duration);

const MAGIC = Buffer.from('KCPB', 'ascii');
const pad = Buffer.alloc(Math.max(0, size - 20), 0x41);

let sent = 0, recv = 0, errors = 0, seqErr = 0, payloadErr = 0;
let txBytes = 0, rxBytes = 0;
const rtts = [];
const sockets = [];
let running = true;

function pct(sorted, p) {
  if (sorted.length === 0) return 0;
  return sorted[Math.min(sorted.length - 1, Math.floor(sorted.length * p))];
}

const startMs = performance.now();

for (let i = 0; i < numClients; i++) {
  const cid = i + 1;
  const sock = net.createConnection({ host, port });
  sock.setNoDelay(true);
  let seq = 0;
  let expectedSeq = 1;
  let recvBuf = Buffer.alloc(0);
  let timer = null;

  sock.on('connect', () => {
    const intervalMs = 1000 / rate;
    const delay = (500 * i) / Math.max(1, numClients);
    setTimeout(() => {
      if (!running || sock.destroyed) return;
      timer = setInterval(() => {
        if (!running || sock.destroyed) return;
        if (sock.writableLength > 512 * 1024) return;
        const s = ++seq >>> 0;
        const wire = Buffer.allocUnsafe(4 + size);
        wire.writeUInt32BE(4 + size, 0);
        MAGIC.copy(wire, 4);
        wire.writeUInt32BE(s, 8);
        wire.writeDoubleBE(performance.now(), 12);
        wire.writeUInt32BE(0, 20);
        if (size > 20) {
          pad.copy(wire, 24);
          const tag = (s ^ cid ^ 0x5a) & 0xff;
          wire[24] = tag;
          wire[4 + size - 1] = tag;
        }
        txBytes += wire.length;
        sock.write(wire);
        sent++;
      }, intervalMs);
    }, delay);
  });

  sock.on('data', (chunk) => {
    rxBytes += chunk.length;
    recvBuf = recvBuf.length === 0 ? chunk : Buffer.concat([recvBuf, chunk]);
    while (recvBuf.length >= 4) {
      const total = recvBuf.readUInt32BE(0);
      if (total < 4 || total > 8 * 1024 * 1024) {
        errors++;
        sock.destroy();
        return;
      }
      if (recvBuf.length < total) break;
      const body = recvBuf.subarray(4, total);
      recvBuf = recvBuf.subarray(total);
      const now = performance.now();
      recv++;
      if (body.length === size && body[0] === 0x4b && body[1] === 0x43 && body[2] === 0x50 && body[3] === 0x42) {
        const rseq = body.readUInt32BE(4);
        if (rseq !== expectedSeq) seqErr++;
        expectedSeq = (rseq + 1) >>> 0;
        if (size > 20) {
          const tag = (rseq ^ cid ^ 0x5a) & 0xff;
          if (body[20] !== tag || body[size - 1] !== tag) payloadErr++;
        }
        rtts.push(Math.max(0, now - body.readDoubleBE(8)));
      } else {
        payloadErr++;
      }
    }
  });

  sock.on('error', () => { errors++; });
  sockets.push({ sock, stop: () => { if (timer) clearInterval(timer); sock.destroy(); } });
}

setTimeout(() => {
  running = false;
  const elapsed = (performance.now() - startMs) / 1000;
  for (const s of sockets) s.stop();
  rtts.sort((a, b) => a - b);
  const qps = (recv / elapsed).toFixed(1);
  const txM = (txBytes / elapsed / (1024 * 1024)).toFixed(2);
  const rxM = (rxBytes / elapsed / (1024 * 1024)).toFixed(2);
  console.log(`Elapsed:     ${elapsed.toFixed(2)}s`);
  console.log(`Messages:    sent=${sent} recv=${recv} inflight=${Math.max(0, sent - recv)} errors=${errors} seqErr=${seqErr} payloadErr=${payloadErr}`);
  console.log(`Throughput:  avgQPS=${qps} tx=${txM} MB/s rx=${rxM} MB/s`);
  console.log(`RTT (ms):    min=${pct(rtts, 0).toFixed(2)} p50=${pct(rtts, 0.5).toFixed(2)} p95=${pct(rtts, 0.95).toFixed(2)} p99=${pct(rtts, 0.99).toFixed(2)} max=${pct(rtts, 1).toFixed(2)}`);
  process.exit(0);
}, durationSec * 1000);
