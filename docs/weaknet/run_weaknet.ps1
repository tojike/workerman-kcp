param(
    [ValidateSet('all', 'setup', 'core', 'burst', 'large', 'blackout', 'congestion', 'kcpgo', 'tcp', 'cleanup')]
    [string]$Section = 'all',
    [int]$Repeats = 3,
    [switch]$Resume
)

$ErrorActionPreference = 'Stop'

$ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$RepoRoot = (Resolve-Path (Join-Path $ScriptDir '..\..')).Path
$OutJson = Join-Path $ScriptDir 'results.json'

function Ensure-Testbed {
    $prevEap = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    $srvRunning = (docker inspect -f '{{.State.Running}}' kcp-weaknet-server 2>$null)
    $cliRunning = (docker inspect -f '{{.State.Running}}' kcp-weaknet-client 2>$null)
    $ErrorActionPreference = $prevEap
    if ($srvRunning -eq 'true' -and $cliRunning -eq 'true') {
        return
    }
    Write-Host "[setup] Creating Docker weak-network testbed..."
    $ErrorActionPreference = 'Continue'
    docker rm -f kcp-weaknet-server kcp-weaknet-client 2>$null | Out-Null
    docker network rm kcp-weaknet 2>$null | Out-Null
    $ErrorActionPreference = $prevEap
    docker network create kcp-weaknet | Out-Null

    docker run -d --init --name kcp-weaknet-server --network kcp-weaknet --cap-add=NET_ADMIN --ulimit nofile=65536:65536 `
        -v "${RepoRoot}\src:/app/src:ro" `
        -v "${RepoRoot}\docker\server.php:/app/docker/server.php:ro" `
        -v "${RepoRoot}\docs\weaknet:/app/docs/weaknet:ro" `
        docker-kcp-server:latest sleep infinity | Out-Null

    docker run -d --init --name kcp-weaknet-client --network kcp-weaknet --cap-add=NET_ADMIN --ulimit nofile=65536:65536 `
        -v "${RepoRoot}\ts-kcp-bench:/bench:ro" `
        -v "${RepoRoot}\docs\weaknet:/weaknet:ro" `
        -v "${RepoRoot}\tests\interop:/interop:ro" `
        -w /bench node:24-bookworm-slim sleep infinity | Out-Null

    docker exec kcp-weaknet-server sh -c "apt-get update -qq && apt-get install -y -qq iproute2 >/dev/null" | Out-Null
    docker exec kcp-weaknet-client sh -c "apt-get update -qq && apt-get install -y -qq iproute2 >/dev/null" | Out-Null
    Write-Host "[setup] Testbed ready."
}

function Cleanup-Testbed {
    docker rm -f kcp-weaknet-server kcp-weaknet-client 2>$null | Out-Null
    docker network rm kcp-weaknet 2>$null | Out-Null
    Write-Host "[cleanup] Removed weak-network containers and network."
}

if ($Section -eq 'cleanup') { Cleanup-Testbed; exit 0 }
Ensure-Testbed
if ($Section -eq 'setup') { exit 0 }

$ServerIp = (docker inspect -f '{{range.NetworkSettings.Networks}}{{.IPAddress}}{{end}}' kcp-weaknet-server).Trim()
Write-Host "Server IP: $ServerIp"

# Load existing results so sections can be run incrementally
$Store = [ordered]@{
    meta = [ordered]@{
        generatedAt = (Get-Date).ToString('o')
        repeats = $Repeats
        serverImage = 'docker-kcp-server:latest (PHP 8.3 Tracing JIT + ext-event + 4 Workers)'
        fixedStack = 'AES-256-GCM + Frame + MTU=1400 + ackNoDelay=1 + sndWnd/rcvWnd=256 + 4MB UDP Buf'
    }
    core = @()
    burst = @()
    large = @()
    blackout = @()
    congestion = @()
    kcpgo = @()
    tcp = @()
}
if (Test-Path $OutJson) {
    $prev = Get-Content -Path $OutJson -Raw | ConvertFrom-Json
    foreach ($k in @('core', 'burst', 'large', 'blackout', 'congestion', 'kcpgo', 'tcp')) {
        if ($null -ne $prev.$k) { $Store[$k] = @($prev.$k) }
    }
}

function Save-Store {
    $Store.meta.generatedAt = (Get-Date).ToString('o')
    $Store | ConvertTo-Json -Depth 6 | Set-Content -Path $OutJson -Encoding UTF8
}

$NetProfiles = @{
    N0 = @{ id = 'N0'; label = 'LAN baseline (~1ms / 0%)'; tc = '' }
    N1 = @{ id = 'N1'; label = '4G / Metro (~40ms / ~1% random)'; tc = 'limit 10000 delay 20ms 5ms distribution normal loss 0.5%' }
    N2 = @{ id = 'N2'; label = 'Cross-region / Jitter (~100ms / ~5% random)'; tc = 'limit 10000 delay 50ms 10ms distribution normal loss 2.5%' }
    N3 = @{ id = 'N3'; label = 'High Loss / Short Burst (~120ms / ~10%, r=75% avg 1.33 pkts)'; tc = 'limit 10000 delay 60ms 15ms distribution normal loss gemodel 3.95% 75%' }
    N4 = @{ id = 'N4'; label = 'Extreme + Reorder (~160ms / ~19%, r=75% + 5% reorder)'; tc = 'limit 10000 delay 80ms 20ms distribution normal loss gemodel 8.33% 75% reorder 5% 50%' }
    B1 = @{ id = 'B1'; label = 'True Burst 10% (~120ms / ~10%, r=25% avg 4.0 pkts)'; tc = 'limit 10000 delay 60ms 15ms distribution normal loss gemodel 1.32% 25%' }
    B2 = @{ id = 'B2'; label = 'True Burst 19% (~160ms / ~19%, r=25% avg 4.0 pkts)'; tc = 'limit 10000 delay 80ms 20ms distribution normal loss gemodel 2.78% 25%' }
}

function Set-Netem([string]$tcArgs, [string]$tbfArgs = '') {
    foreach ($ctr in @('kcp-weaknet-server', 'kcp-weaknet-client')) {
        docker exec $ctr sh -c "tc qdisc del dev eth0 root 2>/dev/null || true" | Out-Null
        if (-not [string]::IsNullOrWhiteSpace($tbfArgs)) {
            docker exec $ctr sh -c "tc qdisc add dev eth0 root handle 1: tbf $tbfArgs && tc qdisc add dev eth0 parent 1:1 handle 10: netem $tcArgs" | Out-Null
            if ($LASTEXITCODE -ne 0) { throw "Failed tc tbf+netem on $ctr" }
        } elseif (-not [string]::IsNullOrWhiteSpace($tcArgs)) {
            docker exec $ctr sh -c "tc qdisc add dev eth0 root netem $tcArgs" | Out-Null
            if ($LASTEXITCODE -ne 0) { throw "Failed tc netem on $ctr with: $tcArgs" }
        }
    }
}

function Get-TcDropStats([string]$ctr) {
    $out = (docker exec $ctr sh -c "tc -s qdisc show dev eth0" 2>&1) -join "`n"
    # Match netem qdisc specifically when chained under tbf
    $matches = [regex]::Matches($out, 'qdisc netem[^\n]*\n\s+Sent \d+ bytes (\d+) pkt \(dropped (\d+),')
    if ($matches.Count -gt 0) {
        $m = $matches[0]
        $sent = [long]$m.Groups[1].Value
        $drop = [long]$m.Groups[2].Value
        $tot = $sent + $drop
        $pct = if ($tot -gt 0) { [math]::Round(($drop * 100.0) / $tot, 2) } else { 0.0 }
        return @{ sent = $sent; dropped = $drop; lossPct = $pct }
    }
    return @{ sent = 0L; dropped = 0L; lossPct = 0.0 }
}

function Stop-AllPhpServers {
    docker exec kcp-weaknet-server sh -c 'for p in /proc/[0-9]*; do if [ -r $p/comm ] && grep -qx php $p/comm; then kill -9 ${p#/proc/} 2>/dev/null || true; fi; done; rm -f /tmp/server.log /tmp/tcp_server.log /tmp/workerman_tcp_baseline.pid /tmp/workerman_tcp_baseline.log /app/docker/workerman.server.php.pid' | Out-Null
    Start-Sleep -Milliseconds 250
}

function Start-KcpServer([int]$ds, [int]$ps, [int]$nc = 1, [int]$idleTimeout = 30) {
    Stop-AllPhpServers
    $cmd = "LISTEN='udp://[::]:9000' WORKERS=4 REUSE_PORT=1 STRICT_LOCAL_ADDR=1 CRYPTO=aes-gcm CRYPTO_PASS=demo-pass CRYPTO_SALT=demo-salt CRYPTO_KEY_LEN=32 FEC_DS=$ds FEC_PS=$ps MTU=1400 NODELAY=1 INTERVAL=20 RESEND=2 NC=$nc ACK_NODELAY=1 SND_WND=256 RCV_WND=256 IDLE_TIMEOUT=$idleTimeout READ_BUF=4194304 WRITE_BUF=4194304 DSCP=0 FRAMED=1 ECHO_MODE=pid-echo STATS_INTERVAL=2 nohup php /app/docker/server.php start >/tmp/server.log 2>&1 &"
    docker exec kcp-weaknet-server sh -c $cmd | Out-Null
    for ($i = 0; $i -lt 30; $i++) {
        Start-Sleep -Milliseconds 150
        $rawReady = docker exec kcp-weaknet-server sh -c "if [ -f /tmp/server.log ]; then grep -c 'ready listen=' /tmp/server.log || true; else echo 0; fi"
        if ([int](($rawReady | Select-Object -First 1).ToString().Trim()) -ge 4) { return }
    }
    throw "KCP server failed to start:`n$(docker exec kcp-weaknet-server cat /tmp/server.log)"
}

function Start-TcpServer {
    Stop-AllPhpServers
    docker exec kcp-weaknet-server sh -c "nohup php /app/docs/weaknet/tcp_echo_server.php start >/tmp/tcp_server.log 2>&1 &" | Out-Null
    for ($i = 0; $i -lt 30; $i++) {
        Start-Sleep -Milliseconds 150
        $rawReady = docker exec kcp-weaknet-server sh -c "if [ -f /tmp/tcp_server.log ]; then grep -c 'ready listen=' /tmp/tcp_server.log || true; else echo 0; fi"
        if ([int](($rawReady | Select-Object -First 1).ToString().Trim()) -ge 4) { return }
    }
    throw "TCP server failed to start:`n$(docker exec kcp-weaknet-server cat /tmp/tcp_server.log)"
}

function Parse-ServerSnmp([string]$srvLog, [double]$elapsedSec) {
    $workerStats = @{}
    $maxJitter = 0.0
    foreach ($line in ($srvLog -split "`n")) {
        if ($line -match '\[stats worker#(\d+) pid=\d+\].*pkts=(\d+)/(\d+)\s+retrans=(\d+)\(lost=(\d+),fast=(\d+),early=(\d+)\)\s+repeat=(\d+)\s+fecRec=(\d+)\(late=(\d+)\)\s+csumErr=(\d+)\s+oob=\d+\s+maxJitter=([\d.]+)ms\s+cpu=([\d.]+)%\s+cpuSec=([\d.]+)') {
            $wid = [int]$Matches[1]
            $workerStats[$wid] = @{
                inPkts = [long]$Matches[2]
                outPkts = [long]$Matches[3]
                retrans = [long]$Matches[4]
                lost = [long]$Matches[5]
                fast = [long]$Matches[6]
                early = [long]$Matches[7]
                repeat = [long]$Matches[8]
                fecRec = [long]$Matches[9]
                fecLate = [long]$Matches[10]
                csumErr = [long]$Matches[11]
                cpuSec = [double]$Matches[14]
            }
            $j = [double]$Matches[12]
            if ($j -gt $maxJitter) { $maxJitter = $j }
        }
    }
    $tot = @{
        inPkts = 0L; outPkts = 0L; retrans = 0L; lost = 0L; fast = 0L; early = 0L; repeat = 0L
        fecRec = 0L; fecLate = 0L; fecLoss = 0L; csumErr = 0L; cpuSec = 0.0
        maxJitter = $maxJitter; workersSeen = $workerStats.Count
    }
    foreach ($ws in $workerStats.Values) {
        $tot.inPkts += $ws.inPkts
        $tot.outPkts += $ws.outPkts
        $tot.retrans += $ws.retrans
        $tot.lost += $ws.lost
        $tot.fast += $ws.fast
        $tot.early += $ws.early
        $tot.repeat += $ws.repeat
        $tot.fecRec += $ws.fecRec
        $tot.fecLate += $ws.fecLate
        $tot.csumErr += $ws.csumErr
        $tot.cpuSec += $ws.cpuSec
    }
    $tot.fecLoss = $tot.fecRec - $tot.fecLate
    $tot.cpuPctTotal = if ($elapsedSec -gt 0) { [math]::Round(($tot.cpuSec / $elapsedSec) * 100.0, 1) } else { 0.0 }
    $tot.cpuPctPerWorker = if ($workerStats.Count -gt 0) { [math]::Round($tot.cpuPctTotal / $workerStats.Count, 1) } else { 0.0 }
    return $tot
}

function Run-TsKcpCase([string]$group, [hashtable]$net, [int]$ds, [int]$ps, [int]$size, [int]$clients, [int]$rate, [int]$dur, [int]$nc = 1, [string]$tbf = '', [int]$rep = 1) {
    Set-Netem $net.tc $tbf
    Start-KcpServer $ds $ps $nc
    $ncFlag = if ($nc -eq 1) { 'true' } else { 'false' }
    $timeoutSec = $dur + 15
    $cliCmd = "timeout $timeoutSec node src/cli.ts --target ${ServerIp}:9000 --clients $clients --mode rate --rate $rate --duration $dur --size $size --crypto aes-gcm --key-len 32 --fec ${ds}:${ps} --oob-ratio 0 --framed true --mtu 1400 --interval 20 --ramp-up 500 --nc $ncFlag"
    $cliOut = (docker exec kcp-weaknet-client sh -c $cliCmd 2>&1) -join "`n"
    Start-Sleep -Milliseconds 2400
    $srvLog = (docker exec kcp-weaknet-server cat /tmp/server.log 2>&1) -join "`n"
    $tcCli = Get-TcDropStats 'kcp-weaknet-client'
    $tcSrv = Get-TcDropStats 'kcp-weaknet-server'

    $elapsed = [double]$dur; $sent = 0; $recv = 0; $inflight = 0; $errors = 0; $seqErr = 0; $payloadErr = 0
    $qps = 0.0; $txMbps = 0.0; $rxMbps = 0.0
    $rttMin = 0.0; $rttP50 = 0.0; $rttP95 = 0.0; $rttP99 = 0.0; $rttMax = 0.0

    if ($cliOut -match 'Elapsed:\s+([\d.]+)s') { $elapsed = [double]$Matches[1] }
    if ($cliOut -match 'Messages:\s+sent=(\d+)\s+recv=(\d+)\s+inflight=(\d+)\s+errors=(\d+)\s+seqErr=(\d+)\s+payloadErr=(\d+)') {
        $sent = [int]$Matches[1]; $recv = [int]$Matches[2]; $inflight = [int]$Matches[3]
        $errors = [int]$Matches[4]; $seqErr = [int]$Matches[5]; $payloadErr = [int]$Matches[6]
    }
    if ($cliOut -match 'Throughput:\s+avgQPS=([\d.]+)\s+tx=([\d.]+)\s+MB/s\s+rx=([\d.]+)\s+MB/s') {
        $qps = [double]$Matches[1]; $txMbps = [double]$Matches[2]; $rxMbps = [double]$Matches[3]
    }
    if ($cliOut -match 'RTT \(ms\):\s+min=([\d.]+)\s+p50=([\d.]+)\s+p95=([\d.]+)\s+p99=([\d.]+)\s+max=([\d.]+)') {
        $rttMin = [double]$Matches[1]; $rttP50 = [double]$Matches[2]; $rttP95 = [double]$Matches[3]
        $rttP99 = [double]$Matches[4]; $rttMax = [double]$Matches[5]
    }
    $snmp = Parse-ServerSnmp $srvLog $elapsed

    $rec = [ordered]@{
        group = $group; rep = $rep; size = $size; clients = $clients; rate = $rate; duration = $dur
        netId = $net.id; tc = $net.tc; tbf = $tbf; fec = "${ds}:${ps}"; nc = $nc
        elapsed = $elapsed; sent = $sent; recv = $recv; inflight = $inflight
        errors = $errors; seqErr = $seqErr; payloadErr = $payloadErr
        qps = $qps; txMbps = $txMbps; rxMbps = $rxMbps; biUdpMbps = [math]::Round($txMbps + $rxMbps, 2)
        rttMin = $rttMin; rttP50 = $rttP50; rttP95 = $rttP95; rttP99 = $rttP99; rttMax = $rttMax
        tcCliDropped = $tcCli.dropped; tcCliLossPct = $tcCli.lossPct
        tcSrvDropped = $tcSrv.dropped; tcSrvLossPct = $tcSrv.lossPct
        srvInPkts = $snmp.inPkts; srvOutPkts = $snmp.outPkts
        srvRetrans = $snmp.retrans; srvLost = $snmp.lost; srvFast = $snmp.fast; srvEarly = $snmp.early; srvRepeat = $snmp.repeat
        srvFecRec = $snmp.fecRec; srvFecLoss = $snmp.fecLoss; srvFecLate = $snmp.fecLate
        srvCsumErr = $snmp.csumErr; srvMaxJitter = $snmp.maxJitter
        srvCpuPctTotal = $snmp.cpuPctTotal; srvCpuPctPerWorker = $snmp.cpuPctPerWorker
    }
    Write-Host ("  [{0} r{1}] {2}B {3} FEC({4}) NC={5} | QPS={6} err={7}/{8}/{9} | RTT={10}/{11}/{12}ms | UDP={13}MB/s | tcDrop={14}({15}%)/{16}({17}%) | retrans={18}(L{19}/F{20}/E{21}) fec={22}(loss={23},late={24}) cpu={25}%/4w" -f `
        $group, $rep, $size, $net.id, $rec.fec, $nc, $qps, $errors, $seqErr, $payloadErr, `
        $rttP50, $rttP95, $rttP99, $rec.biUdpMbps, $tcCli.dropped, $tcCli.lossPct, $tcSrv.dropped, $tcSrv.lossPct, `
        $snmp.retrans, $snmp.lost, $snmp.fast, $snmp.early, $snmp.fecRec, $snmp.fecLoss, $snmp.fecLate, $snmp.cpuPctTotal)
    return $rec
}

# --- SECTION: CORE (256B, N0..N4 x FEC 0:0, 4:2, 10:3 x Repeats) ---
if ($Section -in @('all', 'core')) {
    Write-Host "`n=== SECTION: core (256B, N0..N4, $Repeats repeats) ==="
    $Store.core = @()
    foreach ($netId in @('N0', 'N1', 'N2', 'N3', 'N4')) {
        $net = $NetProfiles[$netId]
        $dur = if ($netId -eq 'N0') { 5 } else { 10 }
        foreach ($fec in @(@(0,0), @(4,2), @(10,3))) {
            for ($r = 1; $r -le $Repeats; $r++) {
                $Store.core += (Run-TsKcpCase 'core' $net $fec[0] $fec[1] 256 32 30 $dur 1 '' $r)
                Save-Store
            }
        }
    }
}

# --- SECTION: BURST (256B, True 4-pkt Burst B1/B2 x FEC 0:0, 4:2, 10:3 x Repeats) ---
if ($Section -in @('all', 'burst')) {
    Write-Host "`n=== SECTION: burst (256B, B1/B2 r=25% mean burst 4 pkts, $Repeats repeats) ==="
    $Store.burst = @()
    foreach ($netId in @('B1', 'B2')) {
        $net = $NetProfiles[$netId]
        foreach ($fec in @(@(0,0), @(4,2), @(10,3))) {
            for ($r = 1; $r -le $Repeats; $r++) {
                $Store.burst += (Run-TsKcpCase 'burst' $net $fec[0] $fec[1] 256 32 30 10 1 '' $r)
                Save-Store
            }
        }
    }
}

# --- SECTION: LARGE (2048B, N0/N2/N3/B1 x FEC 0:0, 4:2, 10:3 x Repeats) ---
if ($Section -in @('all', 'large')) {
    Write-Host "`n=== SECTION: large (2048B, N0/N2/N3/B1, $Repeats repeats) ==="
    if (-not $Resume) { $Store.large = @() }
    foreach ($netId in @('N0', 'N2', 'N3', 'B1')) {
        $net = $NetProfiles[$netId]
        $dur = if ($netId -eq 'N0') { 5 } else { 10 }
        foreach ($fec in @(@(0,0), @(4,2), @(10,3))) {
            $fecStr = "$($fec[0]):$($fec[1])"
            for ($r = 1; $r -le $Repeats; $r++) {
                if ($Resume -and ($Store.large | Where-Object { $_.netId -eq $netId -and $_.fec -eq $fecStr -and $_.rep -eq $r })) {
                    continue
                }
                $Store.large += (Run-TsKcpCase 'large' $net $fec[0] $fec[1] 2048 32 30 $dur 1 '' $r)
                Save-Store
            }
        }
    }
}

# --- SECTION: BLACKOUT (200ms, 1000ms, 5000ms, 10000ms total 100% outage) ---
if ($Section -in @('all', 'blackout')) {
    Write-Host "`n=== SECTION: blackout (200ms / 1s / 5s / 10s complete outage) ==="
    $Store.blackout = @()
    $baseTc = $NetProfiles['N1'].tc
    foreach ($bMs in @(200, 1000, 5000, 10000)) {
        Set-Netem $baseTc
        Start-KcpServer 4 2 1 30
        $job = Start-Job -ScriptBlock {
            param($ip, $b)
            docker exec kcp-weaknet-client node /weaknet/blackout_client.ts --host $ip --port 9000 --clients 8 --fec 4:2 --pre-sec 3 --blackout-ms $b --post-sec 6
        } -ArgumentList $ServerIp, $bMs
        Start-Sleep -Milliseconds 3000
        # Inject 100% packet drop on both ends
        Set-Netem 'limit 10000 loss 100%'
        Start-Sleep -Milliseconds $bMs
        # Restore base N1 network
        Set-Netem $baseTc
        $rawOut = (Receive-Job -Job $job -Wait) -join "`n"
        Remove-Job -Job $job
        $parsed = $rawOut.Trim() | ConvertFrom-Json
        $Store.blackout += $parsed
        Save-Store
        Write-Host ("  [blackout {0}ms] survived={1}/{2} dead={3} recP50={4}ms recMax={5}ms err={6}/{7}/{8}" -f `
            $bMs, $parsed.survived, $parsed.clients, $parsed.deadClients, $parsed.recoveryP50Ms, $parsed.recoveryMaxMs, $parsed.errors, $parsed.seqErr, $parsed.payloadErr)
    }
}

# --- SECTION: CONGESTION (NC=0 Reno vs NC=1 under N2 & TBF 4Mbps bottleneck + 2.5% loss) ---
if ($Section -in @('all', 'congestion')) {
    Write-Host "`n=== SECTION: congestion (NC=0 Reno vs NC=1 under N2 and 4Mbps TBF + 2.5% loss) ==="
    $Store.congestion = @()
    # 1. N2 256B NC=0 vs NC=1 (FEC 0:0 & 4:2)
    foreach ($nc in @(1, 0)) {
        foreach ($fec in @(@(0,0), @(4,2))) {
            $Store.congestion += (Run-TsKcpCase 'congestion_n2' $NetProfiles['N2'] $fec[0] $fec[1] 256 32 30 10 $nc '' 1)
            Save-Store
        }
    }
    # 2. Bandwidth-bottlenecked link: TBF 4mbit burst 32kb latency 100ms + netem 50ms 10ms loss 2.5%, 2048B 8c x 25Hz (~3.3Mbps payload/dir, pushes bottleneck)
    $tbf = 'rate 4mbit burst 32kb latency 100ms'
    foreach ($nc in @(1, 0)) {
        foreach ($fec in @(@(0,0), @(4,2))) {
            $Store.congestion += (Run-TsKcpCase 'congestion_tbf4m' $NetProfiles['N2'] $fec[0] $fec[1] 2048 8 25 12 $nc $tbf 1)
            Save-Store
        }
    }
}

# --- SECTION: KCP-GO v5 INTEROP UNDER WEAK NETWORKS ---
if ($Section -in @('all', 'kcpgo')) {
    Write-Host "`n=== SECTION: kcpgo (real kcp-go v5 <-> Workerman PHP under N3 / B1 / N4) ==="
    $Store.kcpgo = @()
    $interopCases = @(
        @{ netId = 'N3'; size = 256; ds = 4; ps = 2 },
        @{ netId = 'N3'; size = 256; ds = 10; ps = 3 },
        @{ netId = 'B1'; size = 256; ds = 4; ps = 2 },
        @{ netId = 'B1'; size = 256; ds = 10; ps = 3 },
        @{ netId = 'N4'; size = 256; ds = 4; ps = 2 },
        @{ netId = 'B1'; size = 2048; ds = 4; ps = 2 },
        @{ netId = 'B1'; size = 2048; ds = 10; ps = 3 }
    )
    foreach ($ic in $interopCases) {
        $net = $NetProfiles[$ic.netId]
        Set-Netem $net.tc
        Start-KcpServer $ic.ds $ic.ps 1
        $goCmd = "/interop/bench-linux -mode bench -bench-mode async-rate -addr ${ServerIp}:9000 -clients 16 -rate 30 -duration 10 -size $($ic.size) -crypto aes-gcm -pass demo-pass -salt demo-salt -key-len 32 -ds $($ic.ds) -ps $($ic.ps) -framed=true"
        $goOut = (docker exec kcp-weaknet-client sh -c $goCmd 2>&1) -join "`n"
        Start-Sleep -Milliseconds 2400
        $srvLog = (docker exec kcp-weaknet-server cat /tmp/server.log 2>&1) -join "`n"
        $tcCli = Get-TcDropStats 'kcp-weaknet-client'
        $tcSrv = Get-TcDropStats 'kcp-weaknet-server'

        $qps = 0.0; $recv = 0; $sent = 0; $err = 0; $seqErr = 0; $payloadErr = 0
        $p50 = 0.0; $p95 = 0.0; $p99 = 0.0; $max = 0.0; $dur = 10.0
        if ($goOut -match 'dur=([\d.]+)s \| QPS=([\d.]+).*\| recv=(\d+)/(\d+) err=(\d+) seqErr=(\d+) payloadErr=(\d+) \| RTT p50=([\d.]+)ms p95=([\d.]+)ms p99=([\d.]+)ms max=([\d.]+)ms') {
            $dur = [double]$Matches[1]; $qps = [double]$Matches[2]
            $recv = [int]$Matches[3]; $sent = [int]$Matches[4]
            $err = [int]$Matches[5]; $seqErr = [int]$Matches[6]; $payloadErr = [int]$Matches[7]
            $p50 = [double]$Matches[8]; $p95 = [double]$Matches[9]; $p99 = [double]$Matches[10]; $max = [double]$Matches[11]
        }
        $snmp = Parse-ServerSnmp $srvLog $dur
        $rec = [ordered]@{
            netId = $ic.netId; size = $ic.size; fec = "$($ic.ds):$($ic.ps)"; clients = 16; rate = 30
            qps = $qps; sent = $sent; recv = $recv; errors = $err; seqErr = $seqErr; payloadErr = $payloadErr
            rttP50 = $p50; rttP95 = $p95; rttP99 = $p99; rttMax = $max
            tcCliDropped = $tcCli.dropped; tcCliLossPct = $tcCli.lossPct
            tcSrvDropped = $tcSrv.dropped; tcSrvLossPct = $tcSrv.lossPct
            srvRetrans = $snmp.retrans; srvLost = $snmp.lost; srvFast = $snmp.fast; srvEarly = $snmp.early
            srvFecRec = $snmp.fecRec; srvFecLoss = $snmp.fecLoss; srvFecLate = $snmp.fecLate
            srvCsumErr = $snmp.csumErr; srvCpuPctTotal = $snmp.cpuPctTotal
        }
        $Store.kcpgo += $rec
        Save-Store
        Write-Host ("  [kcp-go] {0}B {1} FEC({2}) | QPS={3} recv={4}/{5} err={6}/{7}/{8} | RTT={9}/{10}/{11}ms | srvFec={12}(loss={13},late={14}) csumErr={15}" -f `
            $ic.size, $ic.netId, $rec.fec, $qps, $recv, $sent, $err, $seqErr, $payloadErr, $p50, $p95, $p99, $snmp.fecRec, $snmp.fecLoss, $snmp.fecLate, $snmp.csumErr)
    }
}

# --- SECTION: TCP BASELINE (Workerman TCP_NODELAY + Frame, plaintext, 256B 32c x 30Hz, Repeats) ---
if ($Section -in @('all', 'tcp')) {
    Write-Host "`n=== SECTION: tcp (Workerman TCP_NODELAY + Frame baseline, 256B, $Repeats repeats) ==="
    $Store.tcp = @()
    foreach ($netId in @('N0', 'N1', 'N2', 'N3', 'N4', 'B1')) {
        $net = $NetProfiles[$netId]
        $dur = if ($netId -eq 'N0') { 5 } else { 10 }
        for ($r = 1; $r -le $Repeats; $r++) {
            Set-Netem $net.tc
            Start-TcpServer
            $tcpCmd = "node /weaknet/tcp_bench_client.mjs --host $ServerIp --port 9001 --clients 32 --rate 30 --size 256 --duration $dur"
            $tcpOut = (docker exec kcp-weaknet-client sh -c $tcpCmd 2>&1) -join "`n"
            $tcCli = Get-TcDropStats 'kcp-weaknet-client'
            $tcSrv = Get-TcDropStats 'kcp-weaknet-server'
            $elapsed = [double]$dur; $sent = 0; $recv = 0; $inflight = 0; $errors = 0; $seqErr = 0; $payloadErr = 0
            $qps = 0.0; $txMbps = 0.0; $rxMbps = 0.0; $rttMin = 0.0; $rttP50 = 0.0; $rttP95 = 0.0; $rttP99 = 0.0; $rttMax = 0.0
            if ($tcpOut -match 'Elapsed:\s+([\d.]+)s') { $elapsed = [double]$Matches[1] }
            if ($tcpOut -match 'Messages:\s+sent=(\d+)\s+recv=(\d+)\s+inflight=(\d+)\s+errors=(\d+)\s+seqErr=(\d+)\s+payloadErr=(\d+)') {
                $sent = [int]$Matches[1]; $recv = [int]$Matches[2]; $inflight = [int]$Matches[3]
                $errors = [int]$Matches[4]; $seqErr = [int]$Matches[5]; $payloadErr = [int]$Matches[6]
            }
            if ($tcpOut -match 'Throughput:\s+avgQPS=([\d.]+)\s+tx=([\d.]+)\s+MB/s\s+rx=([\d.]+)\s+MB/s') {
                $qps = [double]$Matches[1]; $txMbps = [double]$Matches[2]; $rxMbps = [double]$Matches[3]
            }
            if ($tcpOut -match 'RTT \(ms\):\s+min=([\d.]+)\s+p50=([\d.]+)\s+p95=([\d.]+)\s+p99=([\d.]+)\s+max=([\d.]+)') {
                $rttMin = [double]$Matches[1]; $rttP50 = [double]$Matches[2]; $rttP95 = [double]$Matches[3]
                $rttP99 = [double]$Matches[4]; $rttMax = [double]$Matches[5]
            }
            $rec = [ordered]@{
                rep = $r; netId = $netId; size = 256; clients = 32; rate = 30; duration = $dur
                elapsed = $elapsed; sent = $sent; recv = $recv; inflight = $inflight
                errors = $errors; seqErr = $seqErr; payloadErr = $payloadErr
                qps = $qps; biTcpMbps = [math]::Round($txMbps + $rxMbps, 2)
                rttMin = $rttMin; rttP50 = $rttP50; rttP95 = $rttP95; rttP99 = $rttP99; rttMax = $rttMax
                tcCliDropped = $tcCli.dropped; tcCliLossPct = $tcCli.lossPct
                tcSrvDropped = $tcSrv.dropped; tcSrvLossPct = $tcSrv.lossPct
            }
            $Store.tcp += $rec
            Save-Store
            Write-Host ("  [tcp r{0}] 256B {1} | QPS={2} err={3}/{4}/{5} | RTT={6}/{7}/{8}ms (max={9}ms) | TCP={10}MB/s | tcDrop={11}({12}%)/{13}({14}%)" -f `
                $r, $netId, $qps, $errors, $seqErr, $payloadErr, $rttP50, $rttP95, $rttP99, $rttMax, $rec.biTcpMbps, $tcCli.dropped, $tcCli.lossPct, $tcSrv.dropped, $tcSrv.lossPct)
        }
    }
}

Set-Netem ''
Write-Host "`nSection '$Section' completed! Results saved to $OutJson"
