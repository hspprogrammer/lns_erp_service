<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * 二维码短码生成（《开发要求》6.1 / docs/CONVENTIONS.md 4）。
 *
 * - 字母表：Base32 去掉易混淆字符 0 / O / 1 / I，共 32 个字符；
 * - 长度 8 位（与 material.qr_code CHAR(8) 一致，路由约束 [A-Z2-9]{6,12}）；
 * - 用 random_int 保证密码学安全随机；
 * - 二维码只编码 URL（{qr_base_url}/s/{shortCode}），不含业务信息。
 */
final class ShortCode
{
    /**
     * Base32 字母表（去掉 0/O/1/I）。
     */
    public const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public const DEFAULT_LENGTH = 8;

    /**
     * 唯一性重试上限（32^8 ≈ 1.1 万亿，正常情况一次命中）。
     */
    public const MAX_ATTEMPTS = 50;

    private function __construct() {}

    /**
     * 生成随机短码。
     */
    public static function generate(int $length = self::DEFAULT_LENGTH): string
    {
        if ($length < 1 || $length > 32) {
            throw new InvalidArgumentException('短码长度必须在 1~32 之间');
        }

        $max = strlen(self::ALPHABET) - 1;
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }

        return $code;
    }

    /**
     * 生成 material.qr_code 全局唯一短码。
     *
     * 直接查 material 表（不走 Eloquent 模型，避免与 Material 形成循环依赖），
     * 且**不过滤软删除行**：软删除物料仍占用唯一索引，短码不能复用。
     */
    public static function uniqueForMaterial(int $length = self::DEFAULT_LENGTH, int $maxAttempts = self::MAX_ATTEMPTS): string
    {
        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $code = self::generate($length);

            if (! DB::table('material')->where('qr_code', $code)->exists()) {
                return $code;
            }
        }

        throw new RuntimeException(sprintf('短码生成失败：连续 %d 次与 material.qr_code 冲突', $maxAttempts));
    }
}
