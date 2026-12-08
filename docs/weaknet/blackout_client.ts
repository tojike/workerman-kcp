import { parseArgs } from 'node:util';
import { KcpClient } from '/bench/src/client.ts';

const { values } = parseArgs({
  options: {
    host: { type: 'string', default: '127.0.0.1' },
    port: { type: 'string', default: '9000' },
    clients: { type: 'string', default: '8' },
    fec: { type: 'string', default: '4:2' },
    'pre-sec': { type: 'string', default: '3' },
    'blackout-ms': { type: 'string', default: '1000' },
    'post-sec': { type: 'string', default: '6' },
  },
});

const host = values.host!;
const port = Number(values.port);
const numClients = Number(values.clients);
const [ds, ps] = (values.fec ?? '4:2').split(':').map(Number);
const preMs = Number(values['pre-sec']) * 1000;
const blackoutMs = Number(values['blackout-ms']);
const postMs = Number(values['post-sec']) * 1000;
const size = 256;
const MAGIC = Buffer.from('KCPB', 'ascii');
const pad = Buffer.alloc(size - 20, 0x41);

interface State {
  id: number;
  client: KcpClient;
  seq: number;
  expectedSeq: number;
  preRecv: number;
  postRecv: number;
  firstPostRecvMs: number | null;
  dead: boolean;
}

const states: State[] = [];
let sent = 0, recv = 0, errors = 0, seqErr = 0, payloadErr = 0;
const startMs = performance.now();
const restoreAtMs = startMs + preMs + blackoutMs;

for (let i = 0; i < numClients; i++) {
  const id = i + 1;
  const st: State = {
    id,
    client: null as unknown as KcpClient,
    seq: 0,
    expectedSeq: 1,
    preRecv: 0,
    postRecv: 0,
    firstPostRecvMs: null,
    dead: false,
  };
  st.client = new KcpClient({
    host,
    port,
    cryptoMode: 'aes-gcm',
    pass: 'demo-pass',
    salt: 'demo-salt',
    keyLen: 32,
    fecDs: ds,
    fecPs: ps,
    mtu: 1400,
    framed: true,
    nodelay: true,
    interval: 20,
    resend: 2,
    nc: true,
    sndWnd: 256,
    rcvWnd: 256,
    onMessage: (data) => {
      const now = performance.now();
      recv++;
      if (data.length === size && data[0] === 0x4b && data[1] === 0x43 && data[2] === 0x50 && data[3] === 0x42) {
        const rseq = data.readUInt32BE(4);
        if (rseq !== st.expectedSeq) seqErr++;
        st.expectedSeq = (rseq + 1) >>> 0;
        const tag = (rseq ^ id ^ 0x5a) & 0xff;
        if (data[20] !== tag || data[size - 1] !== tag) payloadErr++;
      } else {
        payloadErr++;
      }
      if (now < startMs + preMs) {
        st.preRecv++;
      } else if (now >= restoreAtMs) {
        st.postRecv++;
        if (st.firstPostRecvMs === null) {
          st.firstPostRecvMs = now - restoreAtMs;
        }
      }
    },
    onError: () => { errors++; },
  });
  states.push(st);
}

const tick = setInterval(() => {
  const now = performance.now();
  for (const st of states) {
    st.client.tick(now);
    if (st.client.kcp.dead) st.dead = true;
  }
}, 10);

const sender = setInterval(() => {
  const now = performance.now();
  for (const st of states) {
    if (st.client.kcp.dead || st.client.kcp.waitSnd() > 512) continue;
    const s = ++st.seq >>> 0;
    const buf = Buffer.allocUnsafe(size);
    MAGIC.copy(buf, 0);
    buf.writeUInt32BE(s, 4);
    buf.writeDoubleBE(now, 8);
    buf.writeUInt32BE(0, 16);
    pad.copy(buf, 20);
    const tag = (s ^ st.id ^ 0x5a) & 0xff;
    buf[20] = tag;
    buf[size - 1] = tag;
    if (st.client.send(buf)) sent++;
  }
}, 50); // 20 Hz

setTimeout(() => {
  clearInterval(tick);
  clearInterval(sender);
  const survived = states.filter((s) => s.postRecv > 0 && !s.dead).length;
  const deadCount = states.filter((s) => s.dead).length;
  const recTimes = states.map((s) => s.firstPostRecvMs).filter((x): x is number => x !== null).sort((a, b) => a - b);
  const recP50 = recTimes.length > 0 ? recTimes[Math.floor(recTimes.length * 0.5)] : -1;
  const recMax = recTimes.length > 0 ? recTimes[recTimes.length - 1] : -1;
  for (const st of states) st.client.close();
  console.log(JSON.stringify({
    blackoutMs,
    fec: `${ds}:${ps}`,
    clients: numClients,
    survived,
    deadClients: deadCount,
    recoveryP50Ms: Number(recP50.toFixed(1)),
    recoveryMaxMs: Number(recMax.toFixed(1)),
    sent,
    recv,
    errors,
    seqErr,
    payloadErr,
  }));
  process.exit(0);
}, preMs + blackoutMs + postMs);
