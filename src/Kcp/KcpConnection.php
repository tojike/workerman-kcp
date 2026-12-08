<?php

declare(strict_types=1);

namespace Workerman\Kcp;

use JsonSerializable;
use Throwable;
use Workerman\Connection\ConnectionInterface;
use Workerman\Worker;
use function str_contains;

/**
 * 面向业务的持久化 Workerman KCP 连接对象（底层绑定 KcpSession）。
 *
 * 与无状态的 UdpConnection 不同，KcpConnection 在整个会话生命周期内保持同一对象实例，
 * close() 仅释放当前会话而不影响 Worker 共享的 UDP 监听套接字。
 */
class KcpConnection extends ConnectionInterface implements JsonSerializable
{
    public const KCP_ERROR = 3;

    private static int $idRecorder = 0;

    public int $id = 0;
    public string $transport = 'kcp';
    public ?Worker $worker = null;

    /** @var ?callable(KcpConnection, string):void */
    public $onOob = null;

    /** @var ?callable(KcpConnection):void */
    public $onBufferFull = null;

    /** @var ?callable(KcpConnection):void */
    public $onBufferDrain = null;

    protected ?KcpSession $session = null;
    protected string $remoteAddress = '';
    protected string $localAddress = '';
    protected int $localIfIndex = 0;
    protected bool $closed = false;

    public function __construct(
        ?KcpSession $session,
        string $remoteAddress,
        string $localAddress = '',
        int $localIfIndex = 0
    ) {
        $this->id = ++self::$idRecorder;
        $this->remoteAddress = $remoteAddress;
        $this->localAddress = $localAddress;
        $this->localIfIndex = $localIfIndex;
        if ($session !== null) {
            $this->bindSession($session);
        }
    }

    protected function bindSession(KcpSession $session): void
    {
        $this->session = $session;
        $session->attachConnection($this);
        ++ConnectionInterface::$statistics['connection_count'];
    }

    public function getSession(): ?KcpSession
    {
        return $this->session;
    }

    public function getConv(): int
    {
        return $this->session ? $this->session->getConv() : 0;
    }

    public function isClosed(): bool
    {
        return $this->closed || ($this->session !== null && $this->session->isClosed());
    }

    public function getRto(): int
    {
        return $this->session ? $this->session->getState()->getRto() : 0;
    }

    public function getSrtt(): int
    {
        return $this->session ? $this->session->getState()->getSrtt() : 0;
    }

    public function getOobMaxSize(): int
    {
        return $this->session ? $this->session->getOobMaxSize() : 0;
    }

    public function send(mixed $sendBuffer, bool $raw = false): bool|null
    {
        if ($this->closed || $this->session === null) {
            ++ConnectionInterface::$statistics['send_fail'];
            return false;
        }
        $res = $this->session->send($sendBuffer, $raw);
        if ($res === false) {
            ++ConnectionInterface::$statistics['send_fail'];
        }
        return $res;
    }

    /**
     * 发送不可靠带外报文（不经过 KCP 重传与排序，需开启 FEC）。
     */
    public function sendOob(string $payload): bool
    {
        if ($this->closed || $this->session === null) {
            return false;
        }
        return $this->session->sendOob($payload);
    }

    public function close(mixed $data = null, bool $raw = false): void
    {
        if ($this->closed) {
            return;
        }
        if ($data !== null) {
            $this->send($data, $raw);
        }
        if ($this->session !== null && !$this->session->isClosed()) {
            $this->session->close();
            return;
        }
        $this->handleSessionClosed();
    }

    /**
     * 内部钩子：由 KcpSession 在主动关闭、空闲超时、重连重置或断链时触发，
     * 负责维护连接统计、派发 onClose 并随后断开所有循环引用。
     */
    public function handleSessionClosed(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;

        if ($this->session !== null && ConnectionInterface::$statistics['connection_count'] > 0) {
            --ConnectionInterface::$statistics['connection_count'];
        }

        if ($this->worker !== null) {
            unset($this->worker->connections[$this->id]);
        }

        $onClose = $this->onClose;
        $this->onMessage = $this->onOob = $this->onClose = $this->onError
            = $this->onBufferFull = $this->onBufferDrain = null;

        if ($onClose !== null) {
            try {
                $onClose($this);
            } catch (Throwable $e) {
                $this->dispatchError($e);
            }
        }

        // Break circular references after onClose so getConv()/getSession() still work inside onClose
        $this->worker = null;
        $this->session = null;
        $this->eventLoop = null;
        $this->errorHandler = null;
    }

    /**
     * 安全派发业务回调或协议层异常，确保单会话异常不会波及同 Worker 内的其他会话。
     */
    public function dispatchError(Throwable $e): void
    {
        ++ConnectionInterface::$statistics['throw_exception'];
        if ($this->onError !== null) {
            try {
                $code = $e->getCode() !== 0 ? (int)$e->getCode() : self::KCP_ERROR;
                ($this->onError)($this, $code, $e->getMessage());
                return;
            } catch (Throwable $nested) {
                $e = $nested;
            }
        }
        if ($this->errorHandler !== null) {
            try {
                ($this->errorHandler)($e);
            } catch (Throwable) {
                // Swallow to avoid killing other KCP sessions in this worker
            }
            return;
        }
        Worker::safeEcho((string)$e . "\n");
    }

    public function getRemoteIp(): string
    {
        return KcpUdpSocket::splitAddress($this->remoteAddress)[0];
    }

    public function getRemotePort(): int
    {
        return KcpUdpSocket::splitAddress($this->remoteAddress)[1];
    }

    public function getRemoteAddress(): string
    {
        return $this->remoteAddress;
    }

    public function getLocalIp(): string
    {
        return KcpUdpSocket::splitAddress($this->localAddress)[0];
    }

    public function getLocalPort(): int
    {
        return KcpUdpSocket::splitAddress($this->localAddress)[1];
    }

    public function getLocalAddress(): string
    {
        return $this->localAddress;
    }

    public function getLocalIfIndex(): int
    {
        return $this->localIfIndex;
    }

    public function isIpV4(): bool
    {
        return !str_contains($this->getRemoteIp(), ':');
    }

    public function isIpV6(): bool
    {
        return str_contains($this->getRemoteIp(), ':');
    }

    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'conv' => $this->getConv(),
            'transport' => $this->transport,
            'remoteAddress' => $this->remoteAddress,
            'localAddress' => $this->localAddress,
            'localIfIndex' => $this->localIfIndex,
            'isIpV4' => $this->isIpV4(),
            'isIpV6' => $this->isIpV6(),
            'rto' => $this->getRto(),
            'srtt' => $this->getSrtt(),
        ];
    }
}
