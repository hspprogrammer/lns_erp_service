<?php

declare(strict_types=1);

namespace App\Http\Requests\Bom;

use App\Enums\BomItemSource;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 整体提交 BOM 草稿明细（《开发要求》5.3 / docs/CONVENTIONS.md 7.3）。
 *
 * - 只有 DRAFT 可编辑，否则 BomService 返回 40900；
 * - items 为**全量**提交：未出现的行视为删除，已发生领料的行会被后端拒绝（40900）；
 * - change_reason 必填（发布时首个版本可空，编辑一律要求填写）。
 */
class UpdateBomVersionRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'change_reason' => ['required', 'string', 'max:255'],
            'items' => ['present', 'array', 'max:1000'],
            'items.*.id' => ['nullable', 'integer', 'min:1'],
            'items.*.material_id' => ['required', 'integer', 'min:1', 'exists:material,id', 'distinct'],
            'items.*.qty' => ['required', 'numeric', 'min:0', 'max:99999999999'],
            'items.*.source' => ['required', Rule::in(BomItemSource::values())],
            'items.*.status' => ['nullable', 'integer', Rule::in([0, 1])],
            'items.*.remark' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'change_reason' => '变更原因',
            'items' => 'BOM 明细',
            'items.*.material_id' => '物料',
            'items.*.qty' => '需求数量',
            'items.*.source' => '物料来源',
            'items.*.status' => '行状态',
            'items.*.remark' => '行备注',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'change_reason.required' => '编辑 BOM 必须填写变更原因',
            'items.present' => '请整体提交 BOM 明细（items）',
            'items.*.material_id.distinct' => 'BOM 明细中物料不能重复',
            'items.*.qty.min' => '需求数量不能为负数',
            'items.*.source.in' => '物料来源只能是 WAREHOUSE 或 PURCHASE',
        ];
    }
}
