<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use Workerman\Events\Select;
use Workerman\Kcp\AsyncKcpConnection;
use Workerman\Kcp\KcpConfig;
use Workerman\Kcp\KcpConnection;
use Workerman\Kcp\KcpCrypto;
use Workerman\Kcp\KcpScheduler;
use Workerman\Kcp\KcpSession;
use Workerman\Kcp\KcpWorker;

function benchRoundtrip(string $label, string $cryptoMode, int $ds, int $ps, int $msgSize, int $count): void
{
    $loop = new Select();
    $key = KcpCrypto::pbkdf2Key('bench-pass', 'bench-salt', 1024, 32);

    $worker = new KcpWorker('udp://127.0.0.1:0');
    $worker->kcp
        ->setNoDelay(true, 10, 2, true)
        ->setWindowSize(256, 256)
        ->setAckNoDelay(true)
        ->setFec($ds, $ps);
    if ($cryptoMode !== 'none') {
        $worker->kcp->setCrypto($cryptoMode, $key);
    }

    $worker->onMessage = static function (KcpConnection $c, string $data): void {
        $c->send($data);
    };
    $worker->attachEventLoop($loop);
    $worker->listen(true);
    $addr = $worker->getUdpSocket()->getLocalAddress();

    $cliCfg = (new KcpConfig())
        ->setNoDelay(true, 10, 2, true)
        ->setWindowSize(256, 256)
        ->setAckNoDelay(true)
        ->setFec($ds, $ps);
    if ($cryptoMode !== 'none') {
        $cliCfg->setCrypto($cryptoMode, $key);
    }

    $client = new AsyncKcpConnection("udp://{$addr}", $cliCfg);
    $payload = str_repeat('B', $msgSize);
    $rtts = [];
    $sentAt = 0.0;
    $done = 0;

    $sendNext = static function () use ($client, $payload, &$sentAt): void {
        $sentAt = hrtime(true) / 1_000_000.0;
        $client->send($payload);
    };

    $client->onMessage = static function () use (&$rtts, &$sentAt, &$done, $count, $sendNext, $loop): void {
        $rtts[] = (hrtime(true) / 1_000_000.0) - $sentAt;
        $done++;
        if ($done >= $count) {
            $loop->stop();
            return;
        }
        $sendNext();
    };

    $t0 = hrtime(true);
    $client->connect($loop);
    $sendNext();
    $tid = $loop->delay(15.0, static fn () => $loop->stop());
    $loop->run();
    $loop->offDelay($tid);
    $elapsedSec = (hrtime(true) - $t0) / 1_000_000_000.0;

    sort($rtts);
    $n = count($rtts);
    $p50 = $n > 0 ? $rtts[(int)($n * 0.50)] : 0.0;
    $p95 = $n > 0 ? $rtts[min($n - 1, (int)($n * 0.95))] : 0.0;
    $p99 = $n > 0 ? $rtts[min($n - 1, (int)($n * 0.99))] : 0.0;
    $mbps = ($done * $msgSize * 2) / (1024 * 1024) / max(0.0001, $elapsedSec);
    $sched = $worker->getScheduler();

    printf(
        "%-36s | %4d/%d msgs | %6.2f MB/s | RTT P50=%.2fms P95=%.2fms P99=%.2fms | maxJitter=%.2fms\n",
        $label,
        $done,
        $count,
        $mbps,
        $p50,
        $p95,
        $p99,
        $sched ? $sched->maxJitterMs : 0.0
    );

    $client->close();
    $worker->stop(true);
    AsyncKcpConnection::resetSchedulers();
}

function benchIdleMemory(int $sessionCount): void
{
    gc_collect_cycles();
    $memBefore = memory_get_usage(false);
    $sched = new KcpScheduler(null, 60.0);
    $cfg = (new KcpConfig())
        ->setCrypto(KcpCrypto::MODE_AES_GCM, KcpCrypto::pbkdf2Key('m', 's', 1024, 32))
        ->setFec(4, 2);

    $sessions = [];
    $noop = static function (): void {};
    for ($i = 0; $i < $sessionCount; $i++) {
        $s = new KcpSession($i + 1, $cfg, $noop, $sched);
        $sessions[] = new KcpConnection($s, "127.0.0.1:" . (10000 + $i));
    }
    $memAfter = memory_get_usage(false);
    $perSessionKb = ($memAfter - $memBefore) / $sessionCount / 1024.0;
    printf(
        "Idle memory (%d sessions, AES-GCM+FEC): total=%.2f MB, per-session=%.2f KB\n",
        $sessionCount,
        ($memAfter - $memBefore) / (1024 * 1024),
        $perSessionKb
    );

    foreach ($sessions as $c) {
        $c->close();
    }
    $sched->stop();
}

echo "=== Workerman-KCP Benchmark (Select backend, localhost) ===\n";
benchRoundtrip('Plain 256B short msgs', 'none', 0, 0, 256, 300);
benchRoundtrip('Plain 8KB msgs', 'none', 0, 0, 8192, 100);
benchRoundtrip('AES-256-GCM + FEC(4,2) 256B', 'aes-gcm', 4, 2, 256, 300);
benchRoundtrip('AES-256-GCM + FEC(4,2) 8KB', 'aes-gcm', 4, 2, 8192, 100);
benchRoundtrip('AES-256-CFB + FEC(4,2) 8KB', 'aes-cfb', 4, 2, 8192, 100);
benchIdleMemory(1000);
