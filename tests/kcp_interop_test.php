<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use Workerman\Events\Select;
use Workerman\Kcp\AsyncKcpConnection;
use Workerman\Kcp\KcpConfig;
use Workerman\Kcp\KcpConnection;
use Workerman\Kcp\KcpCrypto;
use Workerman\Kcp\KcpWorker;
use Workerman\Protocols\Frame;

$interopBin = __DIR__ . '/interop/interop' . (DIRECTORY_SEPARATOR === '\\' ? '.exe' : '');
if (!is_file($interopBin)) {
    fwrite(STDERR, "Missing {$interopBin}. Build it first with: cd tests/interop && go build -o interop.exe .\n");
    exit(1);
}

function fail(string $msg): never
{
    fwrite(STDERR, "FAIL: {$msg}\n");
    exit(1);
}

/**
 * Direction A: Go kcp-go client -> PHP KcpWorker server.
 */
function runGoClientToPhpServer(
    string $name,
    string $interopBin,
    string $listenAddr,
    string $dialHost,
    string $cryptoMode,
    string $keyBin,
    int $ds,
    int $ps,
    bool $framed,
    int $payloadSize,
    int $count,
    string $oobPayload = ''
): void {
    $loop = new Select();
    $worker = new KcpWorker("udp://{$listenAddr}");
    $worker->kcp
        ->setNoDelay(true, 10, 2, true)
        ->setWindowSize(128, 128)
        ->setAckNoDelay(true)
        ->setFec($ds, $ps);
    if ($cryptoMode !== 'none') {
        $worker->kcp->setCrypto($cryptoMode, $keyBin);
    }
    $worker->protocol = $framed ? Frame::class : null;

    $connects = 0;
    $seenLocalIp = '';
    $worker->onConnect = static function (KcpConnection $conn) use (&$connects, &$seenLocalIp): void {
        $connects++;
        $seenLocalIp = $conn->getLocalIp();
    };
    $worker->onMessage = static function (KcpConnection $conn, string $data): void {
        $conn->send($data);
    };
    $worker->onOob = static function (KcpConnection $conn, string $data): void {
        $conn->sendOob('oob-echo:' . $data);
    };

    $worker->attachEventLoop($loop);
    $worker->listen(true);
    $port = $worker->getUdpSocket()->getLocalPort();
    $dialAddr = str_contains($dialHost, ':') ? "[{$dialHost}]:{$port}" : "{$dialHost}:{$port}";

    $cmd = [
        $interopBin,
        '-mode', 'client',
        '-addr', $dialAddr,
        '-crypto', $cryptoMode,
        '-key', bin2hex($keyBin),
        '-ds', (string)$ds,
        '-ps', (string)$ps,
        '-framed=' . ($framed ? 'true' : 'false'),
        '-size', (string)$payloadSize,
        '-count', (string)$count,
        '-oob', $oobPayload,
    ];

    $proc = proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($proc)) {
        fail("{$name}: failed to spawn Go client");
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $exitCode = null;

    $pollId = $loop->repeat(0.02, static function () use ($proc, $pipes, &$stdout, &$stderr, &$exitCode, $loop): void {
        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $exitCode = $status['exitcode'];
            $loop->stop();
        }
    });
    $timeoutId = $loop->delay(15.0, static fn () => $loop->stop());

    $loop->run();

    $loop->offRepeat($pollId);
    $loop->offDelay($timeoutId);
    $stdout .= (string)stream_get_contents($pipes[1]);
    $stderr .= (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
    $finalCode = $exitCode ?? $rc;

    $worker->stop(true);

    if ($finalCode !== 0 || !str_contains($stdout, 'OK ')) {
        fail("{$name}: rc={$finalCode} stdout={$stdout} stderr={$stderr}");
    }
    if ($connects !== 1) {
        fail("{$name}: expected onConnect once, got {$connects}");
    }
    echo "[PASS] {$name} | " . trim($stdout) . ($seenLocalIp !== '' ? " | serverLocal={$seenLocalIp}" : '') . "\n";
}

/**
 * Direction B: PHP AsyncKcpConnection client -> Go kcp-go server.
 */
function runPhpClientToGoServer(
    string $name,
    string $interopBin,
    string $listenAddr,
    string $cryptoMode,
    string $keyBin,
    int $ds,
    int $ps,
    bool $framed,
    int $payloadSize,
    int $count,
    string $oobPayload = ''
): void {
    $cmd = [
        $interopBin,
        '-mode', 'server',
        '-addr', $listenAddr,
        '-crypto', $cryptoMode,
        '-key', bin2hex($keyBin),
        '-ds', (string)$ds,
        '-ps', (string)$ps,
        '-framed=' . ($framed ? 'true' : 'false'),
        '-echo-oob=true',
    ];

    $proc = proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($proc)) {
        fail("{$name}: failed to spawn Go server");
    }
    fclose($pipes[0]);

    // Wait for "READY <addr>\n"
    $readyLine = fgets($pipes[1]);
    if ($readyLine === false || !str_starts_with($readyLine, 'READY ')) {
        $err = stream_get_contents($pipes[2]);
        proc_terminate($proc);
        proc_close($proc);
        fail("{$name}: Go server failed to start: {$readyLine} {$err}");
    }
    $boundAddr = trim(substr($readyLine, 6));

    $loop = new Select();
    $cfg = (new KcpConfig())
        ->setNoDelay(true, 10, 2, true)
        ->setWindowSize(128, 128)
        ->setAckNoDelay(true)
        ->setFec($ds, $ps)
        ->setProtocol($framed ? Frame::class : null);
    if ($cryptoMode !== 'none') {
        $cfg->setCrypto($cryptoMode, $keyBin);
    }

    $client = new AsyncKcpConnection("udp://{$boundAddr}", $cfg);

    $expected = [];
    for ($i = 0; $i < $count; $i++) {
        $buf = '';
        for ($j = 0; $j < $payloadSize; $j++) {
            $buf .= chr(($i * 19 + $j * 11 + 7) & 0xFF);
        }
        $expected[] = $buf;
    }

    $receivedFrames = [];
    $receivedRaw = '';
    $expectedRaw = implode('', $expected);
    $gotOob = $oobPayload === '';
    $oobTimerId = null;

    $checkDone = static function () use (&$receivedFrames, &$receivedRaw, $expected, $expectedRaw, $framed, &$gotOob, $loop): void {
        $streamDone = $framed
            ? (count($receivedFrames) === count($expected))
            : (strlen($receivedRaw) >= strlen($expectedRaw));
        if ($streamDone && $gotOob) {
            $loop->stop();
        }
    };

    $client->onMessage = static function (KcpConnection $c, string $data) use (&$receivedFrames, &$receivedRaw, $framed, $checkDone): void {
        if ($framed) {
            $receivedFrames[] = $data;
        } else {
            $receivedRaw .= $data;
        }
        $checkDone();
    };
    $client->onOob = static function (KcpConnection $c, string $data) use ($oobPayload, &$gotOob, $checkDone): void {
        if ($data === 'oob-echo:' . $oobPayload) {
            $gotOob = true;
            $checkDone();
        }
    };

    $client->connect($loop);
    foreach ($expected as $msg) {
        $client->send($msg);
    }
    if ($oobPayload !== '') {
        $client->sendOob($oobPayload);
        $oobTimerId = $loop->repeat(0.15, static function () use ($client, $oobPayload, &$gotOob): void {
            if (!$gotOob && !$client->isClosed()) {
                $client->sendOob($oobPayload);
            }
        });
    }

    $timeoutId = $loop->delay(15.0, static fn () => $loop->stop());
    $loop->run();

    $loop->offDelay($timeoutId);
    if ($oobTimerId !== null) {
        $loop->offRepeat($oobTimerId);
    }

    $client->close();
    AsyncKcpConnection::resetSchedulers();

    proc_terminate($proc);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    if ($framed) {
        if ($receivedFrames !== $expected) {
            fail("{$name}: framed echo mismatch (got " . count($receivedFrames) . "/{$count})");
        }
    } else {
        if ($receivedRaw !== $expectedRaw) {
            fail("{$name}: raw stream echo mismatch (got " . strlen($receivedRaw) . '/' . strlen($expectedRaw) . ' bytes)');
        }
    }
    if (!$gotOob) {
        fail("{$name}: did not receive OOB echo");
    }

    echo "[PASS] {$name} | count={$count} size={$payloadSize} oob=" . ($oobPayload !== '' ? 'true' : 'false') . " server={$boundAddr}\n";
}

$key32 = KcpCrypto::pbkdf2Key('interop-pass', 'interop-salt', 1024, 32);
$key16 = KcpCrypto::pbkdf2Key('interop-pass', 'interop-salt', 1024, 16);
$xorKey = 'xor-interop-secret';

// Direction A: kcp-go client -> PHP KcpWorker server
runGoClientToPhpServer(
    'Go client -> PHP server | IPv4 plain Frame 5x16KB',
    $interopBin, '127.0.0.1:0', '127.0.0.1', 'none', '', 0, 0, true, 16384, 5
);
runGoClientToPhpServer(
    'Go client -> PHP server | IPv4 AES-256-GCM + FEC(4,2) + OOB Frame 5x16KB',
    $interopBin, '127.0.0.1:0', '127.0.0.1', 'aes-gcm', $key32, 4, 2, true, 16384, 5, 'hello-go-to-php-oob'
);
runGoClientToPhpServer(
    'Go client -> PHP server | IPv4 AES-256-CFB + CRC32 + FEC(10,3) raw stream 5x12KB',
    $interopBin, '127.0.0.1:0', '127.0.0.1', 'aes-cfb', $key32, 10, 3, false, 12288, 5
);
runGoClientToPhpServer(
    'Go client -> PHP server | IPv6 wildcard [::] PKTINFO + AES-128-GCM + FEC(4,2) + OOB',
    $interopBin, '[::]:0', '::1', 'aes-gcm', $key16, 4, 2, true, 8192, 4, 'ipv6-wildcard-oob'
);

// Direction B: PHP AsyncKcpConnection client -> kcp-go server
runPhpClientToGoServer(
    'PHP client -> Go server | IPv4 AES-256-GCM + FEC(4,2) + OOB Frame 5x16KB',
    $interopBin, '127.0.0.1:0', 'aes-gcm', $key32, 4, 2, true, 16384, 5, 'hello-php-to-go-oob'
);
runPhpClientToGoServer(
    'PHP client -> Go server | IPv4 AES-128-CFB + CRC32 + FEC(4,2) raw stream 5x8KB',
    $interopBin, '127.0.0.1:0', 'aes-cfb', $key16, 4, 2, false, 8192, 5
);
runPhpClientToGoServer(
    'PHP client -> Go server | IPv6 [::1] SimpleXOR + FEC(3,1) Frame 4x8KB',
    $interopBin, '[::1]:0', 'xor', $xorKey, 3, 1, true, 8192, 4
);

echo "\nAll 7 bidirectional kcp-go interoperability tests passed!\n";
