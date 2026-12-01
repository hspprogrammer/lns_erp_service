<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;
use Stringable;

/**
 * 数量运算工具（《开发要求》7.1 / docs/CONVENTIONS.md 2）。
 *
 * 规则：
 *  - 数量一律 DECIMAL(14,3)，**以字符串在系统内流转**，禁止 float 直接比较/累加（浮点误差）；
 *  - 所有加减乘比较都走 bcmath（scale=3），入参可为 null / int / float / 数字字符串，内部先 normalize；
 *  - 超出 3 位小数按四舍五入（与 MySQL DECIMAL 存储行为一致），结果为 -0.000 时归一为 0.000。
 */
final class Qty
{
    /**
     * 数量精度（与 DECIMAL(14,3) 一致）。
     */
    public const SCALE = 3;

    /**
     * 零值字面量。
     */
    public const ZERO = '0.000';

    private function __construct() {}

    /**
     * 零值：'0.000'。
     */
    public static function zero(): string
    {
        return self::ZERO;
    }

    /**
     * 归一化为 3 位小数字符串；null / '' 视为 0；非法值抛 InvalidArgumentException。
     */
    public static function normalize(mixed $v): string
    {
        if ($v === null) {
            return self::ZERO;
        }

        return self::fixScale(self::toDecimalString($v), self::SCALE);
    }

    /**
     * 加法：a + b。
     */
    public static function add(mixed $a, mixed $b): string
    {
        return bcadd(self::normalize($a), self::normalize($b), self::SCALE);
    }

    /**
     * 减法：a - b。
     */
    public static function sub(mixed $a, mixed $b): string
    {
        return bcsub(self::normalize($a), self::normalize($b), self::SCALE);
    }

    /**
     * 乘法：a × b（默认 3 位，金额传 scale=2）。先高精度相乘再四舍五入，避免截断误差。
     */
    public static function mul(mixed $a, mixed $b, int $scale = self::SCALE): string
    {
        $raw = bcmul(self::normalize($a), self::normalize($b), $scale + 4);

        return self::fixScale($raw, max(0, $scale));
    }

    /**
     * 取负：-v（保留 3 位；0 不产生 -0.000）。
     */
    public static function neg(mixed $v): string
    {
        $value = self::normalize($v);

        if (bccomp($value, '0', self::SCALE) === 0) {
            return self::ZERO;
        }

        return str_starts_with($value, '-') ? substr($value, 1) : '-'.$value;
    }

    /**
     * 绝对值（保留 3 位）。
     */
    public static function abs(mixed $v): string
    {
        $value = self::normalize($v);

        return str_starts_with($value, '-') ? substr($value, 1) : $value;
    }

    /**
     * 多数求和（明细行合计），空数组返回 '0.000'。
     *
     * @param  iterable<mixed>  $values
     */
    public static function sum(iterable $values): string
    {
        $total = self::ZERO;

        foreach ($values as $value) {
            $total = bcadd($total, self::normalize($value), self::SCALE);
        }

        return $total;
    }

    /**
     * 比较：-1 / 0 / 1（bccomp，字符串安全）。
     */
    public static function compare(mixed $a, mixed $b): int
    {
        return bccomp(self::normalize($a), self::normalize($b), self::SCALE);
    }

    public static function gt(mixed $a, mixed $b): bool
    {
        return self::compare($a, $b) > 0;
    }

    public static function gte(mixed $a, mixed $b): bool
    {
        return self::compare($a, $b) >= 0;
    }

    public static function lt(mixed $a, mixed $b): bool
    {
        return self::compare($a, $b) < 0;
    }

    public static function lte(mixed $a, mixed $b): bool
    {
        return self::compare($a, $b) <= 0;
    }

    public static function eq(mixed $a, mixed $b): bool
    {
        return self::compare($a, $b) === 0;
    }

    public static function isZero(mixed $v): bool
    {
        return self::eq($v, '0');
    }

    public static function isPositive(mixed $v): bool
    {
        return self::gt($v, '0');
    }

    public static function isNegative(mixed $v): bool
    {
        return self::lt($v, '0');
    }

    /**
     * 取两者中较小 / 较大值（用于"剩余可领"裁剪）。
     */
    public static function min(mixed $a, mixed $b): string
    {
        return self::lte($a, $b) ? self::normalize($a) : self::normalize($b);
    }

    public static function max(mixed $a, mixed $b): string
    {
        return self::gte($a, $b) ? self::normalize($a) : self::normalize($b);
    }

    /**
     * 任意入参转成 bcmath 可识别的十进制字符串（不带精度处理）。
     */
    private static function toDecimalString(mixed $v): string
    {
        if ($v instanceof Stringable) {
            $v = (string) $v;
        }

        if (is_int($v)) {
            return (string) $v;
        }

        if (is_float($v)) {
            if (! is_finite($v)) {
                throw new InvalidArgumentException('数量不能为 NAN / INF');
            }

            // %F 与 locale 无关，且不会输出科学计数法
            return sprintf('%.10F', $v);
        }

        if (! is_string($v)) {
            throw new InvalidArgumentException('数量必须是数字或数字字符串，收到：'.get_debug_type($v));
        }

        $value = trim($v);

        if ($value === '') {
            return '0';
        }

        if (! is_numeric($value)) {
            throw new InvalidArgumentException(sprintf('非法数量值：%s', $v));
        }

        // 兼容 "1e3" 这类科学计数法字符串
        if (stripos($value, 'e') !== false) {
            return sprintf('%.10F', (float) $value);
        }

        return $value;
    }

    /**
     * 统一精度：不足补零，超出按四舍五入（half-up），并消除 -0.000。
     */
    private static function fixScale(string $numeric, int $scale): string
    {
        $negative = str_starts_with($numeric, '-');
        $body = ltrim($numeric, '+-');

        [$intPart, $decPart] = array_pad(explode('.', $body, 2), 2, '');
        $intPart = $intPart === '' ? '0' : $intPart;

        if (strlen($decPart) > $scale) {
            $nextDigit = (int) $decPart[$scale];
            $body = $intPart.'.'.($scale > 0 ? substr($decPart, 0, $scale) : '');
            $body = rtrim($body, '.');

            if ($nextDigit >= 5) {
                $step = $scale > 0 ? '0.'.str_repeat('0', $scale - 1).'1' : '1';
                $body = bcadd($body, $step, $scale);
            }
        } else {
            $body = $scale > 0 ? $intPart.'.'.str_pad($decPart, $scale, '0') : $intPart;
        }

        $result = bcadd(($negative ? '-' : '').$body, '0', $scale);
        $zero = $scale > 0 ? '0.'.str_repeat('0', $scale) : '0';

        // 消除 -0.000（bccomp 认为 -0.000 与 0 相等）
        return bccomp($result, '0', $scale) === 0 ? $zero : $result;
    }
}
