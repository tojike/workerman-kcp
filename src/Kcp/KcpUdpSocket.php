<?php

declare(strict_types=1);

namespace Workerman\Kcp;

use Closure;
use RuntimeException;
use Socket;
use function constant;
use function defined;
use function function_exists;
use function is_array;
use function is_int;
use function restore_error_handler;
use function set_error_handler;
use function socket_cmsg_space;
use function socket_get_option;
use function socket_import_stream;
use function socket_last_error;
use function socket_recvmsg;
use function socket_sendmsg;
use function socket_set_nonblock;
use function socket_set_option;
use function socket_strerror;
use function str_contains;
use function stream_socket_get_name;
use function stream_socket_recvfrom;
use function stream_socket_sendto;
use function strlen;
use function strrpos;
use function substr;
use function trim;
use const AF_INET;
use const AF_INET6;
use const IPPROTO_IP;
use const IPPROTO_IPV6;
use const PHP_OS_FAMILY;
use const SO_RCVBUF;
use const SO_SNDBUF;
use const SOL_SOCKET;

/**
 * UDP 套接字封装层，支持 IPv4/IPv6 双栈、通配符监听、
 * 基于 IP_PKTINFO / IPV6_PKTINFO 的多网卡原目的地址保真回包，以及单次事件批量收包排空。
 */
final class KcpUdpSocket
{
    public const MAX_UDP_PACKET_SIZE = 65535;

    private static ?Closure $noopErrorHandler = null;

    /** @var resource */
    private $stream;
    private ?Socket $socket = null;
    private bool $isIpv6 = false;
    private bool $isWildcard = false;
    private bool $connected = false;
    private bool $pktInfoEnabled = false;
    private int $cmsgSpace = 0;
    private string $localAddress = '';
    private int $localPort = 0;

    /**
     * @param resource $stream Non-blocking UDP stream from stream_socket_server / stream_socket_client
     */
    public function __construct(
        $stream,
        bool $preserveLocalAddress = true,
        bool $strictLocalAddress = true,
        bool $connected = false
    ) {
        $this->stream = $stream;
        $this->connected = $connected;
        $this->localAddress = (string)@stream_socket_get_name($stream, false);
        [$localIp, $localPort] = self::splitAddress($this->localAddress);
        $this->localPort = $localPort;
        $this->isIpv6 = str_contains($localIp, ':');
        $this->isWildcard = ($localIp === '0.0.0.0' || $localIp === '::' || $localIp === '0:0:0:0:0:0:0:0');

        if (function_exists('socket_import_stream')) {
            set_error_handler(static fn (): bool => true);
            $imported = socket_import_stream($stream);
            restore_error_handler();
            if ($imported instanceof Socket) {
                $this->socket = $imported;
                @socket_set_nonblock($this->socket);
            }
        }

        if ($this->isWildcard && $preserveLocalAddress && !$this->connected) {
            $this->enablePktInfo($strictLocalAddress);
        }
    }

    public function isIpv6(): bool
    {
        return $this->isIpv6;
    }

    public function isWildcard(): bool
    {
        return $this->isWildcard;
    }

    public function isPktInfoEnabled(): bool
    {
        return $this->pktInfoEnabled;
    }

    public function getLocalAddress(): string
    {
        return $this->localAddress;
    }

    public function getLocalPort(): int
    {
        return $this->localPort;
    }

    /**
     * 设置 UDP 套接字内核接收缓冲区（SO_RCVBUF，字节）。
     */
    public function setReadBuffer(int $bytes): bool
    {
        if ($this->socket === null || $bytes <= 0) {
            return false;
        }
        $noop = self::$noopErrorHandler ??= static fn (): bool => true;
        set_error_handler($noop);
        try {
            return socket_set_option($this->socket, SOL_SOCKET, SO_RCVBUF, $bytes);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * 读取内核实际生效的 UDP 接收缓冲区大小（Linux 会自动翻倍并受 net.core.rmem_max 限制）。
     */
    public function getReadBuffer(): int
    {
        if ($this->socket === null) {
            return 0;
        }
        $noop = self::$noopErrorHandler ??= static fn (): bool => true;
        set_error_handler($noop);
        try {
            $val = socket_get_option($this->socket, SOL_SOCKET, SO_RCVBUF);
            return is_int($val) ? $val : 0;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * 设置 UDP 套接字内核发送缓冲区（SO_SNDBUF，字节）。
     */
    public function setWriteBuffer(int $bytes): bool
    {
        if ($this->socket === null || $bytes <= 0) {
            return false;
        }
        $noop = self::$noopErrorHandler ??= static fn (): bool => true;
        set_error_handler($noop);
        try {
            return socket_set_option($this->socket, SOL_SOCKET, SO_SNDBUF, $bytes);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * 读取内核实际生效的 UDP 发送缓冲区大小。
     */
    public function getWriteBuffer(): int
    {
        if ($this->socket === null) {
            return 0;
        }
        $noop = self::$noopErrorHandler ??= static fn (): bool => true;
        set_error_handler($noop);
        try {
            $val = socket_get_option($this->socket, SOL_SOCKET, SO_SNDBUF);
            return is_int($val) ? $val : 0;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * 设置 DiffServ QoS 优先级标记 DSCP（0~63，内部左移 2 位写入 IP_TOS / IPV6_TCLASS，与 kcp-go SetDSCP 一致）。
     */
    public function setDscp(int $dscp): bool
    {
        if ($this->socket === null || $dscp < 0 || $dscp > 63) {
            return false;
        }
        $tos = ($dscp & 0x3F) << 2;
        // PHP ext-sockets 未定义 IP_TOS 常量：Linux=1，Windows/Darwin/BSD=3
        $ipTosOpt = defined('IP_TOS')
            ? (int)constant('IP_TOS')
            : (PHP_OS_FAMILY === 'Linux' ? 1 : 3);

        $noop = self::$noopErrorHandler ??= static fn (): bool => true;
        set_error_handler($noop);
        try {
            if ($this->isIpv6) {
                $okV6 = defined('IPV6_TCLASS')
                    && socket_set_option($this->socket, IPPROTO_IPV6, (int)constant('IPV6_TCLASS'), $tos);
                // Linux 双栈套接字同时尝试设置 IP_TOS 以覆盖 IPv4 映射流量
                $okV4 = socket_set_option($this->socket, IPPROTO_IP, $ipTosOpt, $tos);
                return $okV6 || $okV4;
            }
            return socket_set_option($this->socket, IPPROTO_IP, $ipTosOpt, $tos);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * 读取当前生效的 DSCP 值（未设置或平台不支持时返回 -1）。
     */
    public function getDscp(): int
    {
        if ($this->socket === null) {
            return -1;
        }
        $ipTosOpt = defined('IP_TOS')
            ? (int)constant('IP_TOS')
            : (PHP_OS_FAMILY === 'Linux' ? 1 : 3);

        $noop = self::$noopErrorHandler ??= static fn (): bool => true;
        set_error_handler($noop);
        try {
            if ($this->isIpv6 && defined('IPV6_TCLASS')) {
                $val = socket_get_option($this->socket, IPPROTO_IPV6, (int)constant('IPV6_TCLASS'));
                if (is_int($val)) {
                    return ($val >> 2) & 0x3F;
                }
            }
            $val = socket_get_option($this->socket, IPPROTO_IP, $ipTosOpt);
            return is_int($val) ? (($val >> 2) & 0x3F) : -1;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * 按 KcpConfig 批量应用非零的套接字缓冲区与 DSCP 配置。
     */
    public function applyConfig(KcpConfig $config): void
    {
        if ($config->readBufferSize > 0) {
            $this->setReadBuffer($config->readBufferSize);
        }
        if ($config->writeBufferSize > 0) {
            $this->setWriteBuffer($config->writeBufferSize);
        }
        if ($config->dscp > 0) {
            $this->setDscp($config->dscp);
        }
    }

    /**
     * 为通配符 UDP 套接字开启 IP_PKTINFO / IPV6_RECVPKTINFO，确保多网卡场景下按原入站 IP/网卡回包。
     */
    private function enablePktInfo(bool $strict): void
    {
        if ($this->socket === null || !function_exists('socket_recvmsg') || !function_exists('socket_sendmsg')) {
            if ($strict) {
                throw new RuntimeException(
                    "Wildcard UDP listen on {$this->localAddress} requires ext-sockets recvmsg/sendmsg for local source address preservation; bind an explicit unicast address or disable strictLocalAddress."
                );
            }
            return;
        }

        $okV4 = false;
        $okV6 = false;
        $space = 0;

        set_error_handler(static fn (): bool => true);
        if (defined('IP_PKTINFO') && defined('IPPROTO_IP')) {
            $okV4 = socket_set_option($this->socket, IPPROTO_IP, constant('IP_PKTINFO'), 1);
            if ($okV4) {
                $space = max($space, (int)socket_cmsg_space(IPPROTO_IP, constant('IP_PKTINFO')));
            }
        }
        if ($this->isIpv6 && defined('IPV6_RECVPKTINFO') && defined('IPV6_PKTINFO') && defined('IPPROTO_IPV6')) {
            $okV6 = socket_set_option($this->socket, IPPROTO_IPV6, constant('IPV6_RECVPKTINFO'), 1);
            if ($okV6) {
                $space = max($space, (int)socket_cmsg_space(IPPROTO_IPV6, constant('IPV6_PKTINFO')));
            }
        }
        restore_error_handler();

        // For IPv6 sockets, IPV6_RECVPKTINFO is required; for IPv4 sockets, IP_PKTINFO is required.
        $supported = $this->isIpv6 ? $okV6 : $okV4;
        if (!$supported) {
            if ($strict) {
                $opt = $this->isIpv6 ? 'IPV6_RECVPKTINFO' : 'IP_PKTINFO';
                throw new RuntimeException(
                    "Failed to enable {$opt} on wildcard UDP socket {$this->localAddress} on this platform. On Linux PHP ext-sockets, bind dual-stack udp://[::]:PORT for IPv4+IPv6 PKTINFO, bind an explicit unicast IP, or set KcpConfig::\$strictLocalAddress = false."
                );
            }
            return;
        }

        $this->pktInfoEnabled = true;
        $this->cmsgSpace = max(128, $space + 64);
    }

    /**
     * 批量排空非阻塞 UDP 套接字当前可读队列，单次最多读取 $maxPackets 个报文。
     *
     * 每条返回元素包含：
     *   - data: 原始报文负载
     *   - remoteAddress: 规范化对端地址（"ip:port" 或 "[ipv6]:port"）
     *   - remoteName: recvmsg 返回的对端地址结构（用于 sendmsg 原样复用）
     *   - localIp: 捕获的本地目的 IP 或绑定 IP
     *   - ifIndex: 捕获的入站网卡索引（无 PKTINFO 时为 0）
     *   - control: 可直接透传给 socket_sendmsg 的控制消息数组
     *
     * @return list<array{data:string,remoteAddress:string,remoteName:?array,localIp:string,ifIndex:int,control:?array}>
     */
    public function recvBatch(int $maxPackets = 64): array
    {
        $packets = [];
        $noop = self::$noopErrorHandler ??= static fn (): bool => true;

        if ($this->pktInfoEnabled && $this->socket !== null) {
            set_error_handler($noop);
            try {
                for ($i = 0; $i < $maxPackets; $i++) {
                    $msg = [
                        'name' => [],
                        'buffer_size' => self::MAX_UDP_PACKET_SIZE,
                        'controllen' => $this->cmsgSpace,
                    ];
                    $n = socket_recvmsg($this->socket, $msg, 0);
                    if ($n === false || $n <= 0 || empty($msg['iov'][0]) || empty($msg['name']['addr'])) {
                        break;
                    }

                    $remoteIp = (string)$msg['name']['addr'];
                    $remotePort = (int)($msg['name']['port'] ?? 0);
                    $remoteAddress = self::formatAddress($remoteIp, $remotePort);

                    [$localIp, $ifIndex, $replyControl] = $this->extractPktInfo($msg['control'] ?? []);

                    $packets[] = [
                        'data' => $msg['iov'][0],
                        'remoteAddress' => $remoteAddress,
                        'remoteName' => $msg['name'],
                        'localIp' => $localIp,
                        'ifIndex' => $ifIndex,
                        'control' => $replyControl,
                    ];
                }
            } finally {
                restore_error_handler();
            }
            return $packets;
        }

        $localIp = self::splitAddress($this->localAddress)[0];
        set_error_handler($noop);
        try {
            for ($i = 0; $i < $maxPackets; $i++) {
                $remoteAddress = '';
                $data = stream_socket_recvfrom($this->stream, self::MAX_UDP_PACKET_SIZE, 0, $remoteAddress);
                if ($data === false || $data === '') {
                    break;
                }
                if ($remoteAddress === '' && $this->connected) {
                    $remoteAddress = (string)stream_socket_get_name($this->stream, true);
                }
                if ($remoteAddress === '') {
                    break;
                }
                [$rIp, $rPort] = self::splitAddress($remoteAddress);
                $packets[] = [
                    'data' => $data,
                    'remoteAddress' => self::formatAddress($rIp, $rPort),
                    'remoteName' => null,
                    'localIp' => $localIp,
                    'ifIndex' => 0,
                    'control' => null,
                ];
            }
        } finally {
            restore_error_handler();
        }
        return $packets;
    }

    /**
     * 向目标地址发送单个 UDP 报文；若提供 $control（PKTINFO），则强制按原入站 IP/网卡发包。
     *
     * @param ?array $remoteName recvmsg 获取的对端地址结构
     * @param ?array $control recvmsg 提取的 PKTINFO 控制消息
     */
    public function sendTo(string $data, string $remoteAddress, ?array $remoteName = null, ?array $control = null): bool
    {
        $noop = self::$noopErrorHandler ??= static fn (): bool => true;

        if ($this->pktInfoEnabled && $this->socket !== null && $control !== null && $control !== []) {
            if ($remoteName === null) {
                [$ip, $port] = self::splitAddress($remoteAddress);
                $remoteName = [
                    'family' => str_contains($ip, ':') ? AF_INET6 : AF_INET,
                    'addr' => $ip,
                    'port' => $port,
                ];
            }
            $msg = [
                'name' => $remoteName,
                'iov' => [$data],
                'control' => $control,
            ];
            set_error_handler($noop);
            try {
                $sent = socket_sendmsg($this->socket, $msg, 0);
            } finally {
                restore_error_handler();
            }
            return $sent === strlen($data);
        }

        set_error_handler($noop);
        try {
            if ($this->connected) {
                $sent = stream_socket_sendto($this->stream, $data);
            } else {
                $sent = stream_socket_sendto($this->stream, $data, 0, $remoteAddress);
            }
        } finally {
            restore_error_handler();
        }
        return $sent === strlen($data);
    }

    /**
     * 从 recvmsg 控制消息数组中提取入站本地目的 IP、网卡索引与回包用的 PKTINFO 控制结构。
     *
     * @param array<int, array<string, mixed>> $controls
     * @return array{0:string, 1:int, 2:?array}
     */
    private function extractPktInfo(array $controls): array
    {
        foreach ($controls as $c) {
            $level = $c['level'] ?? -1;
            $type = $c['type'] ?? -1;
            $data = $c['data'] ?? null;
            if (!is_array($data)) {
                continue;
            }

            if (defined('IP_PKTINFO') && $level === IPPROTO_IP && $type === constant('IP_PKTINFO')) {
                $addr = (string)($data['addr'] ?? $data['spec_dst'] ?? '');
                $ifIndex = (int)($data['ifindex'] ?? 0);
                if ($addr !== '') {
                    return [
                        $addr,
                        $ifIndex,
                        [[
                            'level' => IPPROTO_IP,
                            'type' => constant('IP_PKTINFO'),
                            'data' => [
                                'spec_dst' => $addr,
                                'ifindex' => $ifIndex,
                            ],
                        ]],
                    ];
                }
            }

            if (defined('IPV6_PKTINFO') && $level === IPPROTO_IPV6 && $type === constant('IPV6_PKTINFO')) {
                $addr = (string)($data['addr'] ?? '');
                $ifIndex = (int)($data['ifindex'] ?? 0);
                if ($addr !== '') {
                    return [
                        $addr,
                        $ifIndex,
                        [[
                            'level' => IPPROTO_IPV6,
                            'type' => constant('IPV6_PKTINFO'),
                            'data' => [
                                'addr' => $addr,
                                'ifindex' => $ifIndex,
                            ],
                        ]],
                    ];
                }
            }
        }

        return [self::splitAddress($this->localAddress)[0], 0, null];
    }

    /**
     * 将 "ip:port" 或 "[ipv6]:port" 拆分为 [ip, port]。
     *
     * @return array{0:string, 1:int}
     */
    public static function splitAddress(string $address): array
    {
        $pos = strrpos($address, ':');
        if ($pos === false) {
            return [trim($address, '[]'), 0];
        }
        $ip = trim(substr($address, 0, $pos), '[]');
        $port = (int)substr($address, $pos + 1);
        return [$ip, $port];
    }

    /**
     * 将 IP 与端口格式化为规范字符串（IPv4: "ip:port"，IPv6: "[ipv6]:port"）。
     */
    public static function formatAddress(string $ip, int $port): string
    {
        $ip = trim($ip, '[]');
        if (str_contains($ip, ':')) {
            return "[{$ip}]:{$port}";
        }
        return "{$ip}:{$port}";
    }

    public function getLastSocketError(): string
    {
        if ($this->socket === null) {
            return '';
        }
        return socket_strerror(socket_last_error($this->socket));
    }
}
