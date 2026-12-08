import http from 'node:http';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import {
  BenchRunner,
  DEFAULT_BENCH_CONFIG,
  type BenchConfig,
  type MetricsSnapshot,
  type RunReport,
} from './runner.ts';

const __dirname = dirname(fileURLToPath(import.meta.url));
const HTML_PATH = join(__dirname, '..', 'public', 'index.html');
const REPORTS_DIR = join(__dirname, '..', 'reports');
const PORT = Number(process.env.UI_PORT || 3000);
const HOST = process.env.UI_HOST || '127.0.0.1';

const sseClients = new Set<http.ServerResponse>();
const reports: RunReport[] = [];

function broadcast(event: string, data: unknown): void {
  const payload = event === 'message'
    ? `data: ${JSON.stringify(data)}\n\n`
    : `event: ${event}\ndata: ${JSON.stringify(data)}\n\n`;
  for (const res of sseClients) {
    try {
      res.write(payload);
    } catch {
      sseClients.delete(res);
    }
  }
}

const runner = new BenchRunner(DEFAULT_BENCH_CONFIG, {
  onSnapshot: (snap: MetricsSnapshot) => broadcast('message', snap),
  onDone: (snap: MetricsSnapshot, report: RunReport) => {
    if (report.summary.sent > 0 || report.summary.recv > 0) {
      reports.push(report);
      if (reports.length > 50) reports.shift();
      broadcast('report', report);
    }
    broadcast('message', snap);
  },
});

function formatMarkdownReport(list: RunReport[], title = 'Workerman KCP (Linux ext-event) 压测报告'): string {
  const now = new Date().toISOString();
  const lines: string[] = [
    `# ${title}`,
    '',
    `- **生成时间**: ${now}`,
    `- **测试轮次**: ${list.length}`,
    '',
    '## 汇总对比表',
    '',
    '| # | 模式 | 并发 | 频率(Hz) | 包长(B) | 加密 / FEC | 时长(s) | 均 QPS / 峰值 | 吞吐 TX/RX (MB/s) | RTT P50 / P95 / P99 / Max (ms) | 收/发 (丢包率) | OOB | 错误 | Worker 分片 |',
    '| --- | --- | ---: | ---: | ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | --- |',
  ];

  list.forEach((r, idx) => {
    const c = r.config;
    const s = r.summary;
    const lossPct = s.sent > 0 ? (((s.sent - s.recv) / s.sent) * 100).toFixed(2) : '0.00';
    const fecStr = c.fecDs > 0 && c.fecPs > 0 ? `${c.fecDs}:${c.fecPs}` : 'off';
    const pids = Object.entries(s.workerPids)
      .sort((a, b) => Number(a[0]) - Number(b[0]))
      .map(([p, n]) => `${p}:${n}`)
      .join(', ') || '-';
    lines.push(
      `| ${idx + 1} | ${c.mode} | ${c.clients} | ${c.rate} | ${c.size} | ${c.crypto} / ${fecStr} | ${s.elapsedSec} | ${s.qps} / ${r.peakQps} | ${s.txMbps} / ${s.rxMbps} | ${s.rttP50} / ${s.rttP95} / ${s.rttP99} / ${s.rttMax} | ${s.recv}/${s.sent} (${lossPct}%) | ${s.oobRecv}/${s.oobSent} | ${s.errors} | ${pids} |`
    );
  });

  lines.push('', '## 各轮详情与 RTT 分布', '');
  list.forEach((r, idx) => {
    const c = r.config;
    const s = r.summary;
    lines.push(
      `### 第 ${idx + 1} 轮：${c.mode} | ${c.clients} 并发 × ${c.rate}Hz × ${c.size}B (${c.crypto}, FEC ${c.fecDs}:${c.fecPs})`,
      '',
      `- **目标**: \`${c.target}\` | **帧协议**: ${c.framed ? 'Frame' : 'Raw'} | **耗时**: ${s.elapsedSec}s (${r.startedAt} ~ ${r.finishedAt})`,
      `- **消息统计**: 发送 ${s.sent} / 接收 ${s.recv} / 未回包 ${s.inflight} / OOB ${s.oobRecv}/${s.oobSent} / 错误 ${s.errors}`,
      `- **吞吐性能**: 均 QPS **${s.qps}**（峰值 **${r.peakQps}**），TX **${s.txMbps} MB/s**（峰值 ${r.peakTxMbps}），RX **${s.rxMbps} MB/s**（峰值 ${r.peakRxMbps}）`,
      `- **延迟分布 (ms)**: Min=${s.rttMin}, Avg=${r.rttAvg}, **P50=${s.rttP50}**, **P95=${s.rttP95}**, **P99=${s.rttP99}**, Max=${s.rttMax}`,
      ''
    );

    const totalSamples = r.rttHistogram.reduce((acc, b) => acc + b.count, 0) || 1;
    lines.push('| RTT 区间 | 样本数 | 占比 |', '| --- | ---: | ---: |');
    for (const b of r.rttHistogram) {
      lines.push(`| ${b.label} | ${b.count} | ${((b.count / totalSamples) * 100).toFixed(1)}% |`);
    }
    lines.push('');

    const pidEntries = Object.entries(s.workerPids).sort((a, b) => Number(a[0]) - Number(b[0]));
    if (pidEntries.length > 0) {
      const pidTotal = pidEntries.reduce((acc, [, v]) => acc + v, 0) || 1;
      lines.push('| Worker PID | 处理消息数 | 占比 |', '| --- | ---: | ---: |');
      for (const [pid, cnt] of pidEntries) {
        lines.push(`| ${pid} | ${cnt} | ${((cnt / pidTotal) * 100).toFixed(1)}% |`);
      }
      lines.push('');
    }
  });

  return lines.join('\n');
}

function readJsonBody(req: http.IncomingMessage): Promise<Record<string, unknown>> {
  return new Promise((resolve, reject) => {
    const chunks: Buffer[] = [];
    let total = 0;
    req.on('data', (c: Buffer) => {
      total += c.length;
      if (total > 10 * 1024 * 1024) {
        reject(new Error('Body too large'));
        req.destroy();
        return;
      }
      chunks.push(c);
    });
    req.on('end', () => {
      try {
        const raw = Buffer.concat(chunks).toString('utf8');
        resolve(raw ? JSON.parse(raw) : {});
      } catch (e) {
        reject(e);
      }
    });
    req.on('error', reject);
  });
}

function json(res: http.ServerResponse, status: number, body: unknown): void {
  res.writeHead(status, { 'Content-Type': 'application/json; charset=utf-8' });
  res.end(JSON.stringify(body));
}

const server = http.createServer(async (req, res) => {
  const url = req.url || '/';

  if (req.method === 'GET' && (url === '/' || url === '/index.html')) {
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    res.end(readFileSync(HTML_PATH));
    return;
  }

  if (req.method === 'GET' && url === '/api/state') {
    json(res, 200, { config: runner.getConfig(), snapshot: runner.getSnapshot(), reports });
    return;
  }

  if (req.method === 'GET' && url === '/api/reports') {
    json(res, 200, { reports });
    return;
  }

  if (req.method === 'DELETE' && url === '/api/reports') {
    reports.length = 0;
    json(res, 200, { ok: true });
    return;
  }

  if (req.method === 'GET' && url === '/api/reports/markdown') {
    const md = formatMarkdownReport(reports);
    res.writeHead(200, {
      'Content-Type': 'text/markdown; charset=utf-8',
      'Content-Disposition': `attachment; filename="kcp-bench-report-${Date.now()}.md"`,
    });
    res.end(md);
    return;
  }

  if (req.method === 'POST' && url === '/api/reports/save') {
    try {
      const body = await readJsonBody(req);
      const format = String(body.format || 'md');
      const stamp = new Date().toISOString().replace(/[:.]/g, '-');
      mkdirSync(REPORTS_DIR, { recursive: true });

      if (format === 'json') {
        const filePath = join(REPORTS_DIR, `kcp-report-${stamp}.json`);
        writeFileSync(filePath, JSON.stringify({ generatedAt: new Date().toISOString(), reports }, null, 2), 'utf8');
        json(res, 200, { ok: true, path: filePath });
      } else if (format === 'html' && typeof body.html === 'string') {
        const filePath = join(REPORTS_DIR, `kcp-report-${stamp}.html`);
        writeFileSync(filePath, body.html, 'utf8');
        json(res, 200, { ok: true, path: filePath });
      } else {
        const filePath = join(REPORTS_DIR, `kcp-report-${stamp}.md`);
        const md = formatMarkdownReport(reports, typeof body.title === 'string' ? body.title : undefined);
        writeFileSync(filePath, md, 'utf8');
        json(res, 200, { ok: true, path: filePath, markdown: md });
      }
    } catch (e) {
      json(res, 400, { ok: false, error: (e as Error).message });
    }
    return;
  }

  if (req.method === 'GET' && url === '/api/events') {
    res.writeHead(200, {
      'Content-Type': 'text/event-stream; charset=utf-8',
      'Cache-Control': 'no-cache',
      Connection: 'keep-alive',
    });
    sseClients.add(res);
    res.write(`data: ${JSON.stringify(runner.getSnapshot())}\n\n`);
    req.on('close', () => sseClients.delete(res));
    return;
  }

  if (req.method === 'POST' && url === '/api/start') {
    try {
      const body = (await readJsonBody(req)) as Partial<BenchConfig>;
      runner.start({ ...body, durationSec: Number(body.durationSec ?? 0) });
      json(res, 200, { ok: true, config: runner.getConfig() });
    } catch (e) {
      json(res, 400, { ok: false, error: (e as Error).message });
    }
    return;
  }

  if (req.method === 'POST' && url === '/api/update') {
    try {
      const body = (await readJsonBody(req)) as Partial<BenchConfig>;
      runner.updateLive(body);
      json(res, 200, { ok: true, config: runner.getConfig() });
    } catch (e) {
      json(res, 400, { ok: false, error: (e as Error).message });
    }
    return;
  }

  if (req.method === 'POST' && url === '/api/stop') {
    const summary = runner.stop();
    json(res, 200, { ok: true, summary, report: runner.getLastReport() });
    return;
  }

  res.writeHead(404);
  res.end('Not Found');
});

server.listen(PORT, HOST, () => {
  console.log(`[ts-kcp-bench UI] http://${HOST}:${PORT}`);
  console.log(`[ts-kcp-bench UI] Default target: ${DEFAULT_BENCH_CONFIG.target} (${DEFAULT_BENCH_CONFIG.crypto}, FEC ${DEFAULT_BENCH_CONFIG.fecDs}:${DEFAULT_BENCH_CONFIG.fecPs}, Frame)`);
});

process.on('SIGINT', () => {
  runner.stop();
  server.close(() => process.exit(0));
});
