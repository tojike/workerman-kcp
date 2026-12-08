<?php

declare(strict_types=1);

namespace Workerman\Kcp;

/**
 * KCP 协议分段结构体。
 *
 * 采用固定强类型属性对象替代关联数组，减少每包 HashTable 分配与键哈希查找开销，
 * 同时便于 PHP 8.3 Tracing JIT 对热路径属性读写做内联优化。
 */
final class KcpSegment
{
    /** 会话编号（uint32） */
    public int $conv;

    /** 指令类型：CMD_PUSH / CMD_ACK / CMD_WASK / CMD_WINS */
    public int $cmd = KcpCodec::CMD_PUSH;

    /** 分片剩余计数（流模式下恒为 0） */
    public int $frg;

    /** 接收窗口剩余大小（uint16） */
    public int $wnd = 0;

    /** 发送时间戳（毫秒，uint32） */
    public int $ts;

    /** 分段序号（uint32） */
    public int $sn;

    /** 期望接收的下一序号（累计确认号，uint32） */
    public int $una = 0;

    /** 当前分段超时重传时间（毫秒） */
    public int $rto = 0;

    /** 已发送次数（超过 deadLink 触发断链） */
    public int $xmit = 0;

    /** 下次超时重传时间戳（毫秒，uint32） */
    public int $resendts = 0;

    /** 被后续分段跳过的确认次数（快速重传计数，0xFFFFFFFF 表示已触发过） */
    public int $fastack = 0;

    /** 是否已被对端单独 ACK 确认（0 未确认，1 已确认） */
    public int $acked = 0;

    /** 分段负载字节 */
    public string $data;

    public function __construct(int $conv = 0, int $frg = 0, string $data = '', int $sn = 0, int $ts = 0)
    {
        $this->conv = $conv;
        $this->frg = $frg;
        $this->data = $data;
        $this->sn = $sn;
        $this->ts = $ts;
    }
}
