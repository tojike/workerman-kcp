<?php

declare(strict_types=1);

namespace Workerman\Kcp;

use InvalidArgumentException;
use Workerman\Protocols\Frame;

/**
 * KCP 会话、服务端 Worker 与客户端通用的不可变风格配置对象。
 */
final class KcpConfig
{
    /** 单 UDP 报文安全上限（1500 MTU 减去 IP/UDP 头） */
    public const MAX_PACKET_SIZE = 1472;
    /** 默认 KCP MTU（字节） */
    public const DEFAULT_MTU = 1400;

    public int $mtu = self::DEFAULT_MTU;
    /** 发送窗口大小（分段数） */
    public int $sndWnd = 128;
    /** 接收窗口大小（分段数） */
    public int $rcvWnd = 128;

    /** 是否启用无延迟模式（更快 RTO 退避与更小最小 RTO） */
    public bool $nodelay = true;
    /** 内部刷新周期（毫秒，范围 10~5000） */
    public int $interval = 20;
    /** 快速重传触发的越序确认次数（0 关闭，常用 2） */
    public int $resend = 2;
    /** 是否关闭拥塞控制（公网建议 false，内网/游戏可按需开启） */
    public bool $nocwnd = false;

    /** 流模式开关（true 合并发送字节流，false 保留消息分片边界） */
    public bool $streamMode = true;
    /** 收到数据包后是否立即回 ACK（降低延迟但增加小包数量） */
    public bool $ackNoDelay = false;
    /** 是否延迟合并发包至下个刷新周期（false 表示 send 后立即 flush） */
    public bool $writeDelay = false;
    /** 单包连续重传达到该次数后判定断链 */
    public int $deadLink = KcpState::IKCP_DEADLINK;

    /** FEC 数据分片数（与 parityShards 同时大于 0 时启用） */
    public int $dataShards = 0;
    /** FEC 校验分片数 */
    public int $parityShards = 0;

    /** 加密模式：none / aes-gcm / aes-cfb / xor */
    public string $cryptoMode = KcpCrypto::MODE_NONE;
    /** 加密原始密钥字节串 */
    public string $cryptoKey = '';
    /** 复用的加密器实例（避免每次建连重复派生密钥表） */
    public ?KcpCrypto $crypto = null;

    /** 空闲会话超时回收时间（秒，0 表示不回收） */
    public float $idleTimeout = 30.0;

    /** 单连接接收应用层拆包缓冲区上限（字节），超出自动断连 */
    public int $maxRecvBufferSize = 1048576;

    /** 单连接发送待确认队列上限（字节），超出触发 onBufferFull 背压 */
    public int $maxSendBufferSize = 1048576;

    /** 单次可读事件最多批量排空的 UDP 报文数 */
    public int $maxReadBatch = 64;

    /** 调度器单次唤醒最多刷新的会话数（防止单 tick 饥饿 I/O） */
    public int $maxTickSessions = 256;

    /** 通配符监听时是否通过 IP_PKTINFO/IPV6_PKTINFO 保持原目的 IP/网卡回包 */
    public bool $preserveLocalAddress = true;

    /** 平台不支持通配符 PKTINFO 时是否启动即报错，避免多网卡错源回包 */
    public bool $strictLocalAddress = true;

    /** 单 Worker 最大并发活跃会话数（0 为不限），防止 UDP 洪泛导致 OOM */
    public int $maxSessions = 10000;

    /** UDP 内核接收缓冲区大小（SO_RCVBUF，字节，0 表示使用系统默认） */
    public int $readBufferSize = 0;

    /** UDP 内核发送缓冲区大小（SO_SNDBUF，字节，0 表示使用系统默认） */
    public int $writeBufferSize = 0;

    /** DiffServ QoS 优先级标记 DSCP（0~63，0 表示不设置；如 EF=46） */
    public int $dscp = 0;

    /** 默认应用层粘包拆包协议类（null 表示裸可靠字节流） */
    public ?string $protocol = Frame::class;

    public function setNoDelay(bool|int $nodelay = true, int $interval = 20, int $resend = 2, bool|int $nc = false): self
    {
        $this->nodelay = (bool)$nodelay;
        $this->interval = max(10, min(5000, $interval));
        $this->resend = max(0, $resend);
        $this->nocwnd = (bool)$nc;
        return $this;
    }

    public function setWindowSize(int $sndWnd, int $rcvWnd): self
    {
        if ($sndWnd <= 0 || $rcvWnd <= 0) {
            throw new InvalidArgumentException('Window sizes must be positive');
        }
        $this->sndWnd = $sndWnd;
        $this->rcvWnd = $rcvWnd;
        return $this;
    }

    public function setMtu(int $mtu): self
    {
        if ($mtu <= KcpCodec::OVERHEAD) {
            throw new InvalidArgumentException('MTU must be greater than KCP overhead');
        }
        $this->mtu = min(self::MAX_PACKET_SIZE, $mtu);
        return $this;
    }

    public function setStreamMode(bool $enable): self
    {
        $this->streamMode = $enable;
        return $this;
    }

    public function setAckNoDelay(bool $enable): self
    {
        $this->ackNoDelay = $enable;
        return $this;
    }

    public function setWriteDelay(bool $enable): self
    {
        $this->writeDelay = $enable;
        return $this;
    }

    public function setFec(int $dataShards, int $parityShards): self
    {
        if ($dataShards === 0 && $parityShards === 0) {
            $this->dataShards = 0;
            $this->parityShards = 0;
            return $this;
        }
        if ($dataShards <= 0 || $parityShards <= 0 || ($dataShards + $parityShards) > 256) {
            throw new InvalidArgumentException('FEC requires dataShards > 0, parityShards > 0, total <= 256');
        }
        $this->dataShards = $dataShards;
        $this->parityShards = $parityShards;
        return $this;
    }

    public function setCrypto(string $mode, string $key = ''): self
    {
        $this->cryptoMode = $mode;
        $this->cryptoKey = $key;
        $this->crypto = $mode === KcpCrypto::MODE_NONE ? null : KcpCrypto::create($mode, $key);
        return $this;
    }

    public function setCryptoInstance(?KcpCrypto $crypto): self
    {
        $this->crypto = $crypto;
        $this->cryptoMode = $crypto ? $crypto->getMode() : KcpCrypto::MODE_NONE;
        return $this;
    }

    public function setIdleTimeout(float $seconds): self
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('Idle timeout must be >= 0');
        }
        $this->idleTimeout = $seconds;
        return $this;
    }

    public function setBufferLimits(int $maxRecvBytes, int $maxSendBytes): self
    {
        if ($maxRecvBytes <= 0 || $maxSendBytes <= 0) {
            throw new InvalidArgumentException('Buffer limits must be positive');
        }
        $this->maxRecvBufferSize = $maxRecvBytes;
        $this->maxSendBufferSize = $maxSendBytes;
        return $this;
    }

    public function setMaxSessions(int $maxSessions): self
    {
        if ($maxSessions < 0) {
            throw new InvalidArgumentException('Max sessions must be >= 0');
        }
        $this->maxSessions = $maxSessions;
        return $this;
    }

    /** 设置 UDP 套接字内核接收缓冲区大小（SO_RCVBUF，字节，0 保持默认） */
    public function setReadBuffer(int $bytes): self
    {
        if ($bytes < 0) {
            throw new InvalidArgumentException('Read buffer size must be >= 0');
        }
        $this->readBufferSize = $bytes;
        return $this;
    }

    /** 设置 UDP 套接字内核发送缓冲区大小（SO_SNDBUF，字节，0 保持默认） */
    public function setWriteBuffer(int $bytes): self
    {
        if ($bytes < 0) {
            throw new InvalidArgumentException('Write buffer size must be >= 0');
        }
        $this->writeBufferSize = $bytes;
        return $this;
    }

    /** 设置 IPv4/IPv6 DSCP QoS 值（0~63，如 EF=46；0 保持默认） */
    public function setDscp(int $dscp): self
    {
        if ($dscp < 0 || $dscp > 63) {
            throw new InvalidArgumentException('DSCP must be in range 0..63');
        }
        $this->dscp = $dscp;
        return $this;
    }

    public function setProtocol(?string $protocol): self
    {
        $this->protocol = $protocol;
        return $this;
    }

    public function resolveCrypto(): ?KcpCrypto
    {
        if ($this->crypto !== null) {
            return $this->crypto;
        }
        if ($this->cryptoMode === KcpCrypto::MODE_NONE || $this->cryptoMode === '') {
            return null;
        }
        $this->crypto = KcpCrypto::create($this->cryptoMode, $this->cryptoKey);
        return $this->crypto;
    }

    public function isFecEnabled(): bool
    {
        return $this->dataShards > 0 && $this->parityShards > 0;
    }
}
