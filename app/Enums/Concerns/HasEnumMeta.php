<?php

declare(strict_types=1);

namespace App\Enums\Concerns;

/**
 * 枚举元信息 trait（《开发要求》7.1 数量/金额字符串传输、docs/CONVENTIONS.md 4）。
 *
 * 供 app/Enums 下的**字符串枚举**统一使用，提供前端字典接口（GET /api/v1/enums）
 * 与 FormRequest 校验（Rule::enum(Xxx::class)）所需的最小能力：
 *
 *  - label()          中文名（各枚举必须自行实现，见下方默认实现的说明）
 *  - options()        [['value' => 'RAW', 'label' => '原料仓'], ...]
 *  - values()         ['RAW', 'SEMI', ...]，可直接喂给 Rule::in()
 *  - map()            ['RAW' => '原料仓', ...]
 *  - tryFromOrNull()  宽松转换：非法值返回 null，不抛 ValueError
 *  - isValid()        判断某个入参是否合法枚举值
 *
 * 说明：trait 里的 label() 只是**兜底实现**（原样返回枚举值），
 * 不用 abstract 是为了避免"枚举 + 抽象 trait 方法"在不同 PHP 版本上的兼容风险；
 * 本项目的 12 个业务枚举全部显式实现了 label()，兜底分支不会被触发。
 */
trait HasEnumMeta
{
    /**
     * 中文名（业务枚举必须覆写本方法）。
     */
    public function label(): string
    {
        return $this->value;
    }

    /**
     * 下拉选项：[['value' => ..., 'label' => ...], ...]。
     *
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[] = ['value' => $case->value, 'label' => $case->label()];
        }

        return $options;
    }

    /**
     * 全部合法值，供 Rule::in(...) / 前端校验使用。
     *
     * @return list<string>
     */
    public static function values(): array
    {
        $values = [];

        foreach (self::cases() as $case) {
            $values[] = $case->value;
        }

        return $values;
    }

    /**
     * value => label 映射表。
     *
     * @return array<string, string>
     */
    public static function map(): array
    {
        $map = [];

        foreach (self::cases() as $case) {
            $map[$case->value] = $case->label();
        }

        return $map;
    }

    /**
     * 宽松转换：null / '' / 非法值一律返回 null，不抛异常。
     * 已经是对应枚举实例时原样返回（便于 Service 层兼容 enum|string 入参）。
     */
    public static function tryFromOrNull(mixed $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }

        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value) || is_array($value) || is_object($value)) {
            return null;
        }

        return self::tryFrom((string) $value);
    }

    /**
     * 入参是否为合法枚举值。
     */
    public static function isValid(mixed $value): bool
    {
        return self::tryFromOrNull($value) !== null;
    }
}
