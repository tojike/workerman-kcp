<?php

declare(strict_types=1);

// Run inside the isolated test container. stdout contains one JSON object per trial.
function scenario(
    string $id, int $clients = 64, int $size = 256, int $cores = 1, int $hz = 0,
    string $netem = '', string $crypto = 'aes-gcm', int $ds = 4, int $ps = 2,
    int $nc = 1, int $ack = 1, int $seconds = 3
): array {
    return get_defined_vars();
}

$wan = 'delay 40ms 10ms distribution normal loss 3%';
$burst = 'delay 40ms 10ms distribution normal loss gemodel 1% 25% 100% 0%';
$cases = [
    scenario('base'),
    scenario('quad', 256, cores: 4),
    scenario('play', 512, hz: 30, seconds: 4),
    scenario('loss', hz: 30, netem: $wan, seconds: 5),
    scenario('solo', 1),
    scenario('c16', 16),
    scenario('c256', 256),
    scenario('tiny', size: 64),
    scenario('mtu', size: 1200),
    scenario('split', size: 2048),
    scenario('big', size: 4096),
    scenario('bulk', 16, 16384),
    scenario('plain', crypto: 'none', ds: 0, ps: 0),
    scenario('aes', ds: 0, ps: 0),
    scenario('fec', crypto: 'none'),
    scenario('fec103', ds: 10, ps: 3),
    scenario('defer', ack: 0),
    scenario('quadPlain', 256, cores: 4, crypto: 'none', ds: 0, ps: 0),
    scenario('quadSplit', 256, 2048, 4),
    scenario('quadBig', 256, 4096, 4),
    scenario('lobby', 128, hz: 30, seconds: 4),
    scenario('match', 1024, hz: 30, seconds: 4),
    scenario('stress', 2048, hz: 30, seconds: 4),
    scenario('fast', 1024, cores: 4, hz: 60, seconds: 4),
    scenario('idle', 2048, hz: -1),
    scenario('metro', hz: 30, netem: 'delay 20ms 5ms distribution normal loss 0.5%', seconds: 5),
    scenario('lossNoFec', hz: 30, netem: $wan, ds: 0, ps: 0, seconds: 5),
    scenario('heavy', hz: 30, netem: 'delay 60ms 15ms distribution normal loss 8%', seconds: 5),
    scenario('burst', hz: 30, netem: $burst, seconds: 5),
    scenario('burstBig', size: 2048, hz: 30, netem: $burst, seconds: 5),
    scenario('reno', hz: 30, netem: $wan, nc: 0, seconds: 5),
    scenario('edge', size: 1336),
    scenario('edgePlus', size: 1337),
    scenario('quadStress', 2048, cores: 4, hz: 30, seconds: 4),
    scenario('long', seconds: 10),
    scenario('quadProc', 256, cores: 4) + ['goProcesses' => 4],
    scenario('plainProc', 256, cores: 4, crypto: 'none', ds: 0, ps: 0) + ['goProcesses' => 4],
];

function trial(array $case, string $impl, int $round): array
{
    extract($case, EXTR_SKIP);
    $processes = $impl === 'go' ? ($case['goProcesses'] ?? 1) : 1;
    $listeners = intdiv($cores, $processes);
    $set = $cores === 1 ? '0' : '0-' . ($cores - 1);
    $params = ["-crypto=$crypto", "-ds=$ds", "-ps=$ps", "-nc=$nc", "-ack=$ack"];
    $env = [
        'GOMAXPROCS' => $listeners, 'LISTEN' => 'udp://127.0.0.1:9000', 'WORKERS' => $cores,
        'ECHO_MODE' => 'echo', 'STATS_INTERVAL' => 0, 'READ_BUF' => 4194304, 'WRITE_BUF' => 4194304,
        'CRYPTO' => $crypto, 'FEC_DS' => $ds, 'FEC_PS' => $ps, 'ACK_NODELAY' => $ack, 'NC' => $nc,
        'NODELAY' => 1, 'INTERVAL' => 20, 'RESEND' => 2, 'MTU' => 1400,
        'SND_WND' => 256, 'RCV_WND' => 256, 'REUSE_PORT' => 1, 'FRAMED' => 1,
    ];
    $cmd = $impl === 'php'
        ? ['php', '-d', 'memory_limit=512M', '/app/docker/server.php', 'start']
        : ['/tmp/duel', '-server', "-sockets=$listeners", ...$params];

    $log = '/tmp/server.log';
    $servers = [];
    $ids = [];
    file_put_contents($log, '');
    try {
        for ($j = 0; $j < $processes; $j++) {
            $proc = proc_open(
                ['taskset', '-c', $set, ...$cmd],
                [1 => ['file', $log, 'a'], 2 => ['redirect', 1]],
                $pipes, null, $env + getenv()
            );
            if (!$proc) {
                throw new RuntimeException('Failed to launch server');
            }
            $servers[] = $proc;
            $ids[] = proc_get_status($proc)['pid'];
        }
        for ($i = 0; $i < 250; $i++) {
            usleep(20000);
            if (substr_count(file_get_contents($log), 'ready listen=') === $cores) {
                break;
            }
            foreach ($servers as $proc) {
                if (!proc_get_status($proc)['running']) {
                    break 2;
                }
            }
        }
        $ready = file_get_contents($log);
        if (substr_count($ready, 'ready listen=') !== $cores) {
            throw new RuntimeException("Server not ready\n" . $ready);
        }
        $pids = implode(' ', $ids);
        if ($impl === 'php') {
            $pid = $ids[0];
            $children = trim(file_get_contents("/proc/$pid/task/$pid/children"));
            if (count(explode(' ', $children)) !== $cores ||
                substr_count($ready, 'loop=Workerman\\Events\\Event ') !== $cores) {
                throw new RuntimeException("Expected $cores event workers\n" . $ready);
            }
            $pids .= ' ' . $children;
        }

        $client = proc_open(
            ['taskset', '-c', '4-13', '/tmp/duel', ...$params, "-clients=$clients", "-size=$size",
                "-hz=$hz", "-seconds=$seconds", "-netem=$netem", "-pids=$pids",
                '-ticks=' . trim(shell_exec('getconf CLK_TCK'))],
            [1 => ['pipe', 'w'], 2 => STDERR], $pipes, null, ['GOMAXPROCS' => '10'] + getenv()
        );
        if (!$client) {
            throw new RuntimeException('Failed to launch client');
        }
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($client) !== 0 || file_get_contents($log) !== $ready) {
            throw new RuntimeException(file_get_contents($log));
        }
        $sample = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        return compact('round', 'impl', 'case') + ['at' => gmdate('c')] + $sample;
    } finally {
        foreach ($servers as $proc) {
            proc_terminate($proc, SIGINT);
        }
        foreach ($servers as $proc) {
            proc_close($proc);
        }
    }
}

if (!extension_loaded('event') || !function_exists('opcache_get_status') ||
    !(opcache_get_status(false)['jit']['on'] ?? false) || ini_get('opcache.jit') !== 'tracing') {
    throw new RuntimeException('Expected ext-event and PHP CLI OPcache tracing JIT');
}
$filter = array_filter(explode(',', getenv('ONLY') ?: ''));
$unknown = array_diff($filter, array_column($cases, 'id'));
if ($unknown) {
    throw new InvalidArgumentException('Unknown scenarios: ' . implode(',', $unknown));
}
foreach ($cases as $i => $case) {
    if ($filter && !in_array($case['id'], $filter, true)) {
        continue;
    }
    for ($round = 1; $round <= (int)(getenv('ROUNDS') ?: 3); $round++) {
        foreach (($round + $i) % 2 ? ['php', 'go'] : ['go', 'php'] as $impl) {
            $row = trial($case, $impl, $round);
            echo json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
            fprintf(STDERR, "%s #%d %s %.0f qps p99=%.3f cpu=%.1f lag=%.2f received=%d/%d\n",
                $case['id'], $round, $impl, $row['qps'], $row['p99'],
                $row['serverCPU'], $row['lag99'], $row['received'], $row['sent']);
        }
    }
}
