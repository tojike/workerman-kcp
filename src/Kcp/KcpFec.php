<?php

declare(strict_types=1);

namespace Workerman\Kcp;

use InvalidArgumentException;
use RuntimeException;
use function array_fill;
use function chr;
use function count;
use function hrtime;
use function intdiv;
use function max;
use function ord;
use function pack;
use function str_pad;
use function str_repeat;
use function strlen;
use function strtr;
use function substr;
use function unpack;
use const STR_PAD_RIGHT;

/**
 * 基于 GF(2^8) 有限域的 Reed-Solomon 前向纠错（FEC）编解码器，
 * 与 kcp-go/fec.go、kcp-go/autotune.go 及 klauspost/reedsolomon 逐比特兼容。
 *
 * 利用 PHP C 层 strtr() 256 字节查找表与原生字符串按位异或（^），
 * 无需外部 C 扩展即可实现接近原生速度的字节向量线性组合。
 */
final class KcpFec
{
    public const HEADER_SIZE = KcpCodec::FEC_HEADER_SIZE;               // 6: seqid(4) + type(2)
    public const PACKET_HEADER_SIZE = KcpCodec::FEC_PACKET_HEADER_SIZE; // 8: seqid(4) + type(2) + size(2)
    public const TYPE_DATA = KcpCodec::FEC_TYPE_DATA;                   // 0x00f1
    public const TYPE_PARITY = KcpCodec::FEC_TYPE_PARITY;               // 0x00f2
    public const TYPE_OOB = KcpCodec::FEC_TYPE_OOB;                     // 0x00f3
    public const MAX_SHARD_SETS = 3;
    public const MAX_ENCODE_LATENCY_MS = 500;

    private const MAX_AUTOTUNE_SAMPLES = 512;

    // 进程级共享的 GF(2^8) 查表（生成多项式 0x11d，与 klauspost/reedsolomon 一致）
    private static bool $gfInit = false;
    /** @var array<int, int> */
    private static array $expTable = [];
    /** @var array<int, int> */
    private static array $logTable = [];
    /** @var array<int, int> */
    private static array $invTable = [];
    private static string $identity256 = '';
    /** @var array<int, string> 乘数 c -> 256 字节 strtr 查找表 */
    private static array $mulMaps = [];
    /** @var array<string, list<list<int>>> 按 "ds:ps" 缓存的系统编码矩阵 */
    private static array $matrixCache = [];

    private int $dataShards;
    private int $parityShards;
    private int $shardSize;
    private int $paws;

    /** @var list<list<int>> Full (totalShards x dataShards) encoding matrix */
    private array $matrix = [];
    /** @var array<string, list<list<int>>> Cached inverted submatrices keyed by present-shard mask */
    private array $invertCache = [];

    // Encoder state
    private int $encNext = 0;
    private int $encShardCount = 0;
    private int $encMaxSize = 0;
    /** @var list<string> Data shards buffered for current parity block (starting at 2B size prefix) */
    private array $encShards = [];
    private ?int $tsLatestPacketMs = null;

    // Decoder state
    /** @var array<int, true|array<int, array{seqid:int,flag:int,data:string}>> shardId => true (completed) or [seqid => pkt] */
    private array $shardSet = [];
    /** @var array<int, array<int, true>> shardId => [missingDataSeqId => true] for tracking late original arrivals after FEC recovery */
    private array $recoveredPending = [];
    private int $newestShardId = 0;
    private bool $shouldTune = false;

    // Auto-tune ring buffer (512 bytes, values: 0=missing, 1=conflict, 2=parity, 3=data; lazy)
    private string $tuneSamples = '';
    private int $tuneBase = 0;
    private int $tuneHead = 0;
    private int $tuneCount = 0;

    /** @var callable():int Monotonic ms clock */
    private $clock;

    // Stats
    public int $recoveredCount = 0;
    public int $recoveredLateCount = 0;
    public int $parityReceived = 0;
    public int $fecErrors = 0;

    /**
     * @param ?callable():int $clock Optional monotonic millisecond clock
     */
    public function __construct(int $dataShards, int $parityShards, ?callable $clock = null)
    {
        if ($dataShards <= 0 || $parityShards <= 0 || ($dataShards + $parityShards) > 256) {
            throw new InvalidArgumentException("Invalid FEC shards: data={$dataShards}, parity={$parityShards}");
        }
        self::initGf();
        // 默认时钟不捕获会话状态，进程内复用。自定义时钟仍按实例保存。
        static $defaultClock;
        $this->clock = $clock ?? ($defaultClock ??= static fn (): int => intdiv(hrtime(true), 1_000_000));
        $this->configureCodec($dataShards, $parityShards);
    }

    public function getDataShards(): int
    {
        return $this->dataShards;
    }

    public function getParityShards(): int
    {
        return $this->parityShards;
    }

    /**
     * 将待发 KCP 报文封装为 FEC 数据分片；当凑齐一组 dataShards 且未超时时，一并生成冗余校验分片。
     *
     * 数据分片线缆格式：| seqid(4B LE) | 0x00f1(2B LE) | size(2B LE = 2+len) | payload |
     * 校验分片线缆格式：| seqid(4B LE) | 0x00f2(2B LE) | parity_bytes(maxLen) |
     *
     * @return array{data: string, parity: list<string>}
     */
    public function encode(string $payload, int $rtoMs = self::MAX_ENCODE_LATENCY_MS): array
    {
        $seqid = $this->encNext;
        $this->encNext = ($this->encNext + 1) % $this->paws;

        $body = pack('v', 2 + strlen($payload)) . $payload;
        $dataPacket = pack('Vv', $seqid, self::TYPE_DATA) . $body;

        $this->encShards[$this->encShardCount] = $body;
        $this->encShardCount++;
        $bodyLen = strlen($body);
        if ($bodyLen > $this->encMaxSize) {
            $this->encMaxSize = $bodyLen;
        }

        $now = ($this->clock)();
        $lastTs = $this->tsLatestPacketMs;
        $this->tsLatestPacketMs = $now;

        if ($this->encShardCount !== $this->dataShards) {
            return ['data' => $dataPacket, 'parity' => []];
        }

        $maxSize = $this->encMaxSize;
        $shards = $this->encShards;
        $this->encShardCount = 0;
        $this->encMaxSize = 0;
        $this->encShards = [];

        if ($lastTs !== null && ($now - $lastTs) >= $rtoMs) {
            // Non-contiguous traffic: skip parity generation, advance seqid to preserve alignment
            $this->encNext = ($this->encNext + $this->parityShards) % $this->paws;
            return ['data' => $dataPacket, 'parity' => []];
        }

        // Pad all data shards with trailing NUL bytes to equal length
        for ($i = 0; $i < $this->dataShards; $i++) {
            if (strlen($shards[$i]) < $maxSize) {
                $shards[$i] = str_pad($shards[$i], $maxSize, "\x00", STR_PAD_RIGHT);
            }
        }

        $parityBodies = $this->rsEncodeParity($shards, $maxSize);
        $parityPackets = [];
        foreach ($parityBodies as $pBody) {
            $pSeq = $this->encNext;
            $this->encNext = ($this->encNext + 1) % $this->paws;
            $parityPackets[] = pack('Vv', $pSeq, self::TYPE_PARITY) . $pBody;
        }

        return ['data' => $dataPacket, 'parity' => $parityPackets];
    }

    /**
     * 按 kcp-go 规范封装不可靠带外（OOB）报文：
     *   | 0xffffffff(4B LE) | 0x00f3(2B LE) | size(2B LE) | conv(4B LE) | payload |
     */
    public static function encodeOob(int $conv, string $payload): string
    {
        $inner = pack('V', $conv & 0xFFFFFFFF) . $payload;
        return pack('Vvv', 0xFFFFFFFF, self::TYPE_OOB, 2 + strlen($inner)) . $inner;
    }

    /**
     * 输入收到的 FEC 分片（数据片或校验片），若触发丢包恢复则返回还原出的原始 KCP 报文列表。
     *
     * 已集齐或已恢复的分片组会被标记为 true 占位，后续尾随校验片/重复片直接 O(1) 忽略，避免重复计算。
     *
     * @return list<string>
     */
    public function decode(string $packet): array
    {
        $pktLen = strlen($packet);
        if ($pktLen < self::PACKET_HEADER_SIZE || $pktLen > KcpConfig::MAX_PACKET_SIZE) {
            return [];
        }

        /** @var array{seqid:int,flag:int} $hdr */
        $hdr = unpack('Vseqid/vflag', $packet);
        $seqid = $hdr['seqid'];
        $flag = $hdr['flag'];

        if ($flag !== self::TYPE_DATA && $flag !== self::TYPE_PARITY) {
            return [];
        }

        $this->autoTuneSample($flag === self::TYPE_DATA, $seqid);

        if ($seqid >= $this->paws) {
            return [];
        }

        // Detect peer FEC parameter mismatch
        if (($seqid % $this->shardSize) < $this->dataShards) {
            if ($flag !== self::TYPE_DATA) {
                $this->shouldTune = true;
            }
        } else {
            if ($flag !== self::TYPE_PARITY) {
                $this->shouldTune = true;
            }
        }

        if ($this->shouldTune) {
            $autoDs = $this->autoTuneFindPeriod(true);
            $autoPs = $this->autoTuneFindPeriod(false);
            if ($autoDs > 0 && $autoPs > 0 && ($autoDs + $autoPs) <= 256) {
                if ($autoDs !== $this->dataShards || $autoPs !== $this->parityShards) {
                    $this->configureCodec($autoDs, $autoPs);
                    $this->shardSet = [];
                    $this->recoveredPending = [];
                    $this->newestShardId = intdiv($seqid, $this->shardSize);
                }
                $this->shouldTune = false;
            }
            return [];
        }

        $shardId = intdiv($seqid, $this->shardSize);
        if (!isset($this->shardSet[$shardId])) {
            $this->shardSet[$shardId] = [];
        } elseif ($this->shardSet[$shardId] === true) {
            // Group already completed (all data received or already reconstructed); ignore trailing parity/dups
            if ($flag === self::TYPE_PARITY) {
                $this->parityReceived++;
            } elseif (isset($this->recoveredPending[$shardId][$seqid])) {
                // Original data shard arrived late after FEC had already reconstructed it (jitter/reorder hedging, not packet loss)
                unset($this->recoveredPending[$shardId][$seqid]);
                if ($this->recoveredPending[$shardId] === []) {
                    unset($this->recoveredPending[$shardId]);
                }
                $this->recoveredLateCount++;
            }
            return [];
        }

        // Ignore duplicate sequence IDs
        if (isset($this->shardSet[$shardId][$seqid])) {
            return [];
        }

        if ($flag === self::TYPE_PARITY) {
            $this->parityReceived++;
        }

        $this->shardSet[$shardId][$seqid] = [
            'seqid' => $seqid,
            'flag' => $flag,
            'data' => substr($packet, self::HEADER_SIZE),
        ];

        if (KcpState::timeDiff(
            KcpState::u32($shardId * $this->shardSize),
            KcpState::u32($this->newestShardId * $this->shardSize)
        ) > 0) {
            $this->newestShardId = $shardId;
        }

        $groupCount = count($this->shardSet[$shardId]);
        if ($groupCount < $this->dataShards) {
            $this->discardOldShards();
            return [];
        }

        $elements = $this->shardSet[$shardId];
        $this->shardSet[$shardId] = true;

        $shards = array_fill(0, $this->shardSize, null);
        $present = array_fill(0, $this->shardSize, false);
        $numData = 0;
        $maxLen = 0;

        foreach ($elements as $el) {
            $slot = $el['seqid'] % $this->shardSize;
            $shards[$slot] = $el['data'];
            $present[$slot] = true;
            if ($el['flag'] === self::TYPE_DATA) {
                $numData++;
            }
            $dLen = strlen($el['data']);
            if ($dLen > $maxLen) {
                $maxLen = $dLen;
            }
        }

        $this->discardOldShards();

        // All data shards already received — no recovery needed
        if ($numData === $this->dataShards) {
            return [];
        }

        // Zero-pad present shards to equal length
        for ($k = 0; $k < $this->shardSize; $k++) {
            if ($shards[$k] !== null && strlen($shards[$k]) < $maxLen) {
                $shards[$k] = str_pad($shards[$k], $maxLen, "\x00", STR_PAD_RIGHT);
            }
        }

        $reconstructed = $this->rsReconstructData($shards, $present, $maxLen);
        if ($reconstructed === null) {
            $this->fecErrors++;
            return [];
        }

        $recoveredPayloads = [];
        foreach ($reconstructed as $rawShard) {
            if (strlen($rawShard) >= 2) {
                $sz = unpack('v', $rawShard)[1];
                if ($sz >= 2 && $sz <= strlen($rawShard)) {
                    $recoveredPayloads[] = substr($rawShard, 2, $sz - 2);
                }
            }
        }

        if ($recoveredPayloads !== []) {
            $baseSeq = $shardId * $this->shardSize;
            for ($d = 0; $d < $this->dataShards; $d++) {
                if (!$present[$d]) {
                    $this->recoveredPending[$shardId][KcpState::u32($baseSeq + $d)] = true;
                }
            }
        }

        $this->recoveredCount += count($recoveredPayloads);
        return $recoveredPayloads;
    }

    /**
     * 对等长数据分片直接执行 Reed-Solomon 冗余编码。
     *
     * @param list<string> $dataShards
     * @return list<string>
     */
    public function rsEncodeParity(array $dataShards, int $shardLen): array
    {
        $zeros = str_repeat("\x00", $shardLen);
        $parity = [];
        for ($p = 0; $p < $this->parityShards; $p++) {
            $row = $this->matrix[$this->dataShards + $p];
            $acc = $zeros;
            for ($c = 0; $c < $this->dataShards; $c++) {
                $coef = $row[$c];
                if ($coef === 0) {
                    continue;
                }
                if ($coef === 1) {
                    $acc ^= $dataShards[$c];
                } else {
                    $acc ^= strtr($dataShards[$c], self::$identity256, self::$mulMaps[$coef]);
                }
            }
            $parity[] = $acc;
        }
        return $parity;
    }

    /**
     * 从任意 dataShards 个已到达分片中通过逆子矩阵还原缺失的数据分片。
     *
     * @param array<int, ?string> $shards
     * @param array<int, bool> $present
     * @return ?list<string> 按槽位升序排列的恢复数据分片
     */
    private function rsReconstructData(array $shards, array $present, int $shardLen): ?array
    {
        $validIndices = [];
        $validShards = [];
        $mask = '';
        for ($i = 0; $i < $this->shardSize; $i++) {
            if ($present[$i] && count($validIndices) < $this->dataShards) {
                $validIndices[] = $i;
                $validShards[] = $shards[$i];
                $mask .= chr($i);
            }
        }

        if (count($validIndices) < $this->dataShards) {
            return null;
        }

        if (!isset($this->invertCache[$mask])) {
            $subMatrix = [];
            foreach ($validIndices as $rowIdx) {
                $subMatrix[] = $this->matrix[$rowIdx];
            }
            $inv = self::invertMatrix($subMatrix);
            if ($inv === null) {
                return null;
            }
            // Cap cache size to prevent unbounded growth on unusual shard counts
            if (count($this->invertCache) > 256) {
                $this->invertCache = [];
            }
            $this->invertCache[$mask] = $inv;
        }

        $inv = $this->invertCache[$mask];
        $zeros = str_repeat("\x00", $shardLen);
        $recovered = [];

        for ($d = 0; $d < $this->dataShards; $d++) {
            if ($present[$d]) {
                continue;
            }
            $row = $inv[$d];
            $acc = $zeros;
            for ($c = 0; $c < $this->dataShards; $c++) {
                $coef = $row[$c];
                if ($coef === 0) {
                    continue;
                }
                if ($coef === 1) {
                    $acc ^= $validShards[$c];
                } else {
                    $acc ^= strtr($validShards[$c], self::$identity256, self::$mulMaps[$coef]);
                }
            }
            $recovered[] = $acc;
        }

        return $recovered;
    }

    private function configureCodec(int $dataShards, int $parityShards): void
    {
        $this->dataShards = $dataShards;
        $this->parityShards = $parityShards;
        $this->shardSize = $dataShards + $parityShards;
        $this->paws = intdiv(0xFFFFFFFF, $this->shardSize) * $this->shardSize;
        $cacheKey = "{$dataShards}:{$parityShards}";
        $this->matrix = self::$matrixCache[$cacheKey] ??= self::buildMatrix($dataShards, $this->shardSize);
        $this->invertCache = [];
    }

    private function discardOldShards(): void
    {
        $threshold = self::MAX_SHARD_SETS * $this->shardSize;
        $newestScaled = KcpState::u32($this->newestShardId * $this->shardSize);
        foreach ($this->shardSet as $shardId => $_) {
            if (KcpState::timeDiff($newestScaled, KcpState::u32($shardId * $this->shardSize)) > $threshold) {
                unset($this->shardSet[$shardId], $this->recoveredPending[$shardId]);
            }
        }
    }

    private function autoTuneSample(bool $bit, int $seq): void
    {
        if ($this->tuneSamples === '') {
            $this->tuneSamples = str_repeat("\x00", self::MAX_AUTOTUNE_SAMPLES);
        }
        if ($this->tuneCount === 0) {
            $this->tuneBase = $seq;
            $this->tuneCount = 1;
        }

        $offset = KcpState::timeDiff($seq, $this->tuneBase);
        if ($offset < 0) {
            $back = -$offset;
            if ($back + $this->tuneCount > self::MAX_AUTOTUNE_SAMPLES) {
                return;
            }
            for ($i = 0; $i < $back; $i++) {
                $this->tuneHead = ($this->tuneHead + self::MAX_AUTOTUNE_SAMPLES - 1) % self::MAX_AUTOTUNE_SAMPLES;
                $this->tuneSamples[$this->tuneHead] = "\x00";
            }
            $this->tuneBase = $seq;
            $this->tuneCount += $back;
            $offset = 0;
        } elseif ($offset >= self::MAX_AUTOTUNE_SAMPLES) {
            $advance = $offset - self::MAX_AUTOTUNE_SAMPLES + 1;
            if ($advance >= $this->tuneCount) {
                $this->tuneSamples = str_repeat("\x00", self::MAX_AUTOTUNE_SAMPLES);
                $this->tuneHead = 0;
                $this->tuneBase = $seq;
                $this->tuneCount = 1;
                $offset = 0;
            } else {
                for ($i = 0; $i < $advance; $i++) {
                    $this->tuneSamples[$this->tuneHead] = "\x00";
                    $this->tuneHead = ($this->tuneHead + 1) % self::MAX_AUTOTUNE_SAMPLES;
                }
                $this->tuneBase = KcpState::u32($this->tuneBase + $advance);
                $this->tuneCount -= $advance;
                $offset -= $advance;
            }
        }

        if ($offset >= $this->tuneCount) {
            $this->tuneCount = $offset + 1;
        }

        $index = ($this->tuneHead + $offset) % self::MAX_AUTOTUNE_SAMPLES;
        $value = $bit ? 3 : 2; // 11 = data, 10 = parity
        $state = ord($this->tuneSamples[$index]);
        if ($state === 0) {
            $this->tuneSamples[$index] = chr($value);
        } elseif (($state & 2) !== 0 && $state !== $value) {
            $this->tuneSamples[$index] = "\x01"; // conflict
        }
    }

    private function autoTuneFindPeriod(bool $bit): int
    {
        if ($this->tuneCount < 3 || $this->tuneSamples === '') {
            return -1;
        }

        $left = -1;
        $previous = false;
        $havePrevious = false;

        for ($i = 0; $i < $this->tuneCount; $i++) {
            $index = ($this->tuneHead + $i) % self::MAX_AUTOTUNE_SAMPLES;
            $state = ord($this->tuneSamples[$index]);
            if (($state & 2) === 0) {
                $left = -1;
                $havePrevious = false;
                continue;
            }
            $current = ($state & 1) !== 0;
            if ($havePrevious && $previous !== $bit && $current === $bit) {
                $left = $i;
            } elseif ($left >= 0 && $current !== $bit) {
                return $i - $left;
            }
            $previous = $current;
            $havePrevious = true;
        }

        return -1;
    }

    private static function initGf(): void
    {
        if (self::$gfInit) {
            return;
        }

        // Generating polynomial x^8 + x^4 + x^3 + x^2 + 1 = 0x11d (29)
        self::$expTable = array_fill(0, 512, 0);
        self::$logTable = array_fill(0, 256, 0);
        self::$invTable = array_fill(0, 256, 0);

        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            self::$expTable[$i] = $x;
            self::$expTable[$i + 255] = $x;
            self::$logTable[$x] = $i;
            $x <<= 1;
            if (($x & 0x100) !== 0) {
                $x ^= 0x11D;
            }
        }
        self::$expTable[510] = 1;
        self::$expTable[511] = 2;

        self::$invTable[0] = 0;
        self::$invTable[1] = 1;
        for ($a = 2; $a < 256; $a++) {
            self::$invTable[$a] = self::$expTable[255 - self::$logTable[$a]];
        }

        $id = '';
        for ($b = 0; $b < 256; $b++) {
            $id .= chr($b);
        }
        self::$identity256 = $id;

        // Precompute 256 LUT strings for C-level strtr() multiplication
        self::$mulMaps[0] = str_repeat("\x00", 256);
        self::$mulMaps[1] = $id;
        for ($a = 2; $a < 256; $a++) {
            $map = "\x00";
            $logA = self::$logTable[$a];
            for ($b = 1; $b < 256; $b++) {
                $map .= chr(self::$expTable[$logA + self::$logTable[$b]]);
            }
            self::$mulMaps[$a] = $map;
        }

        self::$gfInit = true;
    }

    private static function gfMul(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }
        return self::$expTable[self::$logTable[$a] + self::$logTable[$b]];
    }

    private static function gfExp(int $a, int $n): int
    {
        if ($n === 0) {
            return 1;
        }
        if ($a === 0) {
            return 0;
        }
        return self::$expTable[(self::$logTable[$a] * $n) % 255];
    }

    /**
     * 构造 klauspost/reedsolomon 标准 Vandermonde 系统编码矩阵：
     *   encodeMatrix = vandermonde(totalShards, dataShards) * invert(topSquare)
     *
     * @return list<list<int>>
     */
    private static function buildMatrix(int $dataShards, int $totalShards): array
    {
        $vm = [];
        for ($r = 0; $r < $totalShards; $r++) {
            $row = [];
            for ($c = 0; $c < $dataShards; $c++) {
                $row[] = self::gfExp($r, $c);
            }
            $vm[] = $row;
        }

        $top = [];
        for ($r = 0; $r < $dataShards; $r++) {
            $top[] = $vm[$r];
        }

        $topInv = self::invertMatrix($top);
        if ($topInv === null) {
            throw new RuntimeException('Failed to invert Vandermonde top matrix');
        }

        $result = [];
        for ($r = 0; $r < $totalShards; $r++) {
            $row = [];
            for ($c = 0; $c < $dataShards; $c++) {
                $val = 0;
                for ($i = 0; $i < $dataShards; $i++) {
                    $val ^= self::gfMul($vm[$r][$i], $topInv[$i][$c]);
                }
                $row[] = $val;
            }
            $result[] = $row;
        }
        return $result;
    }

    /**
     * 在 GF(2^8) 有限域上执行 Gauss-Jordan 矩阵求逆。
     *
     * @param list<list<int>> $m
     * @return ?list<list<int>>
     */
    private static function invertMatrix(array $m): ?array
    {
        $n = count($m);
        // Augment with identity
        $work = [];
        for ($r = 0; $r < $n; $r++) {
            $idRow = array_fill(0, $n, 0);
            $idRow[$r] = 1;
            $work[$r] = [...$m[$r], ...$idRow];
        }

        $cols = $n * 2;
        for ($r = 0; $r < $n; $r++) {
            if ($work[$r][$r] === 0) {
                $swapped = false;
                for ($below = $r + 1; $below < $n; $below++) {
                    if ($work[$below][$r] !== 0) {
                        [$work[$r], $work[$below]] = [$work[$below], $work[$r]];
                        $swapped = true;
                        break;
                    }
                }
                if (!$swapped) {
                    return null;
                }
            }

            if ($work[$r][$r] !== 1) {
                $scale = self::$invTable[$work[$r][$r]];
                for ($c = 0; $c < $cols; $c++) {
                    $work[$r][$c] = self::gfMul($work[$r][$c], $scale);
                }
            }

            for ($below = $r + 1; $below < $n; $below++) {
                if ($work[$below][$r] !== 0) {
                    $scale = $work[$below][$r];
                    for ($c = 0; $c < $cols; $c++) {
                        $work[$below][$c] ^= self::gfMul($scale, $work[$r][$c]);
                    }
                }
            }
        }

        for ($d = 0; $d < $n; $d++) {
            for ($above = 0; $above < $d; $above++) {
                if ($work[$above][$d] !== 0) {
                    $scale = $work[$above][$d];
                    for ($c = 0; $c < $cols; $c++) {
                        $work[$above][$c] ^= self::gfMul($scale, $work[$d][$c]);
                    }
                }
            }
        }

        $inv = [];
        for ($r = 0; $r < $n; $r++) {
            $inv[] = array_slice($work[$r], $n);
        }
        return $inv;
    }
}
