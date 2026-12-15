<?php

declare(strict_types=1);

namespace Workerman\Kcp;

use RuntimeException;
use Throwable;
use function hrtime;
use function intdiv;
use function min;
use function strlen;
use function substr;
use function unpack;

/**
 * 持久化 KCP 会话层，串联 KcpState 状态机、可选 Reed-Solomon FEC、可选加密层、
 * 可靠字节流粘包拆包、不可靠带外通道（OOB）以及收发背压控制。
 */
final class KcpSession
{
    private static int $idRecorder = 0;

    private int $id;
    private int $conv;
    private KcpConfig $config;
    private KcpState $kcp;
    private ?KcpCrypto $crypto;
    private ?KcpFec $fecEncoder = null;
    private ?KcpFec $fecDecoder = null;
    private ?KcpScheduler $scheduler;
    private ?KcpSnmp $snmp;

    /** @var callable(string):void Sends encrypted/raw UDP datagram to peer */
    private $udpSender;

    private ?KcpConnection $connection = null;

    private string $recvBuffer = '';
    private bool $bufferFull = false;
    private bool $closed = false;
    private float $lastActiveAt;

    /** @var ?callable(KcpSession):void Called once when session closes */
    private $onClosed;

    /**
     * @param callable(string):void $udpSender
     * @param ?callable(KcpSession):void $onClosed
     * @param ?callable():int $kcpClockMs Optional deterministic ms clock for tests
     * @param ?KcpSnmp $snmp 可选进程/客户端级 SNMP 统计对象
     */
    public function __construct(
        int $conv,
        KcpConfig $config,
        callable $udpSender,
        ?KcpScheduler $scheduler = null,
        ?callable $onClosed = null,
        ?callable $kcpClockMs = null,
        ?KcpSnmp $snmp = null
    ) {
        $this->id = ++self::$idRecorder;
        $this->conv = $conv & 0xFFFFFFFF;
        $this->config = $config;
        $this->udpSender = $udpSender;
        $this->scheduler = $scheduler;
        $this->onClosed = $onClosed;
        $this->snmp = $snmp;
        $this->crypto = $config->resolveCrypto();
        $this->lastActiveAt = $scheduler ? $scheduler->now() : (hrtime(true) / 1_000_000_000.0);

        if ($config->isFecEnabled()) {
            $this->fecEncoder = new KcpFec($config->dataShards, $config->parityShards, $kcpClockMs);
            $this->fecDecoder = new KcpFec($config->dataShards, $config->parityShards, $kcpClockMs);
        }

        $this->kcp = new KcpState($this->conv, $this->onKcpOutput(...), $kcpClockMs);
        $this->applyConfig();

        if ($this->scheduler !== null) {
            $this->scheduler->register($this);
        }
    }

    private function applyConfig(): void
    {
        $cryptoOverhead = $this->crypto ? $this->crypto->getTotalOverhead() : 0;
        $fecOverhead = $this->fecEncoder !== null ? KcpCodec::FEC_PACKET_HEADER_SIZE : 0;
        $kcpMtu = min(KcpConfig::MAX_PACKET_SIZE, $this->config->mtu) - $cryptoOverhead - $fecOverhead;

        if ($this->kcp->setMtu($kcpMtu) !== 0) {
            throw new RuntimeException("KCP MTU too small after crypto/FEC overhead (effective MTU={$kcpMtu})");
        }

        $this->kcp->setNoDelay(
            $this->config->nodelay ? 1 : 0,
            $this->config->interval,
            $this->config->resend,
            $this->config->nocwnd ? 1 : 0
        );
        $this->kcp->setWndSize($this->config->sndWnd, $this->config->rcvWnd);
        $this->kcp->setStreamMode($this->config->streamMode);
        $this->kcp->setDeadLink($this->config->deadLink);
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getConv(): int
    {
        return $this->conv;
    }

    public function getState(): KcpState
    {
        return $this->kcp;
    }

    public function getConfig(): KcpConfig
    {
        return $this->config;
    }

    public function getFecDecoder(): ?KcpFec
    {
        return $this->fecDecoder;
    }

    public function getFecEncoder(): ?KcpFec
    {
        return $this->fecEncoder;
    }

    public function attachConnection(KcpConnection $connection): void
    {
        $this->connection = $connection;
    }

    public function getConnection(): ?KcpConnection
    {
        return $this->connection;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function getLastActiveAt(): float
    {
        return $this->lastActiveAt;
    }

    public function getRecvBufferSize(): int
    {
        return strlen($this->recvBuffer);
    }

    public function getOobMaxSize(): int
    {
        if ($this->fecEncoder === null) {
            return 0;
        }
        return max(0, $this->kcp->getMtu() - KcpCodec::CONV_SIZE);
    }

    /**
     * 注入原始密文 UDP 报文（客户端及独立测试场景使用）。
     */
    public function inputRawDatagram(string $wire, ?float $now = null): void
    {
        if ($this->closed) {
            return;
        }
        if ($this->snmp !== null) {
            $this->snmp->inPkts++;
            $this->snmp->bytesReceived += strlen($wire);
        }
        $plaintext = $this->crypto !== null ? $this->crypto->decrypt($wire) : $wire;
        if ($plaintext === null) {
            if ($this->snmp !== null) {
                $this->snmp->inCsumErrors++;
            }
            return;
        }
        $this->inputPlaintext($plaintext, $now);
    }

    /**
     * 注入已解密的明文报文（服务端 KcpWorker 解密并分流后直接调用）。
     */
    public function inputPlaintext(string $plaintext, ?float $now = null, ?int $fecFlag = null): void
    {
        if ($this->closed || strlen($plaintext) < KcpCodec::MIN_PLAINTEXT) {
            return;
        }

        $this->lastActiveAt = $now ?? ($this->scheduler ? $this->scheduler->now() : (hrtime(true) / 1_000_000_000.0));
        $fecFlag ??= unpack('v', $plaintext, 4)[1];

        // OOB path: bypasses KCP reliable stream, refreshes session liveness
        if ($fecFlag === KcpCodec::FEC_TYPE_OOB) {
            $oobConv = unpack('V', $plaintext, KcpCodec::FEC_PACKET_HEADER_SIZE)[1];
            if ($oobConv !== $this->conv) {
                return;
            }
            if ($this->snmp !== null) {
                $this->snmp->oobPackets++;
            }
            $oobPayload = substr($plaintext, KcpCodec::OOB_HEADER_SIZE);
            $this->dispatchOob($oobPayload);
            return;
        }

        if ($fecFlag === KcpCodec::FEC_TYPE_DATA || $fecFlag === KcpCodec::FEC_TYPE_PARITY) {
            if (strlen($plaintext) < KcpCodec::FEC_PACKET_HEADER_SIZE) {
                return;
            }
            if ($this->fecDecoder === null) {
                $this->fecDecoder = new KcpFec(1, 1);
            }
            if ($fecFlag === KcpCodec::FEC_TYPE_DATA) {
                $this->kcp->input(substr($plaintext, KcpCodec::FEC_PACKET_HEADER_SIZE), KcpState::PACKET_REGULAR, $this->config->ackNoDelay);
            }
            $recovered = $this->fecDecoder->decode($plaintext);
            foreach ($recovered as $kcpPkt) {
                $this->kcp->input($kcpPkt, KcpState::PACKET_FEC, $this->config->ackNoDelay);
            }
        } else {
            $this->kcp->input($plaintext, KcpState::PACKET_REGULAR, $this->config->ackNoDelay);
        }

        $this->drainRecvStream();
        $this->checkBufferDrain();

        if (!$this->closed && !$this->kcp->isIdle() && $this->scheduler !== null) {
            $this->scheduler->schedule($this, $this->kcp->getInterval());
        }
    }

    /**
     * 通过可靠 KCP 字节流发送应用层数据（可选经 Workerman Protocol 编码）。
     *
     * @return ?bool true 已入队，false 已关闭或触发背压丢弃，null 协议编码为空串
     */
    public function send(mixed $data, bool $raw = false): ?bool
    {
        if ($this->closed) {
            return false;
        }

        $payload = $data;
        $protocol = $this->resolveProtocol();
        if (!$raw && $protocol !== null) {
            $payload = $protocol::encode($data, $this->connection);
            if ($payload === '') {
                return null;
            }
        }

        if (!is_string($payload)) {
            $payload = (string)$payload;
        }
        $len = strlen($payload);
        if ($len === 0) {
            return true;
        }

        if ($this->kcp->getQueuedSendBytes() + $len > $this->config->maxSendBufferSize) {
            $this->triggerBufferFull();
            return false;
        }

        // 流模式由 KcpState 一次切分最多 255 个分段，避免逐 MSS 重复切片。
        // 非流模式保持原有的单段消息边界。
        $batch = $this->kcp->getMss() * ($this->config->streamMode ? 255 : 1);
        for ($offset = 0; $offset < $len; $offset += $batch) {
            if ($this->kcp->send($len <= $batch ? $payload : substr($payload, $offset, $batch)) < 0) {
                return false;
            }
        }

        if ($this->snmp !== null) {
            $this->snmp->outBytes += $len;
        }

        $this->lastActiveAt = $this->scheduler ? $this->scheduler->now() : (hrtime(true) / 1_000_000_000.0);

        if (!$this->config->writeDelay || $this->kcp->waitSnd() >= $this->kcp->getSndWnd()) {
            $this->kcp->flush(KcpState::FLUSH_FULL);
        }

        if (!$this->closed && !$this->kcp->isIdle() && $this->scheduler !== null) {
            $this->scheduler->schedule($this, $this->kcp->getInterval());
        }

        return true;
    }

    /**
     * 发送不可靠带外报文（绕过 KCP 队列直发 UDP，需开启 FEC，与 kcp-go SendOOB 兼容）。
     */
    public function sendOob(string $payload): bool
    {
        if ($this->closed) {
            return false;
        }
        if ($this->fecEncoder === null) {
            throw new RuntimeException('OOB requires FEC to be enabled');
        }
        if (strlen($payload) > $this->getOobMaxSize()) {
            throw new RuntimeException('OOB payload exceeds max size (' . $this->getOobMaxSize() . ' bytes)');
        }

        $pkt = KcpFec::encodeOob($this->conv, $payload);
        $wire = $this->crypto !== null ? $this->crypto->encrypt($pkt) : $pkt;
        if ($this->snmp !== null) {
            $this->snmp->oobPackets++;
            $this->snmp->outPkts++;
            $this->snmp->bytesSent += strlen($wire);
        }
        $this->lastActiveAt = $this->scheduler ? $this->scheduler->now() : (hrtime(true) / 1_000_000_000.0);
        ($this->udpSender)($wire);
        return true;
    }

    /**
     * 调度器到期回调：推进本会话一次 KCP 刷新与断链检测。
     * 返回下次建议延迟（ms），空闲或关闭时返回 null 让调度器休眠。
     */
    public function flushTick(): ?int
    {
        if ($this->closed) {
            return null;
        }

        $nextMs = $this->kcp->flush(KcpState::FLUSH_FULL);

        if ($this->kcp->isDeadLink()) {
            $this->dispatchError(new RuntimeException("KCP dead link reached (conv={$this->conv})"));
            $this->close();
            return null;
        }

        $this->checkBufferDrain();

        if ($this->kcp->isIdle()) {
            return null;
        }

        return max(1, $nextMs);
    }

    /**
     * 关闭会话并主动清理所有回调/闭包/状态机引用，打破循环引用确保常驻进程零内存泄漏。
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->recvBuffer = '';

        $scheduler = $this->scheduler;
        $this->scheduler = null;
        if ($scheduler !== null) {
            $scheduler->unregister($this);
        }

        $onClosed = $this->onClosed;
        $this->onClosed = null;
        if ($onClosed !== null) {
            $onClosed($this);
        }

        $connection = $this->connection;
        $this->connection = null;
        if ($connection !== null) {
            $connection->handleSessionClosed();
        }

        // 关闭前将本会话 KCP/FEC 累计指标归并到全局 SNMP，避免断连后统计丢失
        $snmp = $this->snmp;
        $this->snmp = null;
        if ($snmp !== null) {
            $snmp->foldClosedSession($this);
        }

        // Break object/closure reference cycles so PHP refcounting frees memory immediately
        $this->udpSender = null;
        $this->fecEncoder = null;
        $this->fecDecoder = null;
        $this->kcp->release();
    }

    private function onKcpOutput(string $kcpPacket): void
    {
        if ($this->closed || strlen($kcpPacket) < KcpCodec::OVERHEAD) {
            return;
        }

        if ($this->fecEncoder !== null) {
            $encoded = $this->fecEncoder->encode($kcpPacket, KcpFec::MAX_ENCODE_LATENCY_MS);
            $wire = $this->crypto !== null ? $this->crypto->encrypt($encoded['data']) : $encoded['data'];
            if ($this->snmp !== null) {
                $this->snmp->outPkts++;
                $this->snmp->bytesSent += strlen($wire);
            }
            ($this->udpSender)($wire);

            foreach ($encoded['parity'] as $parityPkt) {
                $parityWire = $this->crypto !== null ? $this->crypto->encrypt($parityPkt) : $parityPkt;
                if ($this->snmp !== null) {
                    $this->snmp->outPkts++;
                    $this->snmp->bytesSent += strlen($parityWire);
                }
                ($this->udpSender)($parityWire);
            }
            return;
        }

        $wire = $this->crypto !== null ? $this->crypto->encrypt($kcpPacket) : $kcpPacket;
        if ($this->snmp !== null) {
            $this->snmp->outPkts++;
            $this->snmp->bytesSent += strlen($wire);
        }
        ($this->udpSender)($wire);
    }

    /**
     * 从 KCP 可靠流读取就绪数据并执行应用层粘包/拆包，完整包通过 onMessage 投递给业务层。
     */
    private function drainRecvStream(): void
    {
        $appended = false;
        while (($chunk = $this->kcp->recv()) !== null) {
            if ($chunk === '') {
                continue;
            }
            if ($this->snmp !== null) {
                $this->snmp->inBytes += strlen($chunk);
            }
            $this->recvBuffer .= $chunk;
            $appended = true;
            if (strlen($this->recvBuffer) > $this->config->maxRecvBufferSize) {
                $this->dispatchError(new RuntimeException(
                    "KCP receive buffer exceeded limit ({$this->config->maxRecvBufferSize} bytes)"
                ));
                $this->close();
                return;
            }
        }

        if (!$appended || $this->recvBuffer === '' || $this->closed) {
            return;
        }

        $protocol = $this->resolveProtocol();
        if ($protocol === null) {
            $data = $this->recvBuffer;
            $this->recvBuffer = '';
            $this->dispatchMessage($data);
            return;
        }

        while ($this->recvBuffer !== '' && !$this->closed) {
            $pkgLen = $protocol::input($this->recvBuffer, $this->connection);
            if ($pkgLen === 0) {
                break;
            }
            if ($pkgLen < 0 || $pkgLen > $this->config->maxRecvBufferSize) {
                $this->dispatchError(new RuntimeException("Invalid application frame length: {$pkgLen}"));
                $this->close();
                return;
            }
            $bufLen = strlen($this->recvBuffer);
            if ($bufLen < $pkgLen) {
                break;
            }

            if ($pkgLen === $bufLen) {
                $package = $this->recvBuffer;
                $this->recvBuffer = '';
            } else {
                $package = substr($this->recvBuffer, 0, $pkgLen);
                $this->recvBuffer = substr($this->recvBuffer, $pkgLen);
            }
            $decoded = $protocol::decode($package, $this->connection);
            if ($decoded === false) {
                continue;
            }
            $this->dispatchMessage($decoded);
        }
    }

    private function resolveProtocol(): ?string
    {
        if ($this->connection !== null) {
            return $this->connection->protocol;
        }
        return $this->config->protocol;
    }

    private function dispatchMessage(mixed $message): void
    {
        $cb = $this->connection?->onMessage;
        if ($cb === null) {
            return;
        }
        try {
            $cb($this->connection, $message);
        } catch (Throwable $e) {
            $this->dispatchError($e);
        }
    }

    private function dispatchOob(string $payload): void
    {
        $cb = $this->connection?->onOob;
        if ($cb === null) {
            return;
        }
        try {
            $cb($this->connection, $payload);
        } catch (Throwable $e) {
            $this->dispatchError($e);
        }
    }

    private function dispatchError(Throwable $e): void
    {
        if ($this->connection !== null) {
            $this->connection->dispatchError($e);
        }
    }

    private function triggerBufferFull(): void
    {
        if ($this->bufferFull) {
            return;
        }
        $this->bufferFull = true;
        $cb = $this->connection?->onBufferFull;
        if ($cb !== null) {
            try {
                $cb($this->connection);
            } catch (Throwable $e) {
                $this->dispatchError($e);
            }
        }
    }

    private function checkBufferDrain(): void
    {
        if (!$this->bufferFull) {
            return;
        }
        if ($this->kcp->getQueuedSendBytes() < intdiv($this->config->maxSendBufferSize, 2)) {
            $this->bufferFull = false;
            $cb = $this->connection?->onBufferDrain;
            if ($cb !== null) {
                try {
                    $cb($this->connection);
                } catch (Throwable $e) {
                    $this->dispatchError($e);
                }
            }
        }
    }
}
