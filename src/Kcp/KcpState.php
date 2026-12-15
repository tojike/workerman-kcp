<?php

declare(strict_types=1);

namespace Workerman\Kcp;

use function count;
use function hrtime;
use function intdiv;
use function max;
use function min;
use function pack;
use function strlen;
use function substr;
use function unpack;

/**
 * 纯 PHP 实现的 KCP ARQ 核心状态机，协议行为与 kcp-go/kcp.go 保持完全一致。
 *
 * 负责分段编号、滑动窗口、RTT/RTO 估算、快速重传、早重传、拥塞控制与零窗口探测。
 */
final class KcpState
{
    public const IKCP_RTO_NDL = 30;       // 无延迟模式下的最小 RTO（ms）
    public const IKCP_RTO_MIN = 100;      // 常规模式下的最小 RTO（ms）
    public const IKCP_RTO_DEF = 200;      // 默认初始 RTO（ms）
    public const IKCP_RTO_MAX = 60000;    // 最大 RTO 上限（ms）

    public const IKCP_ASK_SEND = 1;       // 标记需要发送 WASK 探测对端窗口
    public const IKCP_ASK_TELL = 2;       // 标记需要发送 WINS 告知本端窗口

    public const IKCP_WND_SND = 32;       // 默认发送窗口（分段数）
    public const IKCP_WND_RCV = 32;       // 默认接收窗口（分段数）
    public const IKCP_MTU_DEF = 1400;     // 默认最大传输单元（字节）

    public const IKCP_INTERVAL = 100;     // 默认刷新间隔（ms）
    public const IKCP_OVERHEAD = KcpCodec::OVERHEAD;
    public const IKCP_DEADLINK = 20;      // 单包最大重传次数，达到后判定断链
    public const IKCP_THRESH_INIT = 2;    // 慢启动阈值初始值
    public const IKCP_THRESH_MIN = 2;     // 慢启动阈值下限
    public const IKCP_PROBE_INIT = 500;   // 零窗口初始探测间隔（ms）
    public const IKCP_PROBE_LIMIT = 120000; // 零窗口最大探测间隔（ms）

    public const PACKET_REGULAR = 0;      // 常规网络包（参与 RTT 与窗口更新）
    public const PACKET_FEC = 1;          // FEC 恢复包（不更新对端窗口与 RTT）

    public const FLUSH_ACKONLY = 1;       // 仅刷新 ACK（不重发数据包）
    public const FLUSH_FULL = 2;          // 完整刷新（ACK + 探测 + 新数据 + 重传）

    private int $conv;
    private int $mtu = self::IKCP_MTU_DEF;
    private int $mss = self::IKCP_MTU_DEF - self::IKCP_OVERHEAD;
    private int $state = 0; // 0 = 正常，0xFFFFFFFF = 已断链

    private int $sndUna = 0; // 最早未确认序号
    private int $sndNxt = 0; // 下一个待分配的发送序号
    private int $rcvNxt = 0; // 期望接收的下一个连续序号

    private int $ssthresh = self::IKCP_THRESH_INIT;
    private int $rxRttvar = 0;
    private int $rxSrtt = 0;
    private int $rxRto = self::IKCP_RTO_DEF;
    private int $rxMinrto = self::IKCP_RTO_MIN;

    private int $sndWnd = self::IKCP_WND_SND;
    private int $rcvWnd = self::IKCP_WND_RCV;
    private int $rmtWnd = self::IKCP_WND_RCV;
    private int $cwnd = 0;
    private int $incr = 0;

    private int $probe = 0;
    private int $tsProbe = 0;
    private int $probeWait = 0;

    private int $interval = self::IKCP_INTERVAL;
    private int $tsFlush = self::IKCP_INTERVAL;
    private int $nodelay = 0;
    private bool $updated = false;

    private int $deadLink = self::IKCP_DEADLINK;
    private int $fastresend = 0;
    private int $nocwnd = 0;
    private int $stream = 0;

    /** @var array<int, KcpSegment> 待发队列（尚未进入发送窗口） */
    private array $sndQueue = [];
    private int $sndQueueHead = 0;
    private int $sndQueueTail = 0;

    /** @var array<int, KcpSegment> 在途发送缓冲区（已分配 sn、等待确认或重传） */
    private array $sndBuf = [];
    private int $sndBufHead = 0;
    private int $sndBufTail = 0;

    /** @var array<int, KcpSegment> 已按序就绪、等待上层 recv() 读取的队列 */
    private array $rcvQueue = [];
    private int $rcvQueueHead = 0;
    private int $rcvQueueTail = 0;

    /** @var array<int, KcpSegment> 乱序接收暂存区，以 uint32 sn 为键 */
    private array $rcvBuf = [];

    /** @var list<array{0:int,1:int}> 待发送的 [sn, ts] ACK 列表 */
    private array $ackList = [];

    /** @var callable(string):void 底层发包回调 */
    private $output;

    /** @var callable():int 单调递增毫秒时钟（uint32） */
    private $clock;

    /** 发送队列 + 在途缓冲区中未确认字节总数，用于背压判断 */
    private int $queuedSendBytes = 0;

    // 运行统计指标
    public int $inSegs = 0;
    public int $outSegs = 0;
    public int $retransSegs = 0;
    public int $fastRetransSegs = 0;
    public int $earlyRetransSegs = 0;
    public int $lostSegs = 0;
    public int $repeatSegs = 0;
    public int $inErrors = 0;

    /**
     * @param int $conv 会话编号（uint32）
     * @param callable(string):void $output 底层 UDP/FEC 输出回调
     * @param ?callable():int $clock 可选单调毫秒时钟（用于单元测试注入确定性时间）
     */
    public function __construct(int $conv, callable $output, ?callable $clock = null)
    {
        $this->conv = $conv & 0xFFFFFFFF;
        $this->output = $output;
        // 默认时钟不捕获会话状态，进程内复用。自定义时钟仍按实例保存。
        static $defaultClock;
        $this->clock = $clock ?? ($defaultClock ??= static fn (): int => intdiv(hrtime(true), 1_000_000) & 0xFFFFFFFF);
    }

    /** 将整数截断为无符号 32 位值 */
    public static function u32(int $value): int
    {
        return $value & 0xFFFFFFFF;
    }

    /** 计算两个 uint32 序号/时间戳的回绕安全差值（later - earlier） */
    public static function timeDiff(int $later, int $earlier): int
    {
        $diff = ($later - $earlier) & 0xFFFFFFFF;
        return $diff >= 0x80000000 ? $diff - 0x100000000 : $diff;
    }

    public function getConv(): int
    {
        return $this->conv;
    }

    public function getMtu(): int
    {
        return $this->mtu;
    }

    public function getMss(): int
    {
        return $this->mss;
    }

    public function getSndWnd(): int
    {
        return $this->sndWnd;
    }

    public function getRcvWnd(): int
    {
        return $this->rcvWnd;
    }

    public function getRmtWnd(): int
    {
        return $this->rmtWnd;
    }

    public function getRto(): int
    {
        return $this->rxRto;
    }

    public function getSrtt(): int
    {
        return $this->rxSrtt;
    }

    public function getInterval(): int
    {
        return $this->interval;
    }

    public function isDeadLink(): bool
    {
        return $this->state === 0xFFFFFFFF;
    }

    public function getQueuedSendBytes(): int
    {
        return $this->queuedSendBytes;
    }

    /** 返回发送缓冲区 + 发送队列中的待处理分段总数 */
    public function waitSnd(): int
    {
        return ($this->sndBufTail - $this->sndBufHead) + ($this->sndQueueTail - $this->sndQueueHead);
    }

    /** 判断状态机是否完全空闲（无在途包、对端窗口非零、无待发 ACK/探测），空闲时调度器可暂停定时刷新 */
    public function isIdle(): bool
    {
        return $this->waitSnd() === 0
            && $this->rmtWnd > 0
            && $this->ackList === []
            && $this->probe === 0;
    }

    /** 设置有效 MTU 并同步更新 MSS */
    public function setMtu(int $mtu): int
    {
        if ($mtu <= self::IKCP_OVERHEAD) {
            return -1;
        }
        $this->mtu = $mtu;
        $this->mss = $mtu - self::IKCP_OVERHEAD;
        return 0;
    }

    /** 配置极速模式参数（与 kcp-go SetNoDelay 语义一致） */
    public function setNoDelay(int $nodelay, int $interval, int $resend, int $nc): int
    {
        if ($nodelay >= 0) {
            $this->nodelay = $nodelay;
            $this->rxMinrto = $nodelay !== 0 ? self::IKCP_RTO_NDL : self::IKCP_RTO_MIN;
        }
        if ($interval >= 0) {
            $this->interval = max(10, min(5000, $interval));
        }
        if ($resend >= 0) {
            $this->fastresend = $resend;
        }
        if ($nc >= 0) {
            $this->nocwnd = $nc;
        }
        return 0;
    }

    /** 设置发送与接收窗口大小（分段数） */
    public function setWndSize(int $sndWnd, int $rcvWnd): int
    {
        if ($sndWnd > 0) {
            $this->sndWnd = $sndWnd;
        }
        if ($rcvWnd > 0) {
            $this->rcvWnd = $rcvWnd;
        }
        return 0;
    }

    /** 开启/关闭流模式（true 合并相邻发送数据，false 保留消息分片边界） */
    public function setStreamMode(bool $enable): void
    {
        $this->stream = $enable ? 1 : 0;
    }

    /** 设置断链重传阈值 */
    public function setDeadLink(int $deadLink): void
    {
        $this->deadLink = max(1, $deadLink);
    }

    /**
     * 会话关闭时清空内部队列并解绑 output 闭包，打破循环引用便于引用计数立即释放内存。
     */
    public function release(): void
    {
        $this->sndQueue = [];
        $this->sndQueueHead = 0;
        $this->sndQueueTail = 0;
        $this->sndBuf = [];
        $this->sndBufHead = 0;
        $this->sndBufTail = 0;
        $this->rcvQueue = [];
        $this->rcvQueueHead = 0;
        $this->rcvQueueTail = 0;
        $this->rcvBuf = [];
        $this->ackList = [];
        $this->queuedSendBytes = 0;
        $this->output = static function (string $_): void {};
    }

    /** 重置所有在途分段重传时间戳，用于网络切换后立即重发 */
    public function resetRto(): void
    {
        $current = $this->currentMs();
        for ($i = $this->sndBufHead; $i < $this->sndBufTail; $i++) {
            $seg = $this->sndBuf[$i];
            $seg->rto = $this->rxRto;
            $seg->resendts = $current;
        }
    }

    /**
     * 查看下一条完整可读消息的字节长度，若尚无完整消息则返回 -1。
     */
    public function peekSize(): int
    {
        $qLen = $this->rcvQueueTail - $this->rcvQueueHead;
        if ($qLen <= 0) {
            return -1;
        }

        $first = $this->rcvQueue[$this->rcvQueueHead];
        if ($first->frg === 0) {
            return strlen($first->data);
        }

        if ($qLen < $first->frg + 1) {
            return -1;
        }

        $length = 0;
        for ($i = $this->rcvQueueHead; $i < $this->rcvQueueTail; $i++) {
            $seg = $this->rcvQueue[$i];
            $length += strlen($seg->data);
            if ($seg->frg === 0) {
                break;
            }
        }
        return $length;
    }

    /**
     * 从接收队列取出下一条完整消息（或流模式下的连续分片）。
     * 无可读数据时返回 null。
     */
    public function recv(): ?string
    {
        $peekSize = $this->peekSize();
        if ($peekSize < 0) {
            return null;
        }

        $fastRecover = ($this->rcvQueueTail - $this->rcvQueueHead) >= $this->rcvWnd;
        $out = '';

        while ($this->rcvQueueHead < $this->rcvQueueTail) {
            $seg = $this->rcvQueue[$this->rcvQueueHead];
            unset($this->rcvQueue[$this->rcvQueueHead]);
            $this->rcvQueueHead++;

            $out .= $seg->data;
            if ($seg->frg === 0) {
                break;
            }
        }

        if ($this->rcvQueueHead === $this->rcvQueueTail) {
            $this->rcvQueue = [];
            $this->rcvQueueHead = 0;
            $this->rcvQueueTail = 0;
        }

        // 将 rcvBuf 中已连续到达的乱序分段提升至 rcvQueue
        $this->promoteRecvBuf();

        // 若窗口从满载恢复出空位，主动通告对端新窗口
        if (($this->rcvQueueTail - $this->rcvQueueHead) < $this->rcvWnd && $fastRecover) {
            $this->probe |= self::IKCP_ASK_TELL;
        }

        return $out;
    }

    /**
     * 将上层应用数据切分并写入待发队列。
     * 返回 0 表示成功，-1 表示空数据，-2 表示单次消息分片数超过 255 上限。
     */
    public function send(string $buffer): int
    {
        $len = strlen($buffer);
        if ($len === 0) {
            return -1;
        }

        $offset = 0;

        // 在修改 sndQueue 之前先校验分片上限，保证超限时零副作用
        $extend = 0;
        $lastIdx = -1;
        if ($this->stream !== 0 && $this->sndQueueTail > $this->sndQueueHead) {
            $lastIdx = $this->sndQueueTail - 1;
            $lastLen = strlen($this->sndQueue[$lastIdx]->data);
            if ($lastLen < $this->mss) {
                $extend = min($len, $this->mss - $lastLen);
            }
        }

        $remain = $len - $extend;
        $count = $remain === 0 ? 0 : ($remain <= $this->mss ? 1 : intdiv($remain + $this->mss - 1, $this->mss));
        if ($count > 255) {
            return -2;
        }

        // 流模式下先补满队尾未达 MSS 的分段
        if ($extend > 0) {
            $this->sndQueue[$lastIdx]->data .= substr($buffer, 0, $extend);
            $this->queuedSendBytes += $extend;
            $offset += $extend;
            $len -= $extend;
            if ($len === 0) {
                return 0;
            }
        }

        for ($i = 0; $i < $count; $i++) {
            $size = min($len, $this->mss);
            $chunk = substr($buffer, $offset, $size);
            $offset += $size;
            $len -= $size;

            $this->sndQueue[$this->sndQueueTail++] = new KcpSegment(
                $this->conv,
                $this->stream === 0 ? ($count - $i - 1) : 0,
                $chunk
            );
            $this->queuedSendBytes += $size;
        }

        return 0;
    }

    /**
     * 输入原始 KCP 报文（可包含多个拼接分段）。
     * 返回 0 表示成功，负数表示非法/截断报文。
     */
    public function input(string $data, int $pktType = self::PACKET_REGULAR, bool $ackNoDelay = false): int
    {
        $totalLen = strlen($data);
        if ($totalLen < self::IKCP_OVERHEAD) {
            $this->inErrors++;
            return -1;
        }

        $prevSndUna = $this->sndUna;
        $latest = 0;
        $updateRtt = false;
        $flushSegments = 0;
        $offset = 0;

        // 热路径内联解包 24 字节小端 KCP 头，避免临时数组分配
        while ($totalLen - $offset >= self::IKCP_OVERHEAD) {
            /** @var array{conv:int,cmd:int,frg:int,wnd:int,ts:int,sn:int,una:int,len:int} $hdr */
            $hdr = unpack('Vconv/Ccmd/Cfrg/vwnd/Vts/Vsn/Vuna/Vlen', $data, $offset);
            $offset += self::IKCP_OVERHEAD;

            if ($hdr['conv'] !== $this->conv) {
                $this->inErrors++;
                return -1;
            }

            $segLen = $hdr['len'];
            if ($totalLen - $offset < $segLen) {
                $this->inErrors++;
                return -2;
            }

            $cmd = $hdr['cmd'];
            if ($cmd !== KcpCodec::CMD_PUSH && $cmd !== KcpCodec::CMD_ACK
                && $cmd !== KcpCodec::CMD_WASK && $cmd !== KcpCodec::CMD_WINS) {
                $this->inErrors++;
                return -3;
            }

            $frg = $hdr['frg'];
            $wnd = $hdr['wnd'];
            $ts = $hdr['ts'];
            $sn = $hdr['sn'];
            $una = $hdr['una'];

            if ($pktType === self::PACKET_REGULAR) {
                $this->rmtWnd = $wnd;
            }
            if ($this->parseUna($una) > 0) {
                $flushSegments |= 1;
            }
            $this->shrinkBuf();

            switch ($cmd) {
                case KcpCodec::CMD_ACK:
                    $this->parseAck($sn);
                    $flushSegments |= $this->parseFastack($sn, $ts);
                    $updateRtt = true;
                    $latest = $ts;
                    break;

                case KcpCodec::CMD_PUSH:
                    $repeat = true;
                    if (self::timeDiff($sn, self::u32($this->rcvNxt + $this->rcvWnd)) < 0) {
                        $this->ackList[] = [$sn, $ts];
                        if (self::timeDiff($sn, $this->rcvNxt) >= 0) {
                            $payload = $segLen > 0 ? substr($data, $offset, $segLen) : '';
                            $repeat = $this->parseData($sn, $frg, $ts, $payload);
                        }
                    }
                    if ($pktType === self::PACKET_REGULAR && $repeat) {
                        $this->repeatSegs++;
                    }
                    break;

                case KcpCodec::CMD_WASK:
                    $this->probe |= self::IKCP_ASK_TELL;
                    break;

                case KcpCodec::CMD_WINS:
                    break;
            }

            $offset += $segLen;
            $this->inSegs++;
        }

        // 仅用常规网络包的 ACK 更新 RTT，避免 FEC 恢复包扭曲 RTO
        if ($updateRtt && $pktType === self::PACKET_REGULAR) {
            $current = $this->currentMs();
            $rtt = self::timeDiff($current, $latest);
            if ($rtt >= 0) {
                $this->updateAck($rtt);
            }
        }

        // 慢启动 / 拥塞避免窗口增长
        if ($this->nocwnd === 0 && self::timeDiff($this->sndUna, $prevSndUna) > 0) {
            if ($this->cwnd < $this->rmtWnd) {
                $mss = $this->mss;
                if ($this->cwnd < $this->ssthresh) {
                    $this->cwnd++;
                    $this->incr += $mss;
                } else {
                    if ($this->incr < $mss) {
                        $this->incr = $mss;
                    }
                    $this->incr += intdiv($mss * $mss, $this->incr) + intdiv($mss, 16);
                    if (($this->cwnd + 1) * $mss <= $this->incr) {
                        $this->cwnd = $mss > 0
                            ? intdiv($this->incr + $mss - 1, $mss)
                            : ($this->incr + $mss - 1);
                    }
                }
                if ($this->cwnd > $this->rmtWnd) {
                    $this->cwnd = $this->rmtWnd;
                    $this->incr = $this->rmtWnd * $mss;
                }
            }
        }

        // 触发立即刷新（UNA 推进 / 快速重传 / ACK 达到单 MTU / ackNoDelay）
        if ($flushSegments !== 0) {
            $this->flush(self::FLUSH_FULL);
        } elseif (count($this->ackList) >= intdiv($this->mtu, self::IKCP_OVERHEAD)) {
            $this->flush(self::FLUSH_ACKONLY);
        } elseif ($ackNoDelay && $this->ackList !== []) {
            $this->flush(self::FLUSH_ACKONLY);
        }

        return 0;
    }

    /**
     * 刷新待发 ACK、窗口探测、新数据分段与超时/快速重传分段。
     * 返回建议的下次刷新延迟（毫秒）。
     */
    public function flush(int $flushType = self::FLUSH_FULL): int
    {
        $wnd = $this->wndUnused() & 0xFFFF;
        $una = $this->rcvNxt;
        $conv = $this->conv;
        $buffer = '';
        $outSegs = 0;

        // 阶段 1：刷新待发 ACK 列表
        if ($flushType === self::FLUSH_ACKONLY || $flushType === self::FLUSH_FULL) {
            $ackCount = count($this->ackList);
            for ($i = 0; $i < $ackCount; $i++) {
                [$ackSn, $ackTs] = $this->ackList[$i];
                if (strlen($buffer) + self::IKCP_OVERHEAD > $this->mtu) {
                    ($this->output)($buffer);
                    $buffer = '';
                }
                if (self::timeDiff($ackSn, $this->rcvNxt) >= 0 || $i === $ackCount - 1) {
                    $buffer .= pack('VCCvVVVV', $conv, KcpCodec::CMD_ACK, 0, $wnd, $ackTs, $ackSn, $una, 0);
                    $outSegs++;
                }
            }
            $this->ackList = [];
        }

        // 阶段 2：对端接收窗口为 0 时的指数退避探测
        if ($this->rmtWnd === 0) {
            $current = $this->currentMs();
            if ($this->probeWait === 0) {
                $this->probeWait = self::IKCP_PROBE_INIT;
                $this->tsProbe = self::u32($current + $this->probeWait);
            } elseif (self::timeDiff($current, $this->tsProbe) >= 0) {
                if ($this->probeWait < self::IKCP_PROBE_INIT) {
                    $this->probeWait = self::IKCP_PROBE_INIT;
                }
                $this->probeWait += intdiv($this->probeWait, 2);
                if ($this->probeWait > self::IKCP_PROBE_LIMIT) {
                    $this->probeWait = self::IKCP_PROBE_LIMIT;
                }
                $this->tsProbe = self::u32($current + $this->probeWait);
                $this->probe |= self::IKCP_ASK_SEND;
            }
        } else {
            $this->tsProbe = 0;
            $this->probeWait = 0;
        }

        // 阶段 3：发送 WASK / WINS 窗口探测控制帧
        if (($this->probe & self::IKCP_ASK_SEND) !== 0) {
            if (strlen($buffer) + self::IKCP_OVERHEAD > $this->mtu) {
                ($this->output)($buffer);
                $buffer = '';
            }
            $buffer .= pack('VCCvVVVV', $conv, KcpCodec::CMD_WASK, 0, $wnd, 0, 0, $una, 0);
            $outSegs++;
        }

        if (($this->probe & self::IKCP_ASK_TELL) !== 0) {
            if (strlen($buffer) + self::IKCP_OVERHEAD > $this->mtu) {
                ($this->output)($buffer);
                $buffer = '';
            }
            $buffer .= pack('VCCvVVVV', $conv, KcpCodec::CMD_WINS, 0, $wnd, 0, 0, $una, 0);
            $outSegs++;
        }
        $this->probe = 0;

        // 阶段 4：在有效发送窗口内将待发队列分段移入在途缓冲区
        $cwnd = min($this->sndWnd, $this->rmtWnd);
        if ($this->nocwnd === 0) {
            $cwnd = min($this->cwnd, $cwnd);
        }

        $newSegsCount = 0;
        while ($this->sndQueueHead < $this->sndQueueTail) {
            if (self::timeDiff($this->sndNxt, self::u32($this->sndUna + $cwnd)) >= 0) {
                break;
            }
            $newSeg = $this->sndQueue[$this->sndQueueHead];
            unset($this->sndQueue[$this->sndQueueHead]);
            $this->sndQueueHead++;

            $newSeg->conv = $conv;
            $newSeg->cmd = KcpCodec::CMD_PUSH;
            $newSeg->sn = $this->sndNxt;
            $this->sndBuf[$this->sndBufTail++] = $newSeg;
            $this->sndNxt = self::u32($this->sndNxt + 1);
            $newSegsCount++;
        }
        if ($this->sndQueueHead === $this->sndQueueTail) {
            $this->sndQueue = [];
            $this->sndQueueHead = 0;
            $this->sndQueueTail = 0;
        }

        $resent = $this->fastresend > 0 ? $this->fastresend : 0xFFFFFFFF;

        // 阶段 5：扫描在途缓冲区，执行首传、快速重传、早重传与超时重传
        $current = $this->currentMs();
        $change = 0;
        $lostSegs = 0;
        $fastRetransSegs = 0;
        $earlyRetransSegs = 0;
        $nextUpdate = $this->interval;

        if ($flushType === self::FLUSH_FULL) {
            for ($i = $this->sndBufHead; $i < $this->sndBufTail; $i++) {
                $seg = $this->sndBuf[$i];
                if ($seg->acked === 1) {
                    continue;
                }
                $needsend = false;
                if ($seg->xmit === 0) {
                    // 首次发送
                    $needsend = true;
                    $seg->rto = $this->rxRto;
                    $seg->resendts = self::u32($current + $seg->rto);
                } elseif ($seg->fastack >= $resent && $seg->fastack !== 0xFFFFFFFF) {
                    // 达到快速重传跳过次数
                    $needsend = true;
                    $seg->fastack = 0xFFFFFFFF;
                    $seg->rto = $this->rxRto;
                    $seg->resendts = self::u32($current + $seg->rto);
                    $change++;
                    $fastRetransSegs++;
                } elseif ($seg->fastack > 0 && $seg->fastack !== 0xFFFFFFFF && $newSegsCount === 0) {
                    // 无新数据时的早重传（Early Retransmit）
                    $needsend = true;
                    $seg->fastack = 0xFFFFFFFF;
                    $seg->rto = $this->rxRto;
                    $seg->resendts = self::u32($current + $seg->rto);
                    $change++;
                    $earlyRetransSegs++;
                } elseif (self::timeDiff($current, $seg->resendts) >= 0) {
                    // 超时重传（nodelay 模式按 1.5x 线性退避，常规模式按 2x 退避）
                    $needsend = true;
                    if ($this->nodelay === 0) {
                        $seg->rto += $this->rxRto;
                    } else {
                        $seg->rto += intdiv($this->rxRto, 2);
                    }
                    $seg->fastack = 0;
                    $seg->resendts = self::u32($current + $seg->rto);
                    $lostSegs++;
                }

                if ($needsend) {
                    $current = $this->currentMs();
                    $seg->xmit++;
                    $seg->ts = $current;
                    $seg->wnd = $wnd;
                    $seg->una = $una;

                    $segData = $seg->data;
                    $segDataLen = strlen($segData);
                    if (strlen($buffer) + self::IKCP_OVERHEAD + $segDataLen > $this->mtu && $buffer !== '') {
                        ($this->output)($buffer);
                        $buffer = '';
                    }
                    $buffer .= pack(
                        'VCCvVVVV',
                        $seg->conv,
                        $seg->cmd,
                        $seg->frg,
                        $wnd,
                        $current,
                        $seg->sn,
                        $una,
                        $segDataLen
                    ) . $segData;
                    $outSegs++;

                    if ($seg->xmit >= $this->deadLink) {
                        $this->state = 0xFFFFFFFF;
                    }
                }

                $rtoRemain = self::timeDiff($seg->resendts, $current);
                if ($rtoRemain > 0 && $rtoRemain < $nextUpdate) {
                    $nextUpdate = $rtoRemain;
                }
            }
        }

        // 阶段 6：更新统计计数与拥塞窗口
        $this->outSegs += $outSegs;
        $this->lostSegs += $lostSegs;
        $this->fastRetransSegs += $fastRetransSegs;
        $this->earlyRetransSegs += $earlyRetransSegs;
        $this->retransSegs += $lostSegs + $fastRetransSegs + $earlyRetransSegs;

        if ($this->nocwnd === 0) {
            if ($change > 0) {
                $inflight = self::u32($this->sndNxt - $this->sndUna);
                $this->ssthresh = max(intdiv($inflight, 2), self::IKCP_THRESH_MIN);
                $this->cwnd = $this->ssthresh + ($resent === 0xFFFFFFFF ? 0 : $resent);
                $this->incr = $this->cwnd * $this->mss;
            }
            if ($lostSegs > 0) {
                $this->ssthresh = max(intdiv($cwnd, 2), self::IKCP_THRESH_MIN);
                $this->cwnd = 1;
                $this->incr = $this->mss;
            }
            if ($this->cwnd < 1) {
                $this->cwnd = 1;
                $this->incr = $this->mss;
            }
        }

        if ($buffer !== '') {
            ($this->output)($buffer);
        }

        return $nextUpdate;
    }

    /** 周期推进状态机（兼容标准 ikcp_update 调用方式） */
    public function update(): void
    {
        $current = $this->currentMs();
        if (!$this->updated) {
            $this->updated = true;
            $this->tsFlush = $current;
        }

        $slap = self::timeDiff($current, $this->tsFlush);
        if ($slap >= 10000 || $slap < -10000) {
            $this->tsFlush = $current;
            $slap = 0;
        }

        if ($slap >= 0) {
            $this->tsFlush = self::u32($this->tsFlush + $this->interval);
            if (self::timeDiff($current, $this->tsFlush) >= 0) {
                $this->tsFlush = self::u32($current + $this->interval);
            }
            $this->flush(self::FLUSH_FULL);
        }
    }

    /** 计算下一次需要调用 update() 的目标毫秒时间戳 */
    public function check(): int
    {
        $current = $this->currentMs();
        if (!$this->updated) {
            return $current;
        }

        $tsFlush = $this->tsFlush;
        $slap = self::timeDiff($current, $tsFlush);
        if ($slap >= 10000 || $slap < -10000) {
            $tsFlush = $current;
        }
        if (self::timeDiff($current, $tsFlush) >= 0) {
            return $current;
        }

        $tmFlush = self::timeDiff($tsFlush, $current);
        $tmPacket = 0x7FFFFFFF;

        for ($i = $this->sndBufHead; $i < $this->sndBufTail; $i++) {
            $seg = $this->sndBuf[$i];
            if ($seg->acked === 1) {
                continue;
            }
            $diff = self::timeDiff($seg->resendts, $current);
            if ($diff <= 0) {
                return $current;
            }
            if ($diff < $tmPacket) {
                $tmPacket = $diff;
            }
        }

        $minimal = min($tmPacket, $tmFlush, $this->interval);
        return self::u32($current + $minimal);
    }

    private function currentMs(): int
    {
        return ($this->clock)() & 0xFFFFFFFF;
    }

    /** 计算本端当前剩余可通告的接收窗口 */
    private function wndUnused(): int
    {
        $qLen = $this->rcvQueueTail - $this->rcvQueueHead;
        return $qLen < $this->rcvWnd ? ($this->rcvWnd - $qLen) : 0;
    }

    /** 将 rcvBuf 中从 rcvNxt 起连续到达的分段移入 rcvQueue */
    private function promoteRecvBuf(): void
    {
        while (isset($this->rcvBuf[$this->rcvNxt]) && ($this->rcvQueueTail - $this->rcvQueueHead) < $this->rcvWnd) {
            $this->rcvQueue[$this->rcvQueueTail++] = $this->rcvBuf[$this->rcvNxt];
            unset($this->rcvBuf[$this->rcvNxt]);
            $this->rcvNxt = self::u32($this->rcvNxt + 1);
        }
    }

    /** 将收到的 PUSH 分段放入乱序暂存区，返回是否为重复包 */
    private function parseData(int $sn, int $frg, int $ts, string $payload): bool
    {
        if (self::timeDiff($sn, self::u32($this->rcvNxt + $this->rcvWnd)) >= 0
            || self::timeDiff($sn, $this->rcvNxt) < 0) {
            return true;
        }

        $repeat = false;
        if (!isset($this->rcvBuf[$sn])) {
            $this->rcvBuf[$sn] = new KcpSegment(0, $frg, $payload, $sn, $ts);
        } else {
            $repeat = true;
        }

        $this->promoteRecvBuf();
        return $repeat;
    }

    /** 根据对端累计确认号 una 清理在途发送缓冲区头部 */
    private function parseUna(int $una): int
    {
        $count = 0;
        while ($this->sndBufHead < $this->sndBufTail) {
            $seg = $this->sndBuf[$this->sndBufHead];
            if (self::timeDiff($una, $seg->sn) > 0) {
                if ($seg->acked === 0) {
                    $this->queuedSendBytes -= strlen($seg->data);
                }
                unset($this->sndBuf[$this->sndBufHead]);
                $this->sndBufHead++;
                $count++;
            } else {
                break;
            }
        }
        if ($this->sndBufHead === $this->sndBufTail) {
            $this->sndBuf = [];
            $this->sndBufHead = 0;
            $this->sndBufTail = 0;
        }
        return $count;
    }

    /** 更新最早未确认序号 sndUna */
    private function shrinkBuf(): void
    {
        if ($this->sndBufHead < $this->sndBufTail) {
            $this->sndUna = $this->sndBuf[$this->sndBufHead]->sn;
        } else {
            $this->sndUna = $this->sndNxt;
        }
    }

    /** 标记指定序号 sn 已被单独 ACK 并提前释放其负载字符串 */
    private function parseAck(int $sn): void
    {
        if (self::timeDiff($sn, $this->sndUna) < 0 || self::timeDiff($sn, $this->sndNxt) >= 0) {
            return;
        }

        for ($i = $this->sndBufHead; $i < $this->sndBufTail; $i++) {
            $seg = $this->sndBuf[$i];
            $segSn = $seg->sn;
            if ($sn === $segSn) {
                if ($seg->acked === 0) {
                    $this->queuedSendBytes -= strlen($seg->data);
                    $seg->acked = 1;
                    $seg->data = '';
                }
                break;
            }
            if (self::timeDiff($sn, $segSn) < 0) {
                break;
            }
        }
    }

    /** 累计被后续 ACK 越过的分段计数，达到阈值时触发快速重传 */
    private function parseFastack(int $sn, int $ts): int
    {
        if (self::timeDiff($sn, $this->sndUna) < 0 || self::timeDiff($sn, $this->sndNxt) >= 0) {
            return 0;
        }

        $shouldFastAck = 0;
        for ($i = $this->sndBufHead; $i < $this->sndBufTail; $i++) {
            $seg = $this->sndBuf[$i];
            $segSn = $seg->sn;
            if (self::timeDiff($sn, $segSn) < 0) {
                break;
            }
            if ($sn !== $segSn && self::timeDiff($seg->ts, $ts) <= 0) {
                if ($seg->fastack !== 0xFFFFFFFF) {
                    $seg->fastack++;
                    if ($this->fastresend > 0 && $seg->fastack >= $this->fastresend) {
                        $shouldFastAck = 1;
                    }
                }
            }
        }
        return $shouldFastAck;
    }

    /** 基于新测得的 RTT 样本平滑更新 SRTT、RTTVAR 与 RTO（RFC 6298 算法） */
    private function updateAck(int $rtt): void
    {
        if ($this->rxSrtt === 0) {
            $this->rxSrtt = $rtt;
            $this->rxRttvar = $rtt >> 1;
        } else {
            $delta = $rtt - $this->rxSrtt;
            $this->rxSrtt += $delta >> 3;
            if ($delta < 0) {
                $delta = -$delta;
            }
            if ($rtt < $this->rxSrtt - $this->rxRttvar) {
                $this->rxRttvar += ($delta - $this->rxRttvar) >> 5;
            } else {
                $this->rxRttvar += ($delta - $this->rxRttvar) >> 2;
            }
        }
        $rto = $this->rxSrtt + max($this->interval, $this->rxRttvar << 2);
        $this->rxRto = min(max($this->rxMinrto, $rto), self::IKCP_RTO_MAX);
    }
}
