<?php

declare(strict_types=1);

namespace Workerman\Kcp;

use function pack;
use function strlen;
use function substr;
use function unpack;

/**
 * KCP 报文编解码器（24 字节小端帧头）与服务端收包分流探针。
 */
final class KcpCodec
{
    public const OVERHEAD = 24;               // KCP 固定帧头长度（字节）
    public const SN_OFFSET = 12;              // sn 字段在 KCP 帧头中的字节偏移

    public const CMD_PUSH = 81;               // 数据推送帧
    public const CMD_ACK = 82;                // 确认帧
    public const CMD_WASK = 83;               // 窗口探测请求帧
    public const CMD_WINS = 84;               // 窗口大小通告帧

    public const FEC_HEADER_SIZE = 6;         // seqid(4B) + type(2B)
    public const FEC_PACKET_HEADER_SIZE = 8;  // seqid(4B) + type(2B) + size(2B)
    public const CONV_SIZE = 4;               // conv(4B)
    public const OOB_HEADER_SIZE = 12;        // FEC_PACKET_HEADER_SIZE + CONV_SIZE
    public const MIN_PLAINTEXT = 12;          // 最短合法明文长度（OOB 帧头）

    public const FEC_TYPE_DATA = 0x00F1;      // FEC 数据分片标识
    public const FEC_TYPE_PARITY = 0x00F2;    // FEC 冗余校验分片标识
    public const FEC_TYPE_OOB = 0x00F3;       // 不可靠带外报文（OOB）标识

    /**
     * 将单个 KCP 分段编码为 24 字节小端帧头 + 负载字节串。
     */
    public static function encodeSegment(
        int $conv,
        int $cmd,
        int $frg,
        int $wnd,
        int $ts,
        int $sn,
        int $una,
        string $data = ''
    ): string {
        return pack(
            'VCCvVVVV',
            $conv & 0xFFFFFFFF,
            $cmd & 0xFF,
            $frg & 0xFF,
            $wnd & 0xFFFF,
            $ts & 0xFFFFFFFF,
            $sn & 0xFFFFFFFF,
            $una & 0xFFFFFFFF,
            strlen($data)
        ) . $data;
    }

    /**
     * 从原始 KCP 报文中解码所有拼接的分段（主要供测试与诊断工具使用）。
     *
     * @return array{code: int, segments: list<array{conv:int,cmd:int,frg:int,wnd:int,ts:int,sn:int,una:int,data:string}>}
     *   code: 0 = 成功，-1 = 报文过短或 conv 不匹配，-2 = 负载截断，-3 = 非法指令
     */
    public static function decodeSegments(string $packet, ?int $expectedConv = null): array
    {
        $totalLen = strlen($packet);
        if ($totalLen < self::OVERHEAD) {
            return ['code' => -1, 'segments' => []];
        }

        $offset = 0;
        $segments = [];
        while ($totalLen - $offset >= self::OVERHEAD) {
            /** @var array{conv:int,cmd:int,frg:int,wnd:int,ts:int,sn:int,una:int,len:int} $hdr */
            $hdr = unpack('Vconv/Ccmd/Cfrg/vwnd/Vts/Vsn/Vuna/Vlen', $packet, $offset);
            $offset += self::OVERHEAD;

            if ($expectedConv !== null && $hdr['conv'] !== ($expectedConv & 0xFFFFFFFF)) {
                return ['code' => -1, 'segments' => $segments];
            }

            $len = $hdr['len'];
            if ($totalLen - $offset < $len) {
                return ['code' => -2, 'segments' => $segments];
            }

            $cmd = $hdr['cmd'];
            if ($cmd !== self::CMD_PUSH && $cmd !== self::CMD_ACK && $cmd !== self::CMD_WASK && $cmd !== self::CMD_WINS) {
                return ['code' => -3, 'segments' => $segments];
            }

            $data = $len > 0 ? substr($packet, $offset, $len) : '';
            $offset += $len;

            $segments[] = [
                'conv' => $hdr['conv'],
                'cmd' => $cmd,
                'frg' => $hdr['frg'],
                'wnd' => $hdr['wnd'],
                'ts' => $hdr['ts'],
                'sn' => $hdr['sn'],
                'una' => $hdr['una'],
                'data' => $data,
            ];
        }

        return ['code' => 0, 'segments' => $segments];
    }

    /**
     * 检查已解密明文报文的类型（裸 KCP / FEC 数据 / FEC 校验 / OOB），
     * 提取 conv、sn，并标记该包在 conv 冲突时是否允许重置已有会话（仅首个 PUSH 分段 sn===0 允许，OOB 禁止重置）。
     *
     * @return array{valid:bool, fecFlag:int, hasConv:bool, conv:int, sn:int, canReset:bool}
     */
    public static function inspectPacket(string $plaintext): array
    {
        $len = strlen($plaintext);
        if ($len < self::MIN_PLAINTEXT) {
            return ['valid' => false, 'fecFlag' => 0, 'hasConv' => false, 'conv' => 0, 'sn' => 0, 'canReset' => false];
        }

        $fecFlag = unpack('v', $plaintext, 4)[1];

        if ($fecFlag === self::FEC_TYPE_DATA) {
            if ($len < self::FEC_PACKET_HEADER_SIZE + self::OVERHEAD) {
                return ['valid' => true, 'fecFlag' => $fecFlag, 'hasConv' => false, 'conv' => 0, 'sn' => 0, 'canReset' => false];
            }
            return self::inspectKcp($plaintext, self::FEC_PACKET_HEADER_SIZE, $fecFlag);
        }

        if ($fecFlag === self::FEC_TYPE_PARITY) {
            return ['valid' => $len >= self::FEC_PACKET_HEADER_SIZE, 'fecFlag' => $fecFlag, 'hasConv' => false, 'conv' => 0, 'sn' => 0, 'canReset' => false];
        }

        if ($fecFlag === self::FEC_TYPE_OOB) {
            $conv = unpack('V', $plaintext, self::FEC_PACKET_HEADER_SIZE)[1];
            // Unreliable OOB packets carry no KCP sn and must never reset an existing session.
            return ['valid' => true, 'fecFlag' => $fecFlag, 'hasConv' => true, 'conv' => $conv, 'sn' => 0, 'canReset' => false];
        }

        // Raw KCP packet (no FEC)
        if ($len < self::OVERHEAD) {
            return ['valid' => false, 'fecFlag' => $fecFlag, 'hasConv' => false, 'conv' => 0, 'sn' => 0, 'canReset' => false];
        }
        return self::inspectKcp($plaintext, 0, $fecFlag);
    }

    private static function inspectKcp(string $plaintext, int $offset, int $fecFlag): array
    {
        $hdr = unpack('Vconv/Ccmd/x7/Vsn', $plaintext, $offset);
        return [
            'valid' => true, 'fecFlag' => $fecFlag, 'hasConv' => true,
            'conv' => $hdr['conv'], 'sn' => $hdr['sn'],
            'canReset' => $hdr['cmd'] === self::CMD_PUSH && $hdr['sn'] === 0
                && unpack('V', $plaintext, $offset + 20)[1] <= strlen($plaintext) - $offset - self::OVERHEAD,
        ];
    }

    /** 仅在会话不存在时检查。允许乱序首包和 ACK + PUSH 合包，避免尾随 ACK 重建会话。 */
    public static function canOpenSession(string $plaintext, int $fecFlag, int $conv): bool
    {
        if ($fecFlag === self::FEC_TYPE_OOB) {
            return true; // 保留 OOB 主动建立会话的行为
        }
        $offset = $fecFlag === self::FEC_TYPE_DATA ? self::FEC_PACKET_HEADER_SIZE : 0;
        $len = strlen($plaintext);
        while ($offset + self::OVERHEAD <= $len) {
            $hdr = unpack('Vconv/Ccmd/x15/Vlen', $plaintext, $offset);
            $offset += self::OVERHEAD + $hdr['len'];
            if ($hdr['conv'] !== $conv || $offset > $len) {
                return false;
            }
            if ($hdr['cmd'] === self::CMD_PUSH) {
                return true;
            }
            if ($hdr['cmd'] < self::CMD_ACK || $hdr['cmd'] > self::CMD_WINS) {
                return false;
            }
        }
        return false;
    }
}
