<?php

declare(strict_types=1);

namespace Plugins\uub_sms_bazaar\Support;

/**
 * 内容指纹：simhash64（近似去重）+ md5（精确去重）+ 海明距离。
 * 中文按二字分词、英文数字按词切分，纯 PHP 无依赖。
 * 64 位运算一律拆为高/低 32 位两段处理，规避 PHP 有符号整数上限与 float 静默转换。
 */
final class ContentFingerprint
{
    /** @return string 32 位精确哈希 */
    public static function exact(string $content): string
    {
        return md5($content);
    }

    /** 联系方式归一：小写 + 去空白与常见分隔符，供 contact_key 判等 */
    public static function normalizeContact(string $contact): string
    {
        return (string)preg_replace('/[\s\-()]/', '', mb_strtolower($contact, 'UTF-8'));
    }

    /** @return string 16 位十六进制 simhash64 */
    public static function simhash(string $content): string
    {
        $tokens = self::tokenize($content);
        if (!$tokens) {
            return str_repeat('0', 16);
        }
        $counts = array_count_values($tokens);
        $bits = array_fill(0, 64, 0);
        foreach ($counts as $token => $weight) {
            /* 纯数字 token 会被 PHP 转为 int 数组键，此处显式转回 string */
            list($hi, $lo) = self::hash64((string)$token);
            for ($i = 0; $i < 32; $i++) {
                $bits[$i] += (($lo >> $i) & 1) ? $weight : -$weight;
                $bits[$i + 32] += (($hi >> $i) & 1) ? $weight : -$weight;
            }
        }
        $lo = 0;
        $hi = 0;
        for ($i = 0; $i < 32; $i++) {
            if ($bits[$i] > 0) {
                $lo |= (1 << $i);
            }
            if ($bits[$i + 32] > 0) {
                $hi |= (1 << $i);
            }
        }
        return sprintf('%08x%08x', $hi, $lo);
    }

    public static function hamming(string $a, string $b): int
    {
        return self::popcount((int)hexdec(substr($a, 0, 8)) ^ (int)hexdec(substr($b, 0, 8)))
            + self::popcount((int)hexdec(substr($a, 8, 8)) ^ (int)hexdec(substr($b, 8, 8)));
    }

    /** @return string[] 中文二字分词 + 英文数字词元 */
    private static function tokenize(string $content): array
    {
        $normalized = (string)preg_replace('/\s+/u', ' ', mb_strtolower(trim($content), 'UTF-8'));
        $tokens = [];
        if (!preg_match_all('/([\x{4e00}-\x{9fa5}]+)|([a-z0-9_]{1,32})/u', $normalized, $matches)) {
            return $tokens;
        }
        foreach ($matches[0] as $segment) {
            if (preg_match('/[\x{4e00}-\x{9fa5}]/u', $segment)) {
                $length = mb_strlen($segment, 'UTF-8');
                if ($length === 1) {
                    $tokens[] = $segment;
                    continue;
                }
                for ($i = 0; $i + 1 < $length; $i++) {
                    $tokens[] = mb_substr($segment, $i, 2, 'UTF-8');
                }
            } else {
                $tokens[] = $segment;
            }
        }
        return $tokens;
    }

    /** @return array [高32位, 低32位]（各段均在 int 安全范围内） */
    private static function hash64(string $token): array
    {
        $hex = substr(md5($token), 0, 16);
        return [(int)hexdec(substr($hex, 0, 8)), (int)hexdec(substr($hex, 8, 8))];
    }

    private static function popcount(int $value): int
    {
        $count = 0;
        while ($value) {
            $count += $value & 1;
            $value >>= 1;
        }
        return $count;
    }

    private function __construct()
    {
    }
}
