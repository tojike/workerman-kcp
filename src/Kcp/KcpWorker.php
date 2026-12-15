<?php

declare(strict_types=1);

namespace Workerman\Kcp;

use RuntimeException;
use Throwable;
use Workerman\Connection\ConnectionInterface;
use Workerman\Events\EventInterface;
use Workerman\Worker;
use function count;
use function explode;
use function str_starts_with;
use function strlen;
use function substr;
use const DIRECTORY_SEPARATOR;

/**
 * 基于 Workerman Worker 扩展的常驻内存 KCP 服务端。
 *
 * 保留 Workerman 标准回调模型（onConnect / onMessage / onClose / onError）并扩展 onOob，
 * 内部整合持久化会话路由、全局单调度器、UDP 批量收包、IPv6/多网卡 PKTINFO 与 SO_REUSEPORT 多进程分片。
 */
class KcpWorker extends Worker
{
    public KcpConfig $kcp;

    /** @var ?callable(KcpConnection, string):void */
    public $onOob = null;

    private ?KcpUdpSocket $udpSocket = null;
    private ?KcpScheduler $scheduler = null;
    private KcpSnmp $snmp;

    /** @var array<string, KcpSession> Session map keyed by (localIp#ifIndex|remoteAddr) or remoteAddr */
    private array $sessions = [];

    /** @var array<int, string> Reverse map sessionId -> sessionKey for O(1) removal on close */
    private array $sessionKeys = [];

    public function __construct(?string $socketName = null, array $socketContext = [])
    {
        $this->kcp = new KcpConfig();
        $this->snmp = new KcpSnmp();

        $explicitProtocol = false;
        if ($socketName !== null) {
            if (str_starts_with($socketName, 'kcp://')) {
                $socketName = 'udp://' . substr($socketName, 6);
            } elseif (!str_starts_with($socketName, 'udp://')) {
                $explicitProtocol = true;
            }
        }

        parent::__construct($socketName, $socketContext);
        $this->transport = 'udp';

        if (!$explicitProtocol) {
            $this->protocol = $this->kcp->protocol;
        }
    }

    public function getScheduler(): ?KcpScheduler
    {
        return $this->scheduler;
    }

    public function getUdpSocket(): ?KcpUdpSocket
    {
        return $this->udpSocket;
    }

    public function getSessionCount(): int
    {
        return count($this->sessions);
    }

    /** 返回本 Worker 进程的 SNMP 统计对象 */
    public function getSnmp(): KcpSnmp
    {
        return $this->snmp;
    }

    /**
     * 导出包含当前所有活跃会话实时计数的 SNMP 指标快照（适合 Prometheus/监控日志）。
     *
     * @return array<string, int>
     */
    public function getSnmpSnapshot(): array
    {
        return $this->snmp->snapshot($this->sessions);
    }

    /** 重置本 Worker 的 SNMP 累计指标 */
    public function resetSnmp(): void
    {
        $this->snmp->reset($this->sessions);
    }

    /** 运行期动态设置监听 UDP 套接字内核接收缓冲区（SO_RCVBUF，字节） */
    public function setReadBuffer(int $bytes): bool
    {
        $this->kcp->setReadBuffer($bytes);
        return $this->udpSocket !== null && $this->udpSocket->setReadBuffer($bytes);
    }

    /** 运行期动态设置监听 UDP 套接字内核发送缓冲区（SO_SNDBUF，字节） */
    public function setWriteBuffer(int $bytes): bool
    {
        $this->kcp->setWriteBuffer($bytes);
        return $this->udpSocket !== null && $this->udpSocket->setWriteBuffer($bytes);
    }

    /** 运行期动态设置监听 UDP 套接字 DiffServ QoS 优先级标记（0~63） */
    public function setDscp(int $dscp): bool
    {
        $this->kcp->setDscp($dscp);
        return $this->udpSocket !== null && $this->udpSocket->setDscp($dscp);
    }

    /**
     * 绑定 UDP 监听套接字，校验多进程 SO_REUSEPORT 配置，按需启用 PKTINFO 并初始化全局调度器。
     */
    public function listen(bool $autoAccept = true): void
    {
        if (!$this->socketName) {
            return;
        }

        if ($this->count > 1 && !$this->reusePort && DIRECTORY_SEPARATOR === '/') {
            throw new RuntimeException(
                'KcpWorker with count > 1 requires $worker->reusePort = true on Linux/BSD to keep each KCP session pinned to one worker process.'
            );
        }

        // Preserve explicit $this->protocol vs $this->kcp->protocol when user sets either
        $this->transport = 'udp';
        parent::listen(false);

        if ($this->mainSocket !== null && $this->udpSocket === null) {
            $this->udpSocket = new KcpUdpSocket(
                $this->mainSocket,
                $this->kcp->preserveLocalAddress,
                $this->kcp->strictLocalAddress,
                false
            );
            $this->udpSocket->applyConfig($this->kcp);
        }

        $this->ensureScheduler(static::$globalEvent);

        if ($autoAccept) {
            $this->resumeAccept();
        }
    }

    /**
     * 手动挂载指定的 EventInterface（适用于不启动 Worker::runAll 的单元测试与集成测试）。
     */
    public function attachEventLoop(EventInterface $eventLoop): void
    {
        static::$globalEvent = $eventLoop;
        $this->ensureScheduler($eventLoop);
        if ($this->mainSocket !== null) {
            $this->resumeAccept();
        }
    }

    /**
     * 可读事件入口：批量读取 UDP 报文、解密校验、路由到对应 KcpSession 并喂入协议栈。
     *
     * @param resource $socket
     */
    public function acceptUdpConnection(mixed $socket): void
    {
        if ($this->udpSocket === null) {
            return;
        }

        $packets = $this->udpSocket->recvBatch($this->kcp->maxReadBatch);
        if ($packets === []) {
            return;
        }

        $crypto = $this->kcp->resolveCrypto();
        $now = $this->scheduler ? $this->scheduler->now() : null;
        $snmp = $this->snmp;

        foreach ($packets as $pkt) {
            $wire = $pkt['data'];
            $snmp->inPkts++;
            $snmp->bytesReceived += strlen($wire);

            $plaintext = $crypto !== null ? $crypto->decrypt($wire) : $wire;
            if ($plaintext === null) {
                $snmp->inCsumErrors++;
                continue;
            }

            $info = KcpCodec::inspectPacket($plaintext);
            if (!$info['valid']) {
                $snmp->inErrs++;
                continue;
            }

            $key = $this->makeSessionKey($pkt['localIp'], $pkt['ifIndex'], $pkt['remoteAddress']);
            $session = $this->resolveSession(
                $key,
                $pkt['remoteAddress'],
                $pkt['remoteName'],
                $pkt['localIp'],
                $pkt['ifIndex'],
                $pkt['control'],
                $info['hasConv'],
                $info['conv'],
                $info['canReset'],
                $plaintext,
                $info['fecFlag']
            );

            if ($session === null) {
                $snmp->inErrs++;
                continue;
            }

            ++ConnectionInterface::$statistics['total_request'];
            $session->inputPlaintext($plaintext, $now, $info['fecFlag']);
        }
    }

    /**
     * 进程停止或平滑重载时统一关闭所有 KCP 会话并停止调度器。
     */
    public function stop(bool $force = true): void
    {
        $sessions = $this->sessions;
        foreach ($sessions as $session) {
            $session->close();
        }
        $this->sessions = [];
        $this->sessionKeys = [];

        if ($this->scheduler !== null) {
            $this->scheduler->stop();
            $this->scheduler = null;
        }
        $this->udpSocket = null;

        parent::stop($force);
    }

    private function ensureScheduler(?EventInterface $eventLoop): void
    {
        if ($this->scheduler === null) {
            $this->scheduler = new KcpScheduler(
                $eventLoop,
                $this->kcp->idleTimeout,
                $this->kcp->maxTickSessions
            );
        } elseif ($eventLoop !== null) {
            $this->scheduler->setEventLoop($eventLoop);
        }
    }

    private function makeSessionKey(string $localIp, int $ifIndex, string $remoteAddress): string
    {
        if ($this->udpSocket !== null && $this->udpSocket->isPktInfoEnabled()) {
            return "{$localIp}#{$ifIndex}|{$remoteAddress}";
        }
        return $remoteAddress;
    }

    /**
     * 按 kcp-go Listener::getConn 语义查找或新建 KcpSession：
     *   - 已有会话且 conv 一致（或无 conv 的 FEC 校验片）：直接复用；
     *   - 已有会话且 conv 冲突：仅当 PUSH 首包 sn === 0 时关闭旧会话并重建（OOB 报文绝不重置）；
     *   - 无会话且报文为纯控制包、不含 conv，或已达 maxSessions 上限：直接丢弃。
     *
     * @param ?array $remoteName
     * @param ?array $control
     */
    private function resolveSession(
        string $key,
        string $remoteAddress,
        ?array $remoteName,
        string $localIp,
        int $ifIndex,
        ?array $control,
        bool $hasConv,
        int $conv,
        bool $canReset,
        string $plaintext,
        int $fecFlag
    ): ?KcpSession {
        if (isset($this->sessions[$key])) {
            $existing = $this->sessions[$key];
            if (!$existing->isClosed()) {
                if (!$hasConv || $conv === $existing->getConv()) {
                    return $existing;
                }
                // Conv mismatch: only accept KCP reset packet with sn == 0 (never OOB)
                if (!$canReset) {
                    return null;
                }
                $existing->close();
            } else {
                unset($this->sessions[$key]);
            }
        }

        if (!$hasConv || $this->udpSocket === null) {
            return null;
        }

        if ($this->kcp->maxSessions > 0 && count($this->sessions) >= $this->kcp->maxSessions) {
            return null;
        }

        if (!KcpCodec::canOpenSession($plaintext, $fecFlag, $conv)) {
            return null;
        }

        $udpSocket = $this->udpSocket;
        $localAddress = $localIp !== ''
            ? KcpUdpSocket::formatAddress($localIp, $udpSocket->getLocalPort())
            : $udpSocket->getLocalAddress();

        $session = new KcpSession(
            $conv,
            $this->kcp,
            static function (string $wire) use ($udpSocket, $remoteAddress, $remoteName, $control): void {
                $udpSocket->sendTo($wire, $remoteAddress, $remoteName, $control);
            },
            $this->scheduler,
            function (KcpSession $closed): void {
                $sid = $closed->getId();
                if (isset($this->sessionKeys[$sid])) {
                    $k = $this->sessionKeys[$sid];
                    unset($this->sessionKeys[$sid]);
                    if (($this->sessions[$k] ?? null) === $closed) {
                        unset($this->sessions[$k]);
                    }
                }
            },
            null,
            $this->snmp
        );
        $this->snmp->recordOpen(true);

        $connection = new KcpConnection($session, $remoteAddress, $localAddress, $ifIndex);
        $connection->worker = $this;
        $connection->protocol = $this->protocol;
        $connection->onMessage = $this->onMessage;
        $connection->onOob = $this->onOob;
        $connection->onClose = $this->onClose;
        $connection->onError = $this->onError;
        $connection->onBufferFull = $this->onBufferFull;
        $connection->onBufferDrain = $this->onBufferDrain;

        $this->sessions[$key] = $session;
        $this->sessionKeys[$session->getId()] = $key;
        $this->connections[$connection->id] = $connection;

        if ($this->onConnect !== null) {
            try {
                ($this->onConnect)($connection);
            } catch (Throwable $e) {
                $connection->dispatchError($e);
            }
        }

        return $session->isClosed() ? null : $session;
    }

    /**
     * 解析 kcp://、udp:// 或应用协议 scheme（如 frame://），底层统一使用 UDP 传输。
     */
    protected function parseSocketAddress(): ?string
    {
        if (!$this->socketName) {
            return null;
        }
        [$scheme, $address] = explode(':', $this->socketName, 2);
        if ($scheme === 'udp' || $scheme === 'kcp') {
            $this->transport = 'udp';
            return 'udp:' . $address;
        }
        // Application protocol scheme (e.g. frame://0.0.0.0:9000) still uses UDP transport
        $this->transport = 'udp';
        return parent::parseSocketAddress();
    }
}
