<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\BizType;
use App\Enums\BomItemSource;
use App\Enums\BomStatus;
use App\Enums\Concerns\HasEnumMeta;
use App\Enums\Discipline;
use App\Enums\ErrorCode;
use App\Enums\InboundStatus;
use App\Enums\InboundType;
use App\Enums\ManageType;
use App\Enums\OutboundStatus;
use App\Enums\ProjectStatus;
use App\Enums\PurchaseStatus;
use App\Enums\ReturnStatus;
use App\Enums\WarehouseType;
use App\Services\InventoryService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 枚举元信息补强（HasEnumMeta / ErrorCode / BizType 口径）。
 */
class EnumMetaTest extends TestCase
{
    /**
     * 使用 HasEnumMeta 的全部业务枚举。
     *
     * @return array<string, array{0: class-string}>
     */
    public static function enumProvider(): array
    {
        return [
            'BizType' => [BizType::class],
            'BomItemSource' => [BomItemSource::class],
            'BomStatus' => [BomStatus::class],
            'Discipline' => [Discipline::class],
            'InboundStatus' => [InboundStatus::class],
            'InboundType' => [InboundType::class],
            'ManageType' => [ManageType::class],
            'OutboundStatus' => [OutboundStatus::class],
            'ProjectStatus' => [ProjectStatus::class],
            'PurchaseStatus' => [PurchaseStatus::class],
            'ReturnStatus' => [ReturnStatus::class],
            'WarehouseType' => [WarehouseType::class],
        ];
    }

    #[DataProvider('enumProvider')]
    public function test_label_is_translated_and_not_the_raw_value(string $class): void
    {
        /** @var list<HasEnumMeta> $cases */
        $cases = $class::cases();
        $this->assertNotEmpty($cases);

        foreach ($cases as $case) {
            $label = $case->label();
            $this->assertNotSame('', $label, $class.' 缺少中文名');
            $this->assertNotSame($case->value, $label, $class.' 的 label 不得等于原始值（须覆写 label()）');
            $this->assertSame(trim($label), $label);
            $this->assertMatchesRegularExpression('/\p{Han}/u', $label, $case->value.' 的中文名应为中文');
        }
    }

    #[DataProvider('enumProvider')]
    public function test_options_values_map_are_consistent(string $class): void
    {
        /** @var list<HasEnumMeta> $cases */
        $cases = $class::cases();
        $expected = array_map(fn ($case) => [$case->value, $case->label()], $cases);

        $options = $class::options();
        $this->assertCount(count($cases), $options);
        foreach ($options as $index => $option) {
            $this->assertSame(['value', 'label'], array_keys($option));
            $this->assertSame($expected[$index][0], $option['value']);
            $this->assertSame($expected[$index][1], $option['label']);
        }

        $values = $class::values();
        $this->assertSame(array_column($expected, 0), $values);
        $this->assertCount(count(array_unique($values)), $values, '枚举值不得重复');

        $map = $class::map();
        $this->assertSame($values, array_keys($map));
        $this->assertSame(array_column($expected, 1), array_values($map));
    }

    #[DataProvider('enumProvider')]
    public function test_try_from_or_null_and_is_valid(string $class): void
    {
        /** @var list<HasEnumMeta> $cases */
        $cases = $class::cases();
        $first = $cases[0];

        // 合法值 / 实例本身
        $this->assertSame($first, $class::tryFromOrNull($first->value));
        $this->assertSame($first, $class::tryFromOrNull($first));
        $this->assertTrue($class::isValid($first->value));
        $this->assertTrue($class::isValid($first));

        // 非法值一律 null，且不抛异常
        foreach (['NO_SUCH_VALUE', '', null, 0, '0', true, false, [], ['A'], new \stdClass] as $dirty) {
            $this->assertNull($class::tryFromOrNull($dirty), '脏值应返回 null：'.get_debug_type($dirty));
            $this->assertFalse($class::isValid($dirty));
        }
    }

    public function test_trait_fallback_label_returns_raw_value(): void
    {
        // 未覆写 label() 时走 trait 兜底实现（原样返回枚举值）
        $this->assertSame('A', EnumMetaProbe::A->label());
        $this->assertSame([['value' => 'A', 'label' => 'A'], ['value' => 'B', 'label' => 'B']], EnumMetaProbe::options());
        $this->assertSame(['A' => 'A', 'B' => 'B'], EnumMetaProbe::map());
        $this->assertTrue(EnumMetaProbe::isValid('A'));
        $this->assertNull(EnumMetaProbe::tryFromOrNull('C'));
    }

    public function test_error_code_http_status_and_messages(): void
    {
        $expected = [
            ErrorCode::SUCCESS->value => 200,
            ErrorCode::VALIDATION_FAILED->value => 422,
            ErrorCode::UNAUTHENTICATED->value => 401,
            ErrorCode::FORBIDDEN->value => 403,
            ErrorCode::DATA_FORBIDDEN->value => 403,
            ErrorCode::NOT_FOUND->value => 404,
            ErrorCode::METHOD_NOT_ALLOWED->value => 405,
            ErrorCode::BUSINESS_CONFLICT->value => 409,
            ErrorCode::TOO_MANY_REQUESTS->value => 429,
            ErrorCode::SERVER_ERROR->value => 500,
        ];

        $seen = [];
        foreach (ErrorCode::cases() as $case) {
            $seen[] = $case->value;
            $this->assertArrayHasKey($case->value, $expected, '未登记的错误码：'.$case->name);
            $this->assertSame($expected[$case->value], $case->httpStatus(), $case->name.' HTTP 状态码不符');
            $this->assertNotSame('', $case->defaultMessage(), $case->name.' 缺少默认文案');
            $this->assertMatchesRegularExpression('/\p{Han}|^ok$/u', $case->defaultMessage());
        }

        $this->assertCount(count(array_unique($seen)), $seen, '错误码不得重复');
        $this->assertSame('ok', ErrorCode::SUCCESS->defaultMessage());
        $this->assertSame(40301, ErrorCode::DATA_FORBIDDEN->value);
        $this->assertSame(40300, ErrorCode::FORBIDDEN->value);
    }

    public function test_error_code_from_code(): void
    {
        foreach (ErrorCode::cases() as $case) {
            $this->assertSame($case, ErrorCode::fromCode($case->value));
            $this->assertSame($case, ErrorCode::fromCode($case), '枚举入参应原样返回');
        }

        // 未知 code 兜底为 50000（不再抛 ValueError）
        foreach ([41999, 50001, -1, 0xFFFF] as $unknown) {
            $this->assertSame(ErrorCode::SERVER_ERROR, ErrorCode::fromCode($unknown));
        }
    }

    public function test_biz_type_affects_inventory_matches_service_contract(): void
    {
        $affecting = InventoryService::AFFECTING_BIZ_TYPES;
        $nonAffecting = InventoryService::NON_AFFECTING_BIZ_TYPES;
        $all = BizType::values();

        // 两份清单互斥且覆盖全部 BizType
        $this->assertSame([], array_intersect($affecting, $nonAffecting));
        $this->assertEqualsCanonicalizing($all, array_merge($affecting, $nonAffecting));

        foreach (BizType::cases() as $case) {
            $this->assertSame(
                in_array($case->value, $affecting, true),
                $case->affectsInventory(),
                $case->value.' 的库存口径与 InventoryService::AFFECTING_BIZ_TYPES 不一致',
            );
            $this->assertSame(
                in_array($case->value, $nonAffecting, true),
                ! $case->affectsInventory(),
            );
        }

        $this->assertTrue(BizType::PURCHASE_IN->affectsInventory());
        $this->assertFalse(BizType::SCRAP->affectsInventory());
        $this->assertFalse(BizType::DIRECT_OUT->affectsInventory());

        // 项目相关流水类型
        foreach (['OUT', 'RETURN', 'DIRECT_OUT'] as $value) {
            $this->assertTrue(BizType::from($value)->requiresProject(), $value.' 必须关联项目');
        }
        foreach (['PURCHASE_IN', 'TRANSFER', 'ADJUST', 'SCRAP'] as $value) {
            $this->assertFalse(BizType::from($value)->requiresProject(), $value.' 不强制关联项目');
        }
        $this->assertCount(7, BizType::cases());
    }

    public function test_outbound_status_flags(): void
    {
        $expected = [
            // value => [isFinal, isEditable, isCancellable, isPendingApproval]
            'DRAFT' => [false, true, true, false],
            'SUBMITTED' => [false, false, true, true],
            'APPROVED' => [false, false, true, false],
            'CONFIRMED' => [true, false, false, false],
            'CANCELLED' => [true, false, false, false],
        ];

        foreach (OutboundStatus::cases() as $case) {
            [$final, $editable, $cancellable, $pending] = $expected[$case->value];
            $this->assertSame($final, $case->isFinal(), $case->value);
            $this->assertSame($editable, $case->isEditable(), $case->value);
            $this->assertSame($cancellable, $case->isCancellable(), $case->value);
            $this->assertSame($pending, $case->isPendingApproval(), $case->value);
        }

        // 状态机：仅 DRAFT 可编辑，CONFIRMED / CANCELLED 为终态
        $this->assertSame(2, count(array_filter(OutboundStatus::cases(), fn ($c) => $c->isFinal())));
        $this->assertSame(1, count(array_filter(OutboundStatus::cases(), fn ($c) => $c->isEditable())));
    }

    public function test_return_status_and_bom_item_source_flags(): void
    {
        $this->assertTrue(ReturnStatus::DRAFT->isEditable());
        $this->assertFalse(ReturnStatus::DRAFT->isFinal());
        $this->assertTrue(ReturnStatus::CONFIRMED->isFinal());
        $this->assertFalse(ReturnStatus::CONFIRMED->isEditable());
        $this->assertTrue(ReturnStatus::CANCELLED->isFinal());
        $this->assertFalse(ReturnStatus::CANCELLED->isEditable());

        $this->assertFalse(BomItemSource::WAREHOUSE->isDirect());
        $this->assertTrue(BomItemSource::PURCHASE->isDirect());
        $this->assertSame('仓库领用', BomItemSource::WAREHOUSE->label());
        $this->assertSame('采购直发', BomItemSource::PURCHASE->label());

        // 其余枚举的布尔判定也走一遍，避免 label 之外的方法零覆盖
        $this->assertTrue(InboundStatus::CONFIRMED->isFinal());
        $this->assertFalse(InboundStatus::DRAFT->isFinal());
        $this->assertTrue(InboundStatus::CANCELLED->isFinal());
        $this->assertSame(3, count(InboundType::cases()));
        $this->assertSame(3, count(WarehouseType::cases()));
        $this->assertTrue(ManageType::QTY->isEnabled());
        $this->assertFalse(ManageType::BATCH->isEnabled());
        $this->assertFalse(ManageType::SERIAL->isEnabled());
        $this->assertNotEmpty(Discipline::values());
        $this->assertNotEmpty(BomStatus::values());
        $this->assertNotEmpty(ProjectStatus::values());
        $this->assertNotEmpty(PurchaseStatus::values());
    }
}

/**
 * 仅用于覆盖 HasEnumMeta 的 label() 兜底实现（业务枚举均自行覆写了 label）。
 */
enum EnumMetaProbe: string
{
    use HasEnumMeta;

    case A = 'A';
    case B = 'B';
}
