<?php

declare(strict_types=1);

use Workerman\Events\Event;
use Workerman\Kcp\KcpConnection;
use Workerman\Kcp\KcpCrypto;
use Workerman\Kcp\KcpWorker;
use Workerman\Protocols\Frame;
use Workerman\Timer;
use Workerman\Worker;

$autoload = __DIR__ . '/../vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "[FATAL] Missing vendor/autoload.php. Run `composer install` first.\n");
    exit(1);
}
require_once $autoload;

if (!extension_loaded('event')) {
    fwrite(STDERR, "[FATAL] ext-event is not loaded. Refusing to fall back to Select.\n");
    exit(1);
}

$envStr = static fn (string $k, string $def): string => ($v = getenv($k)) !== false && $v !== '' ? $v : $def;
$envInt = static fn (string $k, int $def): int => ($v = getenv($k)) !== false && $v !== '' ? (int)$v : $def;
$envFloat = static fn (string $k, float $def): float => ($v = getenv($k)) !== false && $v !== '' ? (float)$v : $def;
$envBool = static fn (string $k, bool $def): bool => ($v = getenv($k)) !== false && $v !== '' ? !in_array(strtolower($v), ['0', 'false', 'no', 'off'], true) : $def;

$listen = $envStr('LISTEN', 'udp://[::]:9000');
$workers = max(1, $envInt('WORKERS', 4));
$reusePort = $envBool('REUSE_PORT', true);
$strictLocalAddr = $envBool('STRICT_LOCAL_ADDR', true);
$cryptoMode = strtolower($envStr('CRYPTO', 'aes-gcm'));
$cryptoPass = $envStr('CRYPTO_PASS', 'demo-pass');
$cryptoSalt = $envStr('CRYPTO_SALT', 'demo-salt');
$cryptoKeyLen = $envInt('CRYPTO_KEY_LEN', 32);
$fecDs = $envInt('FEC_DS', 4);
$fecPs = $envInt('FEC_PS', 2);
$mtu = $envInt('MTU', 1400);
$nodelay = $envBool('NODELAY', true);
$interval = $envInt('INTERVAL', 20);
$resend = $envInt('RESEND', 2);
$nc = $envBool('NC', true);
$ackNoDelay = $envBool('ACK_NODELAY', true);
$sndWnd = $envInt('SND_WND', 256);
$rcvWnd = $envInt('RCV_WND', 256);
$idleTimeout = $envFloat('IDLE_TIMEOUT', 30.0);
$readBuf = $envInt('READ_BUF', 0);
$writeBuf = $envInt('WRITE_BUF', 0);
$dscp = $envInt('DSCP', 0);
$framed = $envBool('FRAMED', true);
$echoMode = strtolower($envStr('ECHO_MODE', 'pid-echo')); // echo | pid-echo | sink
$statsInterval = $envFloat('STATS_INTERVAL', 5.0);

// Force ext-event globally (never Select)
Worker::$eventLoopClass = Event::class;

$worker = new KcpWorker($listen);
$worker->name = 'workerman-kcp-event';
$worker->count = $workers;
$worker->reusePort = $reusePort;
$worker->eventLoop = Event::class;
$worker->protocol = $framed ? Frame::class : null;

$worker->kcp->strictLocalAddress = $strictLocalAddr;
$worker->kcp
    ->setMtu($mtu)
    ->setNoDelay($nodelay, $interval, $resend, $nc)
    ->setWindowSize($sndWnd, $rcvWnd)
    ->setAckNoDelay($ackNoDelay)
    ->setFec($fecDs, $fecPs)
    ->setIdleTimeout($idleTimeout)
    ->setReadBuffer($readBuf)
    ->setWriteBuffer($writeBuf)
    ->setDscp($dscp)
    ->setProtocol($worker->protocol);

if ($cryptoMode !== 'none') {
    $key = $cryptoMode === 'xor'
        ? $cryptoPass
        : KcpCrypto::pbkdf2Key($cryptoPass, $cryptoSalt, 1024, $cryptoKeyLen);
    $worker->kcp->setCrypto($cryptoMode, $key);
}

$worker->onWorkerStart = static function (KcpWorker $w) use ($cryptoMode, $fecDs, $fecPs, $framed, $echoMode, $statsInterval): void {
    $loopClass = Worker::$eventLoopClass;
    if ($loopClass !== Event::class) {
        fwrite(STDERR, "[FATAL] Expected " . Event::class . ", got {$loopClass}\n");
        Worker::stopAll(1);
        return;
    }

    $pid = getmypid();
    $udp = $w->getUdpSocket();
    $pktInfo = $udp && $udp->isPktInfoEnabled() ? 'on' : 'off';

    Worker::safeEcho(sprintf(
        "[worker#%d pid=%d] ready listen=%s loop=%s reusePort=%s pktInfo=%s rcvBuf=%d sndBuf=%d dscp=%d crypto=%s fec=%d:%d framed=%s mode=%s\n",
        $w->id,
        $pid,
        $udp ? $udp->getLocalAddress() : $w->getSocketName(),
        $loopClass,
        $w->reusePort ? 'on' : 'off',
        $pktInfo,
        $udp ? $udp->getReadBuffer() : 0,
        $udp ? $udp->getWriteBuffer() : 0,
        $udp ? $udp->getDscp() : -1,
        $cryptoMode,
        $fecDs,
        $fecPs,
        $framed ? 'frame' : 'raw',
        $echoMode
    ));

    $w->rxMsgs = 0;
    $w->rxBytes = 0;
    $w->rxOob = 0;
    $lastMsgs = 0;
    $lastBytes = 0;
    $readCpuSec = static function (): float {
        $ru = getrusage();
        return ($ru['ru_utime.tv_sec'] ?? 0) + ($ru['ru_utime.tv_usec'] ?? 0) / 1_000_000.0
            + ($ru['ru_stime.tv_sec'] ?? 0) + ($ru['ru_stime.tv_usec'] ?? 0) / 1_000_000.0;
    };
    $baseCpuSec = $readCpuSec();
    $lastCpuSec = $baseCpuSec;

    if ($statsInterval > 0) {
        Timer::repeat($statsInterval, static function () use ($w, $pid, $statsInterval, &$lastMsgs, &$lastBytes, $readCpuSec, $baseCpuSec, &$lastCpuSec): void {
            $dMsgs = $w->rxMsgs - $lastMsgs;
            $dBytes = $w->rxBytes - $lastBytes;
            $lastMsgs = $w->rxMsgs;
            $lastBytes = $w->rxBytes;
            $nowCpuSec = $readCpuSec();
            $cpuPct = (($nowCpuSec - $lastCpuSec) / $statsInterval) * 100.0;
            $lastCpuSec = $nowCpuSec;
            if ($w->getSessionCount() === 0 && $dMsgs === 0) {
                return;
            }
            $sched = $w->getScheduler();
            $jitter = $sched ? $sched->maxJitterMs : 0.0;
            if ($sched) {
                $sched->maxJitterMs = 0.0;
            }
            $snmp = $w->getSnmpSnapshot();
            Worker::safeEcho(sprintf(
                "[stats worker#%d pid=%d] sessions=%d(max=%d) qps=%.1f rx=%.2fMB/s pkts=%d/%d retrans=%d(lost=%d,fast=%d,early=%d) repeat=%d fecRec=%d(late=%d) csumErr=%d oob=%d maxJitter=%.2fms cpu=%.1f%% cpuSec=%.3f mem=%.2fMB\n",
                $w->id,
                $pid,
                $w->getSessionCount(),
                $snmp['maxConn'],
                $dMsgs / $statsInterval,
                $dBytes / $statsInterval / (1024 * 1024),
                $snmp['inPkts'],
                $snmp['outPkts'],
                $snmp['retransSegs'],
                $snmp['lostSegs'],
                $snmp['fastRetransSegs'],
                $snmp['earlyRetransSegs'],
                $snmp['repeatSegs'],
                $snmp['fecRecovered'],
                $snmp['fecRecoveredLate'],
                $snmp['inCsumErrors'],
                $snmp['oobPackets'],
                $jitter,
                $cpuPct,
                $nowCpuSec - $baseCpuSec,
                memory_get_usage(true) / (1024 * 1024)
            ));
        });
    }
};

$worker->onMessage = static function (KcpConnection $conn, string $data) use ($echoMode): void {
    /** @var KcpWorker $w */
    $w = $conn->worker;
    $w->rxMsgs++;
    $w->rxBytes += strlen($data);

    if ($echoMode === 'sink') {
        return;
    }

    // pid-echo: if payload starts with bench header magic "KCPB" (4B) + seq(4B) + ts(8B) + workerPid(4B),
    // stamp our worker PID at offset 16..20 while keeping payload length identical!
    if ($echoMode === 'pid-echo' && strlen($data) >= 20 && substr($data, 0, 4) === 'KCPB') {
        $data = substr($data, 0, 16) . pack('N', (int)getmypid()) . substr($data, 20);
    }

    $conn->send($data);
};

$worker->onOob = static function (KcpConnection $conn, string $payload): void {
    /** @var KcpWorker $w */
    $w = $conn->worker;
    $w->rxOob++;
    $conn->sendOob('oob-echo:' . $payload);
};

$worker->onError = static function (KcpConnection $conn, int $code, string $msg): void {
    Worker::safeEcho(sprintf("[error pid=%d conv=%d remote=%s] (%d) %s\n", getmypid(), $conn->getConv(), $conn->getRemoteAddress(), $code, $msg));
};

Worker::runAll();
