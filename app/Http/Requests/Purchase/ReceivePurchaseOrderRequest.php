<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchase;

use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 采购到货登记（《开发要求》5.4 / docs/CONVENTIONS.md 7.2、7.3）。
 *
 * mode=WAREHOUSE：必填 warehouse_id，走 A 组契约 InboundOrderService::createFromPurchase()；
 * mode=DIRECT   ：直发项目现场，project_id 必填（缺省取采购单上的 project_id），不动 inventory。
 * 超量到货由 PurchaseService 按 received_qty 累计校验（40900）。
 */
class ReceivePurchaseOrderRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'mode' => ['required', Rule::in(['WAREHOUSE', 'DIRECT'])],
            'warehouse_id' => ['nullable', 'integer', 'min:1', 'required_if:mode,WAREHOUSE', 'exists:warehouse,id'],
            'project_id' => ['nullable', 'integer', 'min:1', 'exists:project,id'],
            'remark' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.purchase_order_item_id' => ['nullable', 'integer', 'min:1'],
            'items.*.material_id' => ['nullable', 'integer', 'min:1', 'required_without:items.*.purchase_order_item_id'],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:99999999999'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'items.*.remark' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'mode' => '到货方式',
            'warehouse_id' => '入库仓库',
            'project_id' => '直发项目',
            'remark' => '备注',
            'items' => '到货明细',
            'items.*.purchase_order_item_id' => '采购单明细',
            'items.*.material_id' => '物料',
            'items.*.qty' => '到货数量',
            'items.*.unit_price' => '单价',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'mode.required' => '请指定到货方式（WAREHOUSE / DIRECT）',
            'mode.in' => '到货方式只能是 WAREHOUSE 或 DIRECT',
            'warehouse_id.required_if' => '入库到货（mode=WAREHOUSE）必须指定仓库',
            'items.required' => '到货明细不能为空',
            'items.*.qty.gt' => '到货数量必须大于 0',
            'items.*.material_id.required_without' => '到货明细必须提供 purchase_order_item_id 或 material_id',
        ];
    }
}
