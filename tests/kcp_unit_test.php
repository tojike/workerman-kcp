<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use Workerman\Events\Select;
use Workerman\Kcp\AsyncKcpConnection;
use Workerman\Kcp\KcpCodec;
use Workerman\Kcp\KcpConfig;
use Workerman\Kcp\KcpConnection;
use Workerman\Kcp\KcpCrypto;
use Workerman\Kcp\KcpFec;
use Workerman\Kcp\KcpScheduler;
use Workerman\Kcp\KcpSession;
use Workerman\Kcp\KcpState;
use Workerman\Kcp\KcpUdpSocket;
use Workerman\Kcp\KcpWorker;
use Workerman\Protocols\Frame;

$passed = 0;
function check(bool $cond, string $msg): void
{
    global $passed;
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    $passed++;
}

function test(string $name, callable $fn): void
{
    $fn();
    echo "[PASS] {$name}\n";
}

// ---------------------------------------------------------------------------
// 1. Golden Vectors (bit-for-bit against kcp-go)
// ---------------------------------------------------------------------------
test('Golden vectors: KCP segments, 7 crypto modes, 3 FEC configs, OOB', function (): void {
    $gv = json_decode((string)file_get_contents(__DIR__ . '/fixtures/golden_vectors.json'), true, 512, JSON_THROW_ON_ERROR);

    foreach ($gv['kcp_segments'] as $v) {
        $enc = KcpCodec::encodeSegment($v['conv'], $v['cmd'], $v['frg'], $v['wnd'], $v['ts'], $v['sn'], $v['una'], hex2bin($v['data_hex']));
        check(bin2hex($enc) === $v['wire_hex'], "KCP wire mismatch: {$v['name']}");
        $dec = KcpCodec::decodeSegments($enc, $v['conv']);
        check($dec['code'] === 0 && count($dec['segments']) === 1, "KCP decode failed: {$v['name']}");
        check($dec['segments'][0]['sn'] === $v['sn'] && bin2hex($dec['segments'][0]['data']) === $v['data_hex'], "KCP field mismatch: {$v['name']}");
    }

    // Invalid KCP packets
    check(KcpCodec::decodeSegments('short')['code'] === -1, 'Short packet rejected');
    $badConv = KcpCodec::encodeSegment(1, KcpCodec::CMD_PUSH, 0, 32, 0, 0, 0, 'x');
    check(KcpCodec::decodeSegments($badConv, 2)['code'] === -1, 'Conv mismatch rejected');
    $truncated = substr(KcpCodec::encodeSegment(1, KcpCodec::CMD_PUSH, 0, 32, 0, 0, 0, 'hello'), 0, 26);
    check(KcpCodec::decodeSegments($truncated, 1)['code'] === -2, 'Truncated payload rejected');
    $badCmd = KcpCodec::encodeSegment(1, 99, 0, 32, 0, 0, 0, '');
    check(KcpCodec::decodeSegments($badCmd, 1)['code'] === -3, 'Invalid cmd rejected');

    foreach ($gv['crypto'] as $v) {
        $c = KcpCrypto::create($v['mode'], hex2bin($v['key_hex']));
        $wire = $c->encrypt(hex2bin($v['plain_hex']), hex2bin($v['nonce_hex']));
        check(bin2hex($wire) === $v['wire_hex'], "Crypto encrypt mismatch: {$v['mode']}");
        check($c->decrypt($wire) === hex2bin($v['plain_hex']), "Crypto decrypt mismatch: {$v['mode']}");

        // Tamper + wrong key + truncated
        $tampered = $wire;
        $tampered[strlen($tampered) - 1] = chr(ord($tampered[strlen($tampered) - 1]) ^ 0x80);
        check($c->decrypt($tampered) === null, "Tamper not rejected: {$v['mode']}");
        check($c->decrypt(substr($wire, 0, 5)) === null, "Short wire not rejected: {$v['mode']}");
        $wrongKey = hex2bin($v['key_hex']);
        $wrongKey[0] = chr(ord($wrongKey[0]) ^ 0xFF);
        $cWrong = KcpCrypto::create($v['mode'], $wrongKey);
        check($cWrong->decrypt($wire) === null, "Wrong key not rejected: {$v['mode']}");
    }

    foreach ($gv['fec'] as $v) {
        $now = 1000;
        $enc = new KcpFec($v['data_shards'], $v['parity_shards'], static function () use (&$now): int {
            return $now++;
        });
        $dataOut = [];
        $parityOut = [];
        foreach ($v['payloads_hex'] as $pHex) {
            $res = $enc->encode(hex2bin($pHex));
            $dataOut[] = bin2hex($res['data']);
            foreach ($res['parity'] as $p) {
                $parityOut[] = bin2hex($p);
            }
        }
        check($dataOut === $v['data_pkts_hex'], "FEC data mismatch ({$v['data_shards']},{$v['parity_shards']})");
        check($parityOut === $v['parity_pkts_hex'], "FEC parity mismatch ({$v['data_shards']},{$v['parity_shards']})");

        // Recover parity_shards missing data packets
        $dec = new KcpFec($v['data_shards'], $v['parity_shards']);
        $recovered = [];
        for ($i = $v['parity_shards']; $i < $v['data_shards']; $i++) {
            $recovered = [...$recovered, ...$dec->decode(hex2bin($v['data_pkts_hex'][$i]))];
        }
        foreach ($v['parity_pkts_hex'] as $pHex) {
            $recovered = [...$recovered, ...$dec->decode(hex2bin($pHex))];
        }
        check(count($recovered) === $v['parity_shards'], 'FEC recovery count');
        for ($i = 0; $i < $v['parity_shards']; $i++) {
            check(bin2hex($recovered[$i]) === $v['payloads_hex'][$i], "FEC recovered payload {$i}");
        }
    }

    $oob = KcpFec::encodeOob($gv['oob']['conv'], hex2bin($gv['oob']['payload_hex']));
    check(bin2hex($oob) === $gv['oob']['packet_hex'], 'OOB golden vector');
});

// ---------------------------------------------------------------------------
// 2. KCP ARQ: loss, RTO, fast retransmit, reordering, duplicates, window probe
// ---------------------------------------------------------------------------
test('KCP ARQ: loss, RTO, fast retransmit, reorder, duplicates, stream mode', function (): void {
    $nowMs = 1000;
    $clock = static function () use (&$nowMs): int {
        return $nowMs;
    };

    $wireAtoB = [];
    $wireBtoA = [];
    $dropSeqOnce = [1 => true, 3 => true];

    $a = new KcpState(0xABCD, static function (string $pkt) use (&$wireAtoB): void {
        $wireAtoB[] = $pkt;
    }, $clock);
    $b = new KcpState(0xABCD, static function (string $pkt) use (&$wireBtoA): void {
        $wireBtoA[] = $pkt;
    }, $clock);

    $a->setNoDelay(1, 20, 2, 1);
    $b->setNoDelay(1, 20, 2, 1);
    $a->setWndSize(64, 64);
    $b->setWndSize(64, 64);
    $a->setMtu(120); // Force multi-segment fragmentation
    $b->setMtu(120);
    $a->setStreamMode(true);
    $b->setStreamMode(true);

    // Send 1500 bytes (> 15 segments at mtu=120)
    $payload = str_repeat('0123456789ABCDEF', 93) . 'END!';
    for ($off = 0; $off < strlen($payload); $off += $a->getMss()) {
        check($a->send(substr($payload, $off, $a->getMss())) === 0, 'KCP send chunk');
    }

    $received = '';
    $pktIdx = 0;
    for ($step = 0; $step < 200; $step++) {
        $a->flush(KcpState::FLUSH_FULL);
        $b->flush(KcpState::FLUSH_FULL);

        // Reverse order slightly & duplicate first packet & drop selected packets once
        $batch = $wireAtoB;
        $wireAtoB = [];
        if (count($batch) > 1) {
            $batch = array_reverse($batch);
        }
        foreach ($batch as $pkt) {
            $pktIdx++;
            if (isset($dropSeqOnce[$pktIdx])) {
                unset($dropSeqOnce[$pktIdx]);
                continue;
            }
            $b->input($pkt, KcpState::PACKET_REGULAR, false);
            if ($pktIdx === 2) {
                // Inject duplicate
                $b->input($pkt, KcpState::PACKET_REGULAR, false);
            }
        }

        $acks = $wireBtoA;
        $wireBtoA = [];
        foreach ($acks as $ack) {
            $a->input($ack, KcpState::PACKET_REGULAR, false);
        }

        while (($chunk = $b->recv()) !== null) {
            $received .= $chunk;
        }

        if ($received === $payload && $a->waitSnd() === 0) {
            break;
        }
        $nowMs += 20;
    }

    check($received === $payload, 'Stream reassembled completely after loss/reorder/dups');
    check($a->retransSegs > 0, 'Retransmissions occurred for dropped packets');
    check($b->repeatSegs > 0, 'Duplicate segment counted');
    check($a->isIdle(), 'Sender returns to idle once ACKed');
});

test('KCP ARQ: zero-window probe (WASK/WINS) and recovery', function (): void {
    $nowMs = 1000;
    $clock = static function () use (&$nowMs): int {
        return $nowMs;
    };

    $aOut = [];
    $bOut = [];
    $a = new KcpState(77, static function (string $pkt) use (&$aOut): void {
        $aOut[] = $pkt;
    }, $clock);
    $b = new KcpState(77, static function (string $pkt) use (&$bOut): void {
        $bOut[] = $pkt;
    }, $clock);

    $a->setWndSize(4, 4);
    $b->setWndSize(2, 2); // Tiny receive window so it fills up
    $a->setNoDelay(1, 20, 2, 1);
    $b->setNoDelay(1, 20, 2, 1);

    // Fill B's receive window without calling B->recv()
    for ($i = 0; $i < 4; $i++) {
        $a->send("msg-{$i}");
    }
    for ($step = 0; $step < 20; $step++) {
        $a->flush();
        foreach ($aOut as $p) {
            $b->input($p);
        }
        $aOut = [];
        $b->flush();
        foreach ($bOut as $p) {
            $a->input($p);
        }
        $bOut = [];
        $nowMs += 20;
    }

    check($a->getRmtWnd() === 0, 'Sender observes remote window == 0');
    check(!$a->isIdle(), 'Sender stays active while rmtWnd == 0 for probing');

    // Advance past IKCP_PROBE_INIT (500ms) -> A sends WASK
    $sawWask = false;
    for ($step = 0; $step < 40; $step++) {
        $nowMs += 30;
        $a->flush();
        foreach ($aOut as $p) {
            $segs = KcpCodec::decodeSegments($p, 77)['segments'];
            foreach ($segs as $s) {
                if ($s['cmd'] === KcpCodec::CMD_WASK) {
                    $sawWask = true;
                }
            }
            $b->input($p);
        }
        $aOut = [];
        $b->flush();
        foreach ($bOut as $p) {
            $a->input($p);
        }
        $bOut = [];
    }
    check($sawWask, 'Sender emitted WASK when remote window closed');

    // Drain B -> B sends WINS -> A finishes sending remaining messages
    $got = '';
    for ($step = 0; $step < 30; $step++) {
        while (($d = $b->recv()) !== null) {
            $got .= $d;
        }
        $b->flush();
        foreach ($bOut as $p) {
            $a->input($p);
        }
        $bOut = [];
        $a->flush();
        foreach ($aOut as $p) {
            $b->input($p);
        }
        $aOut = [];
        $nowMs += 20;
    }
    check($a->getRmtWnd() > 0, 'Remote window recovered via WINS');
    check($got === 'msg-0msg-1msg-2msg-3', 'All queued data delivered after window reopen');
});

test('KCP ARQ: 32-bit sequence wraparound & dead link', function (): void {
    check(KcpState::timeDiff(5, 0xFFFFFFFE) === 7, 'Wraparound positive diff');
    check(KcpState::timeDiff(0xFFFFFFFE, 5) === -7, 'Wraparound negative diff');

    $nowMs = 0;
    $clock = static function () use (&$nowMs): int {
        return $nowMs;
    };
    $a = new KcpState(5, static function (): void {}, $clock);
    $a->setDeadLink(3);
    $a->setNoDelay(1, 20, 2, 1);
    $a->send('hello');
    for ($i = 0; $i < 20 && !$a->isDeadLink(); $i++) {
        $a->flush();
        $nowMs += 500;
    }
    check($a->isDeadLink(), 'Dead link triggered after deadLink retransmissions');
});

// ---------------------------------------------------------------------------
// 3. FEC AutoTune, RTO parity skip, and old shard eviction
// ---------------------------------------------------------------------------
test('FEC: autoTune adapts (1,1) -> (4,2), RTO parity skip, duplicate & eviction', function (): void {
    $now = 1000;
    $clock = static function () use (&$now): int {
        return $now;
    };
    $enc = new KcpFec(4, 2, $clock);
    $dec = new KcpFec(1, 1); // Start with mismatched params

    // Send 3 full groups (4 data + 2 parity each) so decoder observes pulse widths
    for ($g = 0; $g < 3; $g++) {
        $groupData = [];
        $groupParity = [];
        for ($i = 0; $i < 4; $i++) {
            $now += 5;
            $res = $enc->encode("grp{$g}-pkt{$i}");
            $groupData[] = $res['data'];
            $groupParity = [...$groupParity, ...$res['parity']];
        }
        check(count($groupParity) === 2, 'Group emitted 2 parity shards');
        foreach ($groupData as $d) {
            $dec->decode($d);
        }
        foreach ($groupParity as $p) {
            $dec->decode($p);
        }
    }

    check($dec->getDataShards() === 4 && $dec->getParityShards() === 2, 'FEC decoder auto-tuned to (4,2)');

    // Now drop 2 data shards in group 3 and verify recovery after auto-tune
    $g3Data = [];
    $g3Parity = [];
    for ($i = 0; $i < 4; $i++) {
        $now += 5;
        $res = $enc->encode("recovered-{$i}");
        $g3Data[] = $res['data'];
        $g3Parity = [...$g3Parity, ...$res['parity']];
    }
    $rec = [];
    $rec = [...$rec, ...$dec->decode($g3Data[0])];
    $rec = [...$rec, ...$dec->decode($g3Data[0])]; // duplicate ignored
    $rec = [...$rec, ...$dec->decode($g3Data[3])];
    $rec = [...$rec, ...$dec->decode($g3Parity[0])];
    $rec = [...$rec, ...$dec->decode($g3Parity[1])];
    check($rec === ['recovered-1', 'recovered-2'], 'Recovered dropped shards after auto-tune');

    // Non-contiguous traffic (>= rtoMs gap) skips parity but advances seqid
    $now += 10;
    $enc->encode('a');
    $enc->encode('b');
    $enc->encode('c');
    $now += 600; // >= 500ms gap
    $res = $enc->encode('d');
    check($res['parity'] === [], 'Parity skipped on non-contiguous traffic');
    $nextPkt = $enc->encode('e')['data'];
    $nextSeq = unpack('V', $nextPkt)[1];
    check(($nextSeq % 6) === 0, 'Seqid advanced past skipped parity shards');
});

// ---------------------------------------------------------------------------
// 4. Session byte-stream framing, half-frame, multi-frame, backpressure, OOB
// ---------------------------------------------------------------------------
test('KcpSession: Frame half-packet, multi-frame, buffer cap, backpressure, OOB', function (): void {
    $nowSec = 100.0;
    $clockSec = static function () use (&$nowSec): float {
        return $nowSec;
    };
    $clockMs = static function () use (&$nowSec): int {
        return (int)($nowSec * 1000);
    };

    $cfg = (new KcpConfig())
        ->setFec(4, 2)
        ->setCrypto(KcpCrypto::MODE_AES_GCM, KcpCrypto::pbkdf2Key('p', 's', 1024, 32))
        ->setNoDelay(true, 10, 2, true)
        ->setBufferLimits(4096, 4096)
        ->setProtocol(Frame::class);

    $schedA = new KcpScheduler(null, 5.0, 64, $clockSec);
    $schedB = new KcpScheduler(null, 5.0, 64, $clockSec);

    $qAtoB = [];
    $qBtoA = [];
    $sessA = new KcpSession(999, $cfg, static function (string $w) use (&$qAtoB): void {
        $qAtoB[] = $w;
    }, $schedA, null, $clockMs);
    $sessB = new KcpSession(999, $cfg, static function (string $w) use (&$qBtoA): void {
        $qBtoA[] = $w;
    }, $schedB, null, $clockMs);

    $connA = new KcpConnection($sessA, '127.0.0.1:2000');
    $connB = new KcpConnection($sessB, '127.0.0.1:1000');
    $connA->protocol = Frame::class;
    $connB->protocol = Frame::class;

    $messagesB = [];
    $oobsB = [];
    $errorsB = [];
    $connB->onMessage = static function (KcpConnection $c, string $m) use (&$messagesB): void {
        $messagesB[] = $m;
    };
    $connB->onOob = static function (KcpConnection $c, string $o) use (&$oobsB): void {
        $oobsB[] = $o;
    };
    $connB->onError = static function (KcpConnection $c, int $code, string $msg) use (&$errorsB): void {
        $errorsB[] = $msg;
    };

    $pump = static function () use (&$qAtoB, &$qBtoA, $sessA, $sessB, $schedA, $schedB, &$nowSec): void {
        for ($i = 0; $i < 10; $i++) {
            while ($qAtoB !== []) {
                $p = array_shift($qAtoB);
                $sessB->inputRawDatagram($p, $nowSec);
            }
            while ($qBtoA !== []) {
                $p = array_shift($qBtoA);
                $sessA->inputRawDatagram($p, $nowSec);
            }
            $nowSec += 0.015;
            $schedA->tick($nowSec);
            $schedB->tick($nowSec);
        }
    };

    // Half-frame test: send first half of Frame-encoded payload raw
    $encoded = Frame::encode('hello-framed-world');
    $sessA->send(substr($encoded, 0, 7), true);
    $pump();
    check($messagesB === [], 'Half-frame does NOT trigger onMessage');
    check($sessB->getRecvBufferSize() === 7, 'Half-frame buffered');

    // Send rest + two more back-to-back frames
    $sessA->send(substr($encoded, 7) . Frame::encode('second') . Frame::encode('third'), true);
    $pump();
    check($messagesB === ['hello-framed-world', 'second', 'third'], 'Reassembled half-frame + multi-frames');

    // OOB test: bypasses stream AND updates lastActiveAt
    $nowSec += 3.0;
    $beforeActive = $sessB->getLastActiveAt();
    check($connA->sendOob('fast-ping'), 'sendOob succeeded');
    $pump();
    check($oobsB === ['fast-ping'], 'OOB delivered via onOob');
    check($messagesB === ['hello-framed-world', 'second', 'third'], 'OOB did NOT enter reliable stream');
    check($sessB->getLastActiveAt() > $beforeActive, 'OOB refreshed session lastActiveAt');

    // Backpressure test on send buffer cap (4096B)
    $bufferFullFired = false;
    $connA->onBufferFull = static function () use (&$bufferFullFired): void {
        $bufferFullFired = true;
    };
    $ok = $connA->send(str_repeat('X', 5000));
    check($ok === false && $bufferFullFired, 'Send buffer limit triggers backpressure and returns false');

    // Idle timeout sweep
    $closedB = false;
    $connB->onClose = static function () use (&$closedB): void {
        $closedB = true;
    };
    $nowSec += 10.0;
    $reaped = $schedB->sweepIdle($nowSec);
    check($reaped === 1 && $closedB && $sessB->isClosed(), 'Idle timeout closed and reaped session');
    check($connB->send('after-close') === false, 'No send after close');
});

// ---------------------------------------------------------------------------
// 5. Workerman KcpWorker + AsyncKcpConnection lifecycle, isolation, IPv6 PKTINFO
// ---------------------------------------------------------------------------
test('Workerman KcpWorker + AsyncKcpConnection: onConnect once, error isolation, conv reset, stop cleanup', function (): void {
    $loop = new Select();

    $worker = new KcpWorker('udp://127.0.0.1:0');
    $worker->kcp->setNoDelay(true, 10, 2, true)->setIdleTimeout(2.0);

    $connectCount = 0;
    $closeCount = 0;
    $errorMessages = [];
    $worker->onConnect = static function (KcpConnection $c) use (&$connectCount): void {
        $connectCount++;
    };
    $worker->onMessage = static function (KcpConnection $c, string $data): void {
        if ($data === 'THROW') {
            throw new RuntimeException('boom-in-handler');
        }
        $c->send('echo:' . $data);
    };
    $worker->onError = static function (KcpConnection $c, int $code, string $msg) use (&$errorMessages): void {
        $errorMessages[] = $msg;
    };
    $worker->onClose = static function (KcpConnection $c) use (&$closeCount): void {
        $closeCount++;
    };

    $worker->attachEventLoop($loop);
    $worker->listen(true);
    $boundAddr = $worker->getUdpSocket()->getLocalAddress();
    check($boundAddr !== '', 'KcpWorker bound ephemeral UDP port');

    $cliCfg = (new KcpConfig())->setNoDelay(true, 10, 2, true);
    $c1 = new AsyncKcpConnection("udp://{$boundAddr}", $cliCfg, 1001);
    $c2 = new AsyncKcpConnection("udp://{$boundAddr}", $cliCfg, 2002);

    $c1Replies = [];
    $c2Replies = [];
    $c1->onMessage = static function (KcpConnection $c, string $m) use (&$c1Replies, $loop): void {
        $c1Replies[] = $m;
    };
    $c2->onMessage = static function (KcpConnection $c, string $m) use (&$c2Replies, &$c1Replies, $loop): void {
        $c2Replies[] = $m;
        if (count($c1Replies) >= 2 && count($c2Replies) >= 2) {
            $loop->stop();
        }
    };

    $c1->connect($loop);
    $c2->connect($loop);
    $c1->send('THROW'); // Triggers exception on c1's server callback
    $c1->send('first');
    $c1->send('second');
    $c2->send('alpha');
    $c2->send('beta');

    $timeoutId = $loop->delay(3.0, static fn () => $loop->stop());
    $loop->run();
    $loop->offDelay($timeoutId);

    check($connectCount === 2, "onConnect fired exactly once per client (got {$connectCount})");
    check($errorMessages === ['boom-in-handler'], 'Exception routed to onError without crashing worker');
    check($c1Replies === ['echo:first', 'echo:second'], 'Client 1 survived its own handler exception');
    check($c2Replies === ['echo:alpha', 'echo:beta'], 'Client 2 completely isolated from Client 1 exception');

    // Stop worker -> all sessions closed & cleaned up
    $c1->close();
    $c2->close();
    $worker->stop(true);
    check($worker->getSessionCount() === 0 && count($worker->connections) === 0, 'Worker stop cleaned all sessions');
    check($closeCount === 2, "onClose fired for all server sessions on stop (got {$closeCount})");
    AsyncKcpConnection::resetSchedulers();
});

test('Workerman KcpWorker: conv mismatch reset rule (sn!=0 ignored, sn==0 replaces session)', function (): void {
    $loop = new Select();
    $worker = new KcpWorker('udp://127.0.0.1:0');
    $worker->kcp->setNoDelay(true, 10, 2, true);

    $connectConvs = [];
    $closedConvs = [];
    $worker->onConnect = static function (KcpConnection $c) use (&$connectConvs): void {
        $connectConvs[] = $c->getConv();
    };
    $worker->onClose = static function (KcpConnection $c) use (&$closedConvs): void {
        $closedConvs[] = $c->getConv();
    };
    $worker->attachEventLoop($loop);
    $worker->listen(true);
    $boundAddr = $worker->getUdpSocket()->getLocalAddress();

    $rawCli = stream_socket_client("udp://{$boundAddr}", $e1, $e2);
    stream_set_blocking($rawCli, false);

    // A trailing ACK after close must not allocate a new session, including with FEC.
    $ack = KcpCodec::encodeSegment(4444, KcpCodec::CMD_ACK, 0, 32, 1, 0, 0);
    stream_socket_sendto($rawCli, $ack);
    stream_socket_sendto($rawCli, (new KcpFec(4, 2))->encode($ack)['data']);

    // 1. Initial packet with conv=5555, sn=0
    stream_socket_sendto($rawCli, KcpCodec::encodeSegment(5555, KcpCodec::CMD_PUSH, 0, 32, 1, 0, 0, Frame::encode('hello-a')));
    $loop->delay(0.025, static function () use ($rawCli, $ack): void {
        stream_socket_sendto($rawCli, $ack);
    });
    // 2. Different conv=6666 with sn=5 -> must be ignored
    $loop->delay(0.05, static function () use ($rawCli): void {
        stream_socket_sendto($rawCli, KcpCodec::encodeSegment(6666, KcpCodec::CMD_PUSH, 0, 32, 2, 5, 0, Frame::encode('ignored')));
    });
    // 2b. OOB packet with mismatched conv=7777 -> must NOT reset established session!
    $loop->delay(0.075, static function () use ($rawCli): void {
        stream_socket_sendto($rawCli, KcpFec::encodeOob(7777, 'rogue-oob'));
    });
    // 3. Different conv=6666 with sn=0 -> must close 5555 and replace with 6666
    $loop->delay(0.10, static function () use ($rawCli): void {
        stream_socket_sendto($rawCli, KcpCodec::encodeSegment(6666, KcpCodec::CMD_PUSH, 0, 32, 3, 0, 0, Frame::encode('reset-ok')));
    });
    $loop->delay(0.18, static fn () => $loop->stop());
    $loop->run();

    check($connectConvs === [5555, 6666], 'Conv mismatch sn!=0 and mismatched OOB ignored; KCP sn==0 replaced session');
    check($closedConvs === [5555], 'Old session conv=5555 closed on reset');

    fclose($rawCli);
    $worker->stop(true);
    check($closedConvs === [5555, 6666], 'Replaced session closed on worker stop');
    AsyncKcpConnection::resetSchedulers();
});

test('Control segments, aggregated datagrams and stream batching', function (): void {
    $ack = KcpCodec::encodeSegment(42, KcpCodec::CMD_ACK, 0, 32, 1, 0, 0);
    $push = KcpCodec::encodeSegment(42, KcpCodec::CMD_PUSH, 0, 32, 1, 1, 0, 'abc');
    check(!KcpCodec::inspectPacket($ack)['canReset'], 'ACK sn=0 does not reset conv');
    check(!KcpCodec::canOpenSession($ack, 0, 42), 'No session from ACK');
    check(KcpCodec::canOpenSession($ack . $push, 0, 42), 'ACK + reordered PUSH accepted');
    check(!KcpCodec::canOpenSession(substr($push, 0, -1), 0, 42), 'Truncated PUSH rejected');
    $cfg = (new KcpConfig())->setMtu(128)->setWriteDelay(true);
    $session = new KcpSession(42, $cfg, static function (): void {});
    $payload = str_repeat('x', 40000);
    check($session->send($payload, true) === true, 'Stream spans more than 255 segments');
    check($session->getState()->getQueuedSendBytes() === strlen($payload), 'Single stream write queues every byte');
    $session->close();
});

test('P0/P1 guards: maxSessions cap, FEC completed-group guard, KcpScheduler heap cleanup', function (): void {
    // 1. maxSessions cap
    $loop = new Select();
    $worker = new KcpWorker('udp://127.0.0.1:0');
    $worker->kcp->setNoDelay(true, 10, 2, true)->setMaxSessions(1);
    $worker->attachEventLoop($loop);
    $worker->listen(true);
    $addr = $worker->getUdpSocket()->getLocalAddress();

    $s1 = stream_socket_client("udp://{$addr}", $e1, $e2);
    $s2 = stream_socket_client("udp://{$addr}", $e1, $e2);
    stream_socket_sendto($s1, KcpCodec::encodeSegment(101, KcpCodec::CMD_PUSH, 0, 32, 1, 0, 0, Frame::encode('a')));
    stream_socket_sendto($s2, KcpCodec::encodeSegment(202, KcpCodec::CMD_PUSH, 0, 32, 1, 0, 0, Frame::encode('b')));
    $loop->delay(0.08, static fn () => $loop->stop());
    $loop->run();
    check($worker->getSessionCount() === 1, 'maxSessions=1 capped session table to 1');
    fclose($s1);
    fclose($s2);
    $worker->stop(true);

    // 2. FEC completed group does not re-decode when parityShards >= dataShards
    $now = 1000;
    $enc = new KcpFec(2, 3, static function () use (&$now): int { return $now += 5; });
    $dec = new KcpFec(2, 3);
    $r1 = $enc->encode('pkt-a');
    $r2 = $enc->encode('pkt-b');
    check($dec->decode($r1['data']) === [], 'Data 0 queued');
    check($dec->decode($r2['data']) === [], 'Data 1 completes group without recovery');
    foreach ($r2['parity'] as $p) {
        check($dec->decode($p) === [], 'Trailing parity ignored on completed group');
    }

    // 2b. FEC recoveredCount vs recoveredLateCount (distinguish true loss vs jitter-delayed arrival)
    $now2 = 2000;
    $enc2 = new KcpFec(4, 2, static function () use (&$now2): int { return $now2 += 5; });
    $dec2 = new KcpFec(4, 2);
    $d0 = $enc2->encode('shard-0');
    $d1 = $enc2->encode('shard-1');
    $d2 = $enc2->encode('shard-2');
    $d3 = $enc2->encode('shard-3');
    // Deliver d0, d2, parity[0], parity[1] (missing d1 and d3) -> RS recovers both d1 and d3
    check($dec2->decode($d0['data']) === [], 'd0 buffered');
    check($dec2->decode($d2['data']) === [], 'd2 buffered');
    check($dec2->decode($d3['parity'][0]) === [], 'p0 buffered');
    $rec = $dec2->decode($d3['parity'][1]);
    check($rec === ['shard-1', 'shard-3'], 'RS recovers missing d1 and d3');
    check($dec2->recoveredCount === 2 && $dec2->recoveredLateCount === 0, 'Before late arrival: recovered=2, late=0');
    // Now d3 arrives late (jitter), while d1 was genuinely dropped
    check($dec2->decode($d3['data']) === [], 'Late d3 ignored after recovery');
    check($dec2->recoveredCount === 2 && $dec2->recoveredLateCount === 1, 'After late d3: recovered=2, late=1 (true loss=1)');
    // Duplicate of late d3 must not double-count recoveredLateCount
    check($dec2->decode($d3['data']) === [], 'Duplicate late d3 ignored');
    check($dec2->recoveredLateCount === 1, 'Duplicate late d3 does not increment recoveredLateCount');

    // 3. KcpState::send rejects >255 frags without mutating previous segment
    $st = new KcpState(1, static function (): void {});
    $st->setMtu(64); // mss=40
    $st->setStreamMode(true);
    check($st->send('abc') === 0, 'Initial small send');
    $bytesBefore = $st->getQueuedSendBytes();
    check($st->send(str_repeat('Z', 40 * 260)) === -2, 'Oversized send rejected');
    check($st->getQueuedSendBytes() === $bytesBefore, 'Failed send did not partially mutate previous segment');
});

test('IPv6 wildcard [::] PKTINFO source preservation + strictLocalAddress guard', function (): void {
    $loop = new Select();

    // Test IPv6 wildcard [::]:0 with IPV6_RECVPKTINFO / IPV6_PKTINFO
    $worker = new KcpWorker('udp://[::]:0');
    $worker->kcp->setNoDelay(true, 10, 2, true)->setFec(4, 2);
    $seenLocalIp = '';
    $seenIfIndex = -1;
    $worker->onConnect = static function (KcpConnection $c) use (&$seenLocalIp, &$seenIfIndex): void {
        $seenLocalIp = $c->getLocalIp();
        $seenIfIndex = $c->getLocalIfIndex();
    };
    $worker->onMessage = static function (KcpConnection $c, string $data): void {
        $c->send('v6:' . $data);
    };

    $worker->attachEventLoop($loop);
    $worker->listen(true);
    check($worker->getUdpSocket()->isIpv6(), 'Worker socket is IPv6');
    check($worker->getUdpSocket()->isWildcard(), 'Worker socket is wildcard');
    check($worker->getUdpSocket()->isPktInfoEnabled(), 'IPV6_RECVPKTINFO enabled on [::]');

    $port = $worker->getUdpSocket()->getLocalPort();
    $cliCfg = (new KcpConfig())->setNoDelay(true, 10, 2, true)->setFec(4, 2);
    $client = new AsyncKcpConnection("udp://[::1]:{$port}", $cliCfg, 6006);
    $reply = '';
    $client->onMessage = static function (KcpConnection $c, string $m) use (&$reply, $loop): void {
        $reply = $m;
        $loop->stop();
    };
    $client->connect($loop);
    $client->send('hello-ipv6');

    $timeoutId = $loop->delay(3.0, static fn () => $loop->stop());
    $loop->run();
    $loop->offDelay($timeoutId);

    check($reply === 'v6:hello-ipv6', 'IPv6 wildcard roundtrip succeeded');
    check($seenLocalIp === '::1', "Captured destination local IP ::1 (got {$seenLocalIp})");
    check($seenIfIndex > 0, "Captured ingress interface index (got {$seenIfIndex})");

    $client->close();
    $worker->stop(true);
    AsyncKcpConnection::resetSchedulers();

    // Verify Section 3.6 strictLocalAddress guard when IP_PKTINFO is unavailable (Windows)
    if (!defined('IP_PKTINFO')) {
        $threw = false;
        try {
            $w4 = new KcpWorker('udp://0.0.0.0:0');
            $w4->kcp->preserveLocalAddress = true;
            $w4->kcp->strictLocalAddress = true;
            $w4->listen(false);
            $w4->stop(true);
        } catch (RuntimeException $e) {
            $threw = str_contains($e->getMessage(), 'IP_PKTINFO');
        }
        check($threw, 'IPv4 wildcard without IP_PKTINFO fails loudly under strictLocalAddress=true');
    }
});

test('Socket buffers (SO_RCVBUF/SO_SNDBUF), DSCP, and Worker/Client KcpSnmp metrics', function (): void {
    // Config validation
    $cfgErr = false;
    try {
        (new KcpConfig())->setDscp(64);
    } catch (InvalidArgumentException) {
        $cfgErr = true;
    }
    check($cfgErr, 'KcpConfig::setDscp rejects values > 63');

    $loop = new Select();
    $key = KcpCrypto::pbkdf2Key('snmp-pass', 'snmp-salt', 1024, 32);

    $worker = new KcpWorker('udp://127.0.0.1:0');
    $worker->kcp
        ->setNoDelay(true, 10, 2, true)
        ->setFec(4, 2)
        ->setCrypto(KcpCrypto::MODE_AES_GCM, $key)
        ->setReadBuffer(262144)
        ->setWriteBuffer(262144)
        ->setDscp(46); // EF (Expedited Forwarding)

    $worker->onMessage = static function (KcpConnection $c, string $data): void {
        $c->send('ok:' . $data);
    };
    $worker->onOob = static function (KcpConnection $c, string $data): void {
        $c->sendOob('oob:' . $data);
    };

    $worker->attachEventLoop($loop);
    $worker->listen(true);

    $udp = $worker->getUdpSocket();
    check($udp->getReadBuffer() >= 262144, 'SO_RCVBUF applied (>= 262144, got ' . $udp->getReadBuffer() . ')');
    check($udp->getWriteBuffer() >= 262144, 'SO_SNDBUF applied (>= 262144, got ' . $udp->getWriteBuffer() . ')');
    check($udp->getDscp() === 46, 'IPv4 DSCP 46 applied (got ' . $udp->getDscp() . ')');

    $port = $udp->getLocalPort();

    // Send a forged/tampered UDP packet to verify inCsumErrors counter
    $badSock = stream_socket_client("udp://127.0.0.1:{$port}");
    fwrite($badSock, str_repeat("\xAB", 48));
    fclose($badSock);

    $cliCfg = (new KcpConfig())
        ->setNoDelay(true, 10, 2, true)
        ->setFec(4, 2)
        ->setCrypto(KcpCrypto::MODE_AES_GCM, $key)
        ->setReadBuffer(131072)
        ->setWriteBuffer(131072)
        ->setDscp(46);

    $client = new AsyncKcpConnection("udp://127.0.0.1:{$port}", $cliCfg, 7007);
    $gotMsg = '';
    $gotOob = '';
    $client->onMessage = static function (KcpConnection $c, string $m) use (&$gotMsg, &$gotOob, $loop): void {
        $gotMsg = $m;
        if ($gotOob !== '') {
            $loop->stop();
        }
    };
    $client->onOob = static function (KcpConnection $c, string $m) use (&$gotMsg, &$gotOob, $loop): void {
        $gotOob = $m;
        if ($gotMsg !== '') {
            $loop->stop();
        }
    };
    $client->connect($loop);
    $client->send('hello-snmp');
    $client->sendOob('ping-oob');

    $timeoutId = $loop->delay(3.0, static fn () => $loop->stop());
    $loop->run();
    $loop->offDelay($timeoutId);

    check($gotMsg === 'ok:hello-snmp', 'Encrypted message roundtrip succeeded for SNMP check');
    check($gotOob === 'oob:ping-oob', 'Encrypted OOB roundtrip succeeded for SNMP check');

    $srvSnap = $worker->getSnmpSnapshot();
    check($srvSnap['passiveOpens'] === 1, 'Server SNMP passiveOpens === 1');
    check($srvSnap['currEstab'] === 1, 'Server SNMP currEstab === 1 while open');
    check($srvSnap['maxConn'] === 1, 'Server SNMP maxConn === 1');
    check($srvSnap['inCsumErrors'] === 1, 'Server SNMP inCsumErrors === 1 after tampered UDP packet');
    check($srvSnap['inPkts'] >= 2 && $srvSnap['outPkts'] >= 2, 'Server SNMP inPkts/outPkts recorded');
    check($srvSnap['bytesReceived'] > 0 && $srvSnap['bytesSent'] > 0, 'Server SNMP wire bytes recorded');
    check($srvSnap['inSegs'] >= 1 && $srvSnap['outSegs'] >= 1, 'Server SNMP live KCP inSegs/outSegs aggregated');
    check($srvSnap['inBytes'] > 0 && $srvSnap['outBytes'] > 0, 'Server SNMP app inBytes/outBytes recorded');
    check($srvSnap['oobPackets'] === 2, 'Server SNMP oobPackets === 2 (1 recv + 1 send)');

    $cliSnap = $client->getSnmpSnapshot();
    check($cliSnap['activeOpens'] === 1 && $cliSnap['currEstab'] === 1, 'Client SNMP activeOpens/currEstab === 1');
    check($cliSnap['oobPackets'] === 2, 'Client SNMP oobPackets === 2');

    $savedInSegs = $srvSnap['inSegs'];
    $savedOutSegs = $srvSnap['outSegs'];

    // Close all sessions and verify closed-session metrics are folded and never lost
    $client->close();
    foreach ($worker->connections as $conn) {
        $conn->close();
    }

    $afterClose = $worker->getSnmpSnapshot();
    check($afterClose['currEstab'] === 0, 'Server SNMP currEstab drops to 0 after close');
    check($afterClose['maxConn'] === 1, 'Server SNMP maxConn retained after close');
    check($afterClose['inSegs'] === $savedInSegs, 'Server SNMP inSegs preserved after session close');
    check($afterClose['outSegs'] === $savedOutSegs, 'Server SNMP outSegs preserved after session close');

    $worker->resetSnmp();
    $afterReset = $worker->getSnmpSnapshot();
    check($afterReset['inPkts'] === 0 && $afterReset['inSegs'] === 0 && $afterReset['inCsumErrors'] === 0, 'resetSnmp clears cumulative counters');

    $worker->stop(true);
    AsyncKcpConnection::resetSchedulers();
});

echo "\nAll unit tests passed! ({$passed} assertions)\n";
