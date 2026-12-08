<?php

declare(strict_types=1);

namespace Workerman\Kcp;

use RuntimeException;
use Throwable;
use WeakMap;
use Workerman\Events\EventInterface;
use Workerman\Worker;
use function class_exists;
use function explode;
use function fclose;
use function is_resource;
use function preg_match;
use function random_bytes;
use function stream_context_create;
use function stream_set_blocking;
use function stream_socket_client;
use function substr;
use function ucfirst;
use function unpack;
use const STREAM_CLIENT_CONNECT;

/**
 * 集成 Workerman EventInterface 的异步 KCP 客户端连接。
 *
 * 同一事件循环下的所有客户端连接共享一个全局 KcpScheduler（通过 WeakMap 绑定生命周期），
 * 支持数千条出站 KCP 并发连接而无需为每条连接创建独立定时器。
 */
class AsyncKcpConnection extends KcpConnection
{
    /** @var ?WeakMap<EventInterface, KcpScheduler> */
    private static ?WeakMap $schedulers = null;

    /** @var ?callable(AsyncKcpConnection):void */
    public $onConnect = null;

    public KcpConfig $kcp;

    private int $conv;
    private array $contextOption;
    /** @var resource|null */
    private $socket = null;
    private ?KcpUdpSocket $udpSocket = null;
    private KcpSnmp $snmp;
    private bool $connected = false;

    /**
     * @param string $remoteAddress 目标地址，如 "udp://127.0.0.1:9000"、"kcp://[::1]:9000" 或 "frame://127.0.0.1:9000"
     * @param ?KcpConfig $config 可选 KCP 配置
     * @param ?int $conv 可选 uint32 会话编号（省略时随机生成，与 kcp-go DialWithOptions 一致）
     * @param array<string, mixed> $contextOption 可选流上下文参数
     */
    public function __construct(
        string $remoteAddress,
        ?KcpConfig $config = null,
        ?int $conv = null,
        array $contextOption = []
    ) {
        $this->kcp = $config ?? new KcpConfig();
        $this->snmp = new KcpSnmp();
        $this->conv = $conv !== null ? ($conv & 0xFFFFFFFF) : unpack('V', random_bytes(4))[1];
        $this->contextOption = $contextOption;

        [$scheme, $rest] = explode(':', $remoteAddress, 2);
        $addr = substr($rest, 2);

        $protocol = $this->kcp->protocol;
        if ($scheme !== 'udp' && $scheme !== 'kcp') {
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9]*$/', $scheme)) {
                throw new RuntimeException("Invalid protocol scheme '{$scheme}'");
            }
            $className = ucfirst($scheme);
            $protocol = '\\Protocols\\' . $className;
            if (!class_exists($protocol)) {
                $protocol = "\\Workerman\\Protocols\\{$className}";
                if (!class_exists($protocol)) {
                    throw new RuntimeException("Class \\Protocols\\{$className} not exist");
                }
            }
        }

        parent::__construct(null, $addr);
        $this->protocol = $protocol;
    }

    public function connect(?EventInterface $eventLoop = null): void
    {
        if ($this->connected) {
            return;
        }

        $this->eventLoop = $eventLoop ?? $this->eventLoop ?? Worker::getEventLoop();
        if ($this->eventLoop === null) {
            throw new RuntimeException('No EventInterface available for AsyncKcpConnection');
        }

        $errno = 0;
        $errmsg = '';
        $uri = "udp://{$this->remoteAddress}";
        if ($this->contextOption !== []) {
            $ctx = stream_context_create($this->contextOption);
            $this->socket = @stream_socket_client($uri, $errno, $errmsg, 30, STREAM_CLIENT_CONNECT, $ctx);
        } else {
            $this->socket = @stream_socket_client($uri, $errno, $errmsg);
        }

        if (!is_resource($this->socket)) {
            $this->dispatchError(new RuntimeException("Failed to open UDP client socket {$uri}: {$errmsg}", self::CONNECT_FAIL));
            return;
        }

        stream_set_blocking($this->socket, false);
        $this->udpSocket = new KcpUdpSocket($this->socket, false, false, true);
        $this->udpSocket->applyConfig($this->kcp);
        $this->localAddress = $this->udpSocket->getLocalAddress();

        $scheduler = self::getSchedulerForLoop($this->eventLoop, $this->kcp);
        $udpSocket = $this->udpSocket;
        $remoteAddress = $this->remoteAddress;

        $session = new KcpSession(
            $this->conv,
            $this->kcp,
            static function (string $wire) use ($udpSocket, $remoteAddress): void {
                $udpSocket->sendTo($wire, $remoteAddress);
            },
            $scheduler,
            null,
            null,
            $this->snmp
        );
        $this->snmp->recordOpen(false);

        $this->bindSession($session);
        $this->eventLoop->onReadable($this->socket, $this->baseRead(...));
        $this->connected = true;

        if ($this->onConnect !== null) {
            try {
                ($this->onConnect)($this);
            } catch (Throwable $e) {
                $this->dispatchError($e);
            }
        }
    }

    public function send(mixed $sendBuffer, bool $raw = false): bool|null
    {
        if (!$this->connected && !$this->closed) {
            $this->connect();
        }
        return parent::send($sendBuffer, $raw);
    }

    public function sendOob(string $payload): bool
    {
        if (!$this->connected && !$this->closed) {
            $this->connect();
        }
        return parent::sendOob($payload);
    }

    /** 获取本客户端连接的 SNMP 统计对象 */
    public function getSnmp(): KcpSnmp
    {
        return $this->snmp;
    }

    /**
     * 导出本客户端连接的实时 SNMP 指标快照。
     *
     * @return array<string, int>
     */
    public function getSnmpSnapshot(): array
    {
        return $this->snmp->snapshot($this->session !== null ? [$this->session] : []);
    }

    /** 动态设置客户端 UDP 套接字接收缓冲区（SO_RCVBUF，字节） */
    public function setReadBuffer(int $bytes): bool
    {
        $this->kcp->setReadBuffer($bytes);
        return $this->udpSocket !== null && $this->udpSocket->setReadBuffer($bytes);
    }

    /** 动态设置客户端 UDP 套接字发送缓冲区（SO_SNDBUF，字节） */
    public function setWriteBuffer(int $bytes): bool
    {
        $this->kcp->setWriteBuffer($bytes);
        return $this->udpSocket !== null && $this->udpSocket->setWriteBuffer($bytes);
    }

    /** 动态设置客户端 UDP 套接字 DiffServ QoS 优先级标记（0~63） */
    public function setDscp(int $dscp): bool
    {
        $this->kcp->setDscp($dscp);
        return $this->udpSocket !== null && $this->udpSocket->setDscp($dscp);
    }

    /**
     * @param resource $socket
     */
    public function baseRead(mixed $socket): void
    {
        if ($this->closed || $this->udpSocket === null || $this->session === null) {
            return;
        }
        $packets = $this->udpSocket->recvBatch($this->kcp->maxReadBatch);
        foreach ($packets as $pkt) {
            if ($this->closed) {
                break;
            }
            $this->session->inputRawDatagram($pkt['data']);
        }
    }

    public function handleSessionClosed(): void
    {
        if ($this->closed) {
            return;
        }
        if ($this->eventLoop !== null && is_resource($this->socket)) {
            $this->eventLoop->offReadable($this->socket);
        }
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
        $this->udpSocket = null;
        $this->connected = false;
        $this->onConnect = null;

        parent::handleSessionClosed();
    }

    public static function getSchedulerForLoop(EventInterface $eventLoop, ?KcpConfig $config = null): KcpScheduler
    {
        self::$schedulers ??= new WeakMap();
        if (!isset(self::$schedulers[$eventLoop])) {
            self::$schedulers[$eventLoop] = new KcpScheduler(
                $eventLoop,
                $config ? $config->idleTimeout : 30.0,
                $config ? $config->maxTickSessions : 256
            );
        }
        return self::$schedulers[$eventLoop];
    }

    public static function resetSchedulers(): void
    {
        if (self::$schedulers !== null) {
            foreach (self::$schedulers as $scheduler) {
                $scheduler->stop();
            }
        }
        self::$schedulers = null;
    }
}
