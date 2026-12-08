<?php

declare(strict_types=1);

namespace Workerman\Kcp;

use InvalidArgumentException;
use RuntimeException;
use function crc32;
use function hash_pbkdf2;
use function openssl_decrypt;
use function openssl_encrypt;
use function pack;
use function random_bytes;
use function strlen;
use function strtolower;
use function substr;
use function unpack;
use const OPENSSL_RAW_DATA;

/**
 * 数据包级加密与完整性校验模块，报文格式与 kcp-go/crypt.go 字节级兼容。
 *
 * 支持模式：
 *   - none:     明文直传，无校验
 *   - aes-gcm:  AEAD 认证加密（推荐生产使用）：nonce(12B) + ciphertext + tag(16B)
 *   - aes-cfb:  兼容 kcp-go BlockCrypt：AES-CFB(nonce(16B) + CRC32_LE(4B) + plaintext)
 *   - xor:      兼容 kcp-go SimpleXORBlockCrypt（PBKDF2-SHA1 异或表 + nonce + CRC32）
 */
final class KcpCrypto
{
    public const MODE_NONE = 'none';
    public const MODE_AES_GCM = 'aes-gcm';
    public const MODE_AES_CFB = 'aes-cfb';
    public const MODE_XOR = 'xor';

    public const NONCE_SIZE_LEGACY = 16;
    public const CRC_SIZE = 4;
    public const LEGACY_HEADER_SIZE = self::NONCE_SIZE_LEGACY + self::CRC_SIZE; // 20
    public const GCM_NONCE_SIZE = 12;
    public const GCM_TAG_SIZE = 16;

    /** kcp-go/crypt.go 固定初始向量 */
    private const INITIAL_VECTOR = "\xa7\x73\x4f\x9c\x12\xac\x1b\x01\xa4\x15\xf2\xc1\xfc\x78\xe6\x6b";
    /** SimpleXOR 密钥表派生盐值（与 kcp-go 一致） */
    private const SALT_XOR = 'sH3CIVoF#rWLtJo6';

    private string $mode;
    private string $key;
    private string $opensslCipher = '';
    private string $xorTable = '';

    private function __construct(string $mode, string $key)
    {
        $this->mode = $mode;
        $this->key = $key;

        switch ($mode) {
            case self::MODE_NONE:
                break;

            case self::MODE_AES_GCM:
                $bits = strlen($key) * 8;
                if ($bits !== 128 && $bits !== 192 && $bits !== 256) {
                    throw new InvalidArgumentException("AES-GCM requires 16, 24, or 32 byte key, got " . strlen($key));
                }
                $this->opensslCipher = "aes-{$bits}-gcm";
                break;

            case self::MODE_AES_CFB:
                $bits = strlen($key) * 8;
                if ($bits !== 128 && $bits !== 192 && $bits !== 256) {
                    throw new InvalidArgumentException("AES-CFB requires 16, 24, or 32 byte key, got " . strlen($key));
                }
                $this->opensslCipher = "aes-{$bits}-cfb";
                break;

            case self::MODE_XOR:
                $this->xorTable = hash_pbkdf2('sha1', $key, self::SALT_XOR, 32, KcpConfig::MAX_PACKET_SIZE, true);
                break;

            default:
                throw new InvalidArgumentException("Unsupported KCP crypto mode: {$mode}");
        }
    }

    public static function create(string $mode, string $key = ''): self
    {
        $normalized = strtolower($mode);
        return match ($normalized) {
            '', 'none' => new self(self::MODE_NONE, ''),
            'aes-gcm', 'aes-128-gcm', 'aes-192-gcm', 'aes-256-gcm' => new self(self::MODE_AES_GCM, $key),
            'aes', 'aes-cfb', 'aes-128-cfb', 'aes-192-cfb', 'aes-256-cfb' => new self(self::MODE_AES_CFB, $key),
            'xor', 'simple-xor' => new self(self::MODE_XOR, $key),
            default => throw new InvalidArgumentException("Unsupported KCP crypto mode: {$mode}"),
        };
    }

    /**
     * 使用 PBKDF2-SHA1 派生密钥，与 kcp-go 的 pbkdf2.Key(pass, salt, iter, keyLen, sha1.New) 一致。
     */
    public static function pbkdf2Key(string $pass, string $salt, int $iterations = 1024, int $keyLen = 32): string
    {
        return hash_pbkdf2('sha1', $pass, $salt, $iterations, $keyLen, true);
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    /**
     * 返回加密层在明文之前附加的头部字节数（用于计算有效 KCP MTU）。
     */
    public function getHeaderSize(): int
    {
        return match ($this->mode) {
            self::MODE_NONE => 0,
            self::MODE_AES_GCM => self::GCM_NONCE_SIZE,
            self::MODE_AES_CFB, self::MODE_XOR => self::LEGACY_HEADER_SIZE,
        };
    }

    /**
     * 返回加密层尾部认证标签字节数（仅 AEAD 模式非零）。
     */
    public function getTrailerOverhead(): int
    {
        return $this->mode === self::MODE_AES_GCM ? self::GCM_TAG_SIZE : 0;
    }

    /**
     * 返回加密层总共占用的报文额外开销字节数。
     */
    public function getTotalOverhead(): int
    {
        return $this->getHeaderSize() + $this->getTrailerOverhead();
    }

    /**
     * 加密单个明文报文。
     *
     * @param ?string $nonce 可选显式随机数（仅用于确定性黄金向量测试）
     */
    public function encrypt(string $plaintext, ?string $nonce = null): string
    {
        switch ($this->mode) {
            case self::MODE_NONE:
                return $plaintext;

            case self::MODE_AES_GCM:
                $iv = $nonce ?? random_bytes(self::GCM_NONCE_SIZE);
                if (strlen($iv) !== self::GCM_NONCE_SIZE) {
                    throw new InvalidArgumentException('AES-GCM nonce must be 12 bytes');
                }
                $tag = '';
                $ciphertext = openssl_encrypt(
                    $plaintext,
                    $this->opensslCipher,
                    $this->key,
                    OPENSSL_RAW_DATA,
                    $iv,
                    $tag,
                    '',
                    self::GCM_TAG_SIZE
                );
                if ($ciphertext === false) {
                    throw new RuntimeException('AES-GCM encryption failed');
                }
                return $iv . $ciphertext . $tag;

            case self::MODE_AES_CFB:
                $iv = $nonce ?? random_bytes(self::NONCE_SIZE_LEGACY);
                if (strlen($iv) !== self::NONCE_SIZE_LEGACY) {
                    throw new InvalidArgumentException('Legacy CFB nonce must be 16 bytes');
                }
                $framed = $iv . pack('V', crc32($plaintext)) . $plaintext;
                $ciphertext = openssl_encrypt(
                    $framed,
                    $this->opensslCipher,
                    $this->key,
                    OPENSSL_RAW_DATA,
                    self::INITIAL_VECTOR
                );
                if ($ciphertext === false) {
                    throw new RuntimeException('AES-CFB encryption failed');
                }
                return $ciphertext;

            case self::MODE_XOR:
                $iv = $nonce ?? random_bytes(self::NONCE_SIZE_LEGACY);
                if (strlen($iv) !== self::NONCE_SIZE_LEGACY) {
                    throw new InvalidArgumentException('XOR nonce must be 16 bytes');
                }
                $framed = $iv . pack('V', crc32($plaintext)) . $plaintext;
                $len = strlen($framed);
                if ($len > strlen($this->xorTable)) {
                    throw new RuntimeException('Packet exceeds max XOR table size');
                }
                return $framed ^ substr($this->xorTable, 0, $len);
        }

        throw new RuntimeException("Unhandled crypto mode: {$this->mode}");
    }

    /**
     * 解密并校验线缆报文完整性。长度非法、篡改或认证失败时返回 null。
     */
    public function decrypt(string $wire): ?string
    {
        $len = strlen($wire);

        switch ($this->mode) {
            case self::MODE_NONE:
                return $wire;

            case self::MODE_AES_GCM:
                if ($len < self::GCM_NONCE_SIZE + self::GCM_TAG_SIZE) {
                    return null;
                }
                $iv = substr($wire, 0, self::GCM_NONCE_SIZE);
                $tag = substr($wire, -self::GCM_TAG_SIZE);
                $ciphertext = substr($wire, self::GCM_NONCE_SIZE, $len - self::GCM_NONCE_SIZE - self::GCM_TAG_SIZE);
                $plaintext = openssl_decrypt(
                    $ciphertext,
                    $this->opensslCipher,
                    $this->key,
                    OPENSSL_RAW_DATA,
                    $iv,
                    $tag,
                    ''
                );
                return $plaintext === false ? null : $plaintext;

            case self::MODE_AES_CFB:
                if ($len < self::LEGACY_HEADER_SIZE) {
                    return null;
                }
                $framed = openssl_decrypt(
                    $wire,
                    $this->opensslCipher,
                    $this->key,
                    OPENSSL_RAW_DATA,
                    self::INITIAL_VECTOR
                );
                if ($framed === false) {
                    return null;
                }
                $expectedCrc = unpack('V', $framed, self::NONCE_SIZE_LEGACY)[1];
                $plaintext = substr($framed, self::LEGACY_HEADER_SIZE);
                if ((crc32($plaintext) & 0xFFFFFFFF) !== $expectedCrc) {
                    return null;
                }
                return $plaintext;

            case self::MODE_XOR:
                if ($len < self::LEGACY_HEADER_SIZE || $len > strlen($this->xorTable)) {
                    return null;
                }
                $framed = $wire ^ substr($this->xorTable, 0, $len);
                $expectedCrc = unpack('V', $framed, self::NONCE_SIZE_LEGACY)[1];
                $plaintext = substr($framed, self::LEGACY_HEADER_SIZE);
                if ((crc32($plaintext) & 0xFFFFFFFF) !== $expectedCrc) {
                    return null;
                }
                return $plaintext;
        }

        return null;
    }
}
