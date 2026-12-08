<?php

declare(strict_types=1);

namespace Workerman\Kcp;

/**
 * KCP 协议栈进程/连接级 SNMP 统计指标（对齐 kcp-go/snmp.go）。
 *
 * 采用零热路径额外开销设计：
 * - UDP 线缆收发、解密验签失败、OOB 与会话生命周期由 Worker/Session 直接累加整型字段；
 * - 会话内高频 KCP/FEC 指标保留在 KcpState 与 KcpFec 内部，会话关闭时归并到本对象，
 *   调用 snapshot() 时再实时合并当前活跃会话计数，便于对接 Prometheus 或周期监控日志。
 */
final class KcpSnmp
{
    /** UDP 实际发送总字节数（含加密与 FEC 头） */
    public int $bytesSent = 0;
    /** UDP 实际接收总字节数（含加密与 FEC 头） */
    public int $bytesReceived = 0;
    /** 历史峰值并发活跃会话数 */
    public int $maxConn = 0;
    /** 客户端主动发起的会话总数 */
    public int $activeOpens = 0;
    /** 服务端被动接受的会话总数 */
    public int $passiveOpens = 0;
    /** 当前活跃会话数 */
    public int $currEstab = 0;
    /** 入站报文非法（头截断、无 conv、达到 maxSessions 拒收等）计数 */
    public int $inErrs = 0;
    /** 加密解密失败或 AEAD/CRC32 完整性校验失败计数 */
    public int $inCsumErrors = 0;
    /** KCP 分段解析错误数（conv 错、长度截断、非法指令） */
    public int $kcpInErrors = 0;
    /** UDP 入站报文总数 */
    public int $inPkts = 0;
    /** UDP 出站报文总数 */
    public int $outPkts = 0;
    /** KCP 入站分段总数 */
    public int $inSegs = 0;
    /** KCP 出站分段总数 */
    public int $outSegs = 0;
    /** 应用层收到的有效载荷字节总数 */
    public int $inBytes = 0;
    /** 应用层提交发送的有效载荷字节总数 */
    public int $outBytes = 0;
    /** KCP 总重传分段数（超时 + 快速 + 早重传） */
    public int $retransSegs = 0;
    /** KCP 快速重传分段数 */
    public int $fastRetransSegs = 0;
    /** KCP 早重传分段数 */
    public int $earlyRetransSegs = 0;
    /** KCP 超时丢包重传分段数 */
    public int $lostSegs = 0;
    /** KCP 收到重复分段数 */
    public int $repeatSegs = 0;
    /** FEC 成功恢复的缺失数据分片总数（含因抖动晚到而提前还原的分片，口径对齐 kcp-go） */
    public int $fecRecovered = 0;
    /** FEC 恢复后原数据分片随后迟到的计数（抖动/乱序提前还原；真丢包恢复 ≈ fecRecovered - fecRecoveredLate） */
    public int $fecRecoveredLate = 0;
    /** FEC 矩阵求逆或解码异常次数 */
    public int $fecErrs = 0;
    /** 收到的 FEC 校验分片总数 */
    public int $fecParityShards = 0;
    /** 收发的不可靠 OOB 报文总数 */
    public int $oobPackets = 0;

    /** 记录新建会话并刷新并发峰值 */
    public function recordOpen(bool $passive): void
    {
        if ($passive) {
            $this->passiveOpens++;
        } else {
            $this->activeOpens++;
        }
        $this->currEstab++;
        if ($this->currEstab > $this->maxConn) {
            $this->maxConn = $this->currEstab;
        }
    }

    /**
     * 在会话关闭前将其 KcpState 与 KcpFec 累计指标归并到全局计数，避免断连后指标丢失。
     */
    public function foldClosedSession(KcpSession $session): void
    {
        if ($this->currEstab > 0) {
            $this->currEstab--;
        }

        $state = $session->getState();
        $this->inSegs += $state->inSegs;
        $this->outSegs += $state->outSegs;
        $this->retransSegs += $state->retransSegs;
        $this->fastRetransSegs += $state->fastRetransSegs;
        $this->earlyRetransSegs += $state->earlyRetransSegs;
        $this->lostSegs += $state->lostSegs;
        $this->repeatSegs += $state->repeatSegs;
        $this->kcpInErrors += $state->inErrors;

        $fec = $session->getFecDecoder();
        if ($fec !== null) {
            $this->fecRecovered += $fec->recoveredCount;
            $this->fecRecoveredLate += $fec->recoveredLateCount;
            $this->fecErrs += $fec->fecErrors;
            $this->fecParityShards += $fec->parityReceived;
        }
    }

    /**
     * 导出包含当前所有活跃会话实时计数的完整指标快照数组。
     *
     * @param iterable<KcpSession> $activeSessions 当前尚未关闭的活跃会话集合
     * @return array<string, int>
     */
    public function snapshot(iterable $activeSessions = []): array
    {
        $inSegs = $this->inSegs;
        $outSegs = $this->outSegs;
        $retransSegs = $this->retransSegs;
        $fastRetransSegs = $this->fastRetransSegs;
        $earlyRetransSegs = $this->earlyRetransSegs;
        $lostSegs = $this->lostSegs;
        $repeatSegs = $this->repeatSegs;
        $kcpInErrors = $this->kcpInErrors;
        $fecRecovered = $this->fecRecovered;
        $fecRecoveredLate = $this->fecRecoveredLate;
        $fecErrs = $this->fecErrs;
        $fecParityShards = $this->fecParityShards;

        foreach ($activeSessions as $session) {
            if ($session->isClosed()) {
                continue;
            }
            $state = $session->getState();
            $inSegs += $state->inSegs;
            $outSegs += $state->outSegs;
            $retransSegs += $state->retransSegs;
            $fastRetransSegs += $state->fastRetransSegs;
            $earlyRetransSegs += $state->earlyRetransSegs;
            $lostSegs += $state->lostSegs;
            $repeatSegs += $state->repeatSegs;
            $kcpInErrors += $state->inErrors;

            $fec = $session->getFecDecoder();
            if ($fec !== null) {
                $fecRecovered += $fec->recoveredCount;
                $fecRecoveredLate += $fec->recoveredLateCount;
                $fecErrs += $fec->fecErrors;
                $fecParityShards += $fec->parityReceived;
            }
        }

        return [
            'bytesSent' => $this->bytesSent,
            'bytesReceived' => $this->bytesReceived,
            'maxConn' => $this->maxConn,
            'activeOpens' => $this->activeOpens,
            'passiveOpens' => $this->passiveOpens,
            'currEstab' => $this->currEstab,
            'inErrs' => $this->inErrs,
            'inCsumErrors' => $this->inCsumErrors,
            'kcpInErrors' => $kcpInErrors,
            'inPkts' => $this->inPkts,
            'outPkts' => $this->outPkts,
            'inSegs' => $inSegs,
            'outSegs' => $outSegs,
            'inBytes' => $this->inBytes,
            'outBytes' => $this->outBytes,
            'retransSegs' => $retransSegs,
            'fastRetransSegs' => $fastRetransSegs,
            'earlyRetransSegs' => $earlyRetransSegs,
            'lostSegs' => $lostSegs,
            'repeatSegs' => $repeatSegs,
            'fecRecovered' => $fecRecovered,
            'fecRecoveredLate' => $fecRecoveredLate,
            'fecErrs' => $fecErrs,
            'fecParityShards' => $fecParityShards,
            'oobPackets' => $this->oobPackets,
        ];
    }

    /**
     * 清零累计计数器（保留当前活跃会话数 currEstab，并将 maxConn 重置为当前值）。
     *
     * @param iterable<KcpSession> $activeSessions 若传入活跃会话，同步清零其内部状态机计数
     */
    public function reset(iterable $activeSessions = []): void
    {
        $this->bytesSent = 0;
        $this->bytesReceived = 0;
        $this->maxConn = $this->currEstab;
        $this->activeOpens = 0;
        $this->passiveOpens = 0;
        $this->inErrs = 0;
        $this->inCsumErrors = 0;
        $this->kcpInErrors = 0;
        $this->inPkts = 0;
        $this->outPkts = 0;
        $this->inSegs = 0;
        $this->outSegs = 0;
        $this->inBytes = 0;
        $this->outBytes = 0;
        $this->retransSegs = 0;
        $this->fastRetransSegs = 0;
        $this->earlyRetransSegs = 0;
        $this->lostSegs = 0;
        $this->repeatSegs = 0;
        $this->fecRecovered = 0;
        $this->fecRecoveredLate = 0;
        $this->fecErrs = 0;
        $this->fecParityShards = 0;
        $this->oobPackets = 0;

        foreach ($activeSessions as $session) {
            if ($session->isClosed()) {
                continue;
            }
            $state = $session->getState();
            $state->inSegs = 0;
            $state->outSegs = 0;
            $state->retransSegs = 0;
            $state->fastRetransSegs = 0;
            $state->earlyRetransSegs = 0;
            $state->lostSegs = 0;
            $state->repeatSegs = 0;
            $state->inErrors = 0;

            $fec = $session->getFecDecoder();
            if ($fec !== null) {
                $fec->recoveredCount = 0;
                $fec->recoveredLateCount = 0;
                $fec->fecErrors = 0;
                $fec->parityReceived = 0;
            }
        }
    }
}
