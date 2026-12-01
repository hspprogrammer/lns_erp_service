<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PurchaseOrderItem;
use App\Support\Qty;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 采购单明细出参（字段名与 purchase_order_item 表列名一致；数量/金额为字符串）。
 *
 * @mixin PurchaseOrderItem
 */
class PurchaseOrderItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PurchaseOrderItem $item */
        $item = $this->resource;
        $material = $item->material;

        return [
            'id' => (int) $item->id,
            'order_id' => (int) $item->order_id,
            'material_id' => (int) $item->material_id,
            // 派生：物料冗余字段
            'material_code' => $material?->code,
            'material_name' => $material?->name,
            'spec' => $material?->spec,
            'unit' => $material?->unit,
            'qty' => (string) $item->qty,
            'received_qty' => (string) $item->received_qty,
            // 派生：未到货数量 = qty - received_qty（前端契约字段名 unreceived_qty）
            'unreceived_qty' => Qty::sub($item->qty, $item->received_qty),
            // 派生：同上，别名（部分页面/接口文档使用 outstanding_qty）
            'outstanding_qty' => Qty::sub($item->qty, $item->received_qty),
            'unit_price' => $item->unit_price === null ? null : (string) $item->unit_price,
            // 派生：行金额 = qty × unit_price
            'amount' => $item->amount(),
            'source' => $item->source?->value,
            // 派生：来源中文名（WAREHOUSE=入库 / PURCHASE=直发）
            'source_label' => $item->source?->label(),
            // 派生：该行是否已全部到货
            'is_fully_received' => $item->isFullyReceived(),
            'remark' => $item->remark,
        ];
    }
}
