<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Support\Qty;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 采购单出参（字段名与 purchase_order 表列名一致；数量/金额为字符串）。
 *
 * 派生合计（ordered_qty / received_qty / outstanding_qty / amount）优先按已加载明细计算，
 * 列表页无明细时回退到 withSum 带出的 ordered_qty / received_total_qty。
 *
 * @mixin PurchaseOrder
 */
class PurchaseOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PurchaseOrder $order */
        $order = $this->resource;

        [$ordered, $received, $amount] = $this->totals($order);

        return [
            'id' => (int) $order->id,
            'order_no' => (string) $order->order_no,
            'supplier_id' => $order->supplier_id === null ? null : (int) $order->supplier_id,
            // 派生：供应商冗余字段
            'supplier_code' => $order->supplier?->code,
            'supplier_name' => $order->supplier?->name,
            'project_id' => $order->project_id === null ? null : (int) $order->project_id,
            // 派生：直发项目冗余字段
            'project_code' => $order->project?->code,
            'project_name' => $order->project?->name,
            'status' => $order->status?->value,
            // 派生：状态中文名
            'status_label' => $order->status?->label(),
            // 派生：是否可登记到货 / 可取消 / 可编辑
            'can_receive' => $order->canReceive(),
            'can_cancel' => in_array($order->status?->value, ['DRAFT', 'ORDERED'], true),
            'is_editable' => $order->isEditable(),
            'ordered_at' => $order->ordered_at?->toDateString(),
            'expected_at' => $order->expected_at?->toDateString(),
            'created_by' => $order->created_by === null ? null : (int) $order->created_by,
            'created_by_name' => $order->createdBy?->name,
            'remark' => $order->remark,
            // 派生：采购总量 / 累计到货 / 待到货 / 金额
            'ordered_qty' => $ordered,
            'received_qty' => $received,
            'outstanding_qty' => $ordered === null || $received === null ? null : Qty::sub($ordered, $received),
            'amount' => $amount,
            'items_count' => $this->itemsCount($order),
            'items' => $order->relationLoaded('items')
                ? PurchaseOrderItemResource::collection($order->items)->resolve($request)
                : null,
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];
    }

    /**
     * 明细行数：列表页取 withCount 带出的 items_count，详情页按已加载关系计算。
     */
    private function itemsCount(PurchaseOrder $order): ?int
    {
        $count = $order->getAttribute('items_count');

        if ($count !== null) {
            return (int) $count;
        }

        return $order->relationLoaded('items') ? count($order->items) : null;
    }

    /**
     * @return array{0: string|null, 1: string|null, 2: string|null}
     */
    private function totals(PurchaseOrder $order): array
    {
        if ($order->relationLoaded('items')) {
            $ordered = Qty::ZERO;
            $received = Qty::ZERO;
            $amount = '0.00';

            foreach ($order->items as $item) {
                if (! $item instanceof PurchaseOrderItem) {
                    continue;
                }

                $ordered = Qty::add($ordered, $item->qty);
                $received = Qty::add($received, $item->received_qty);
                $amount = bcadd($amount, $item->amount(), 2);
            }

            return [$ordered, $received, $amount];
        }

        $ordered = $order->getAttribute('ordered_qty');
        $received = $order->getAttribute('received_total_qty');

        return [
            $ordered === null ? null : Qty::normalize($ordered),
            $received === null ? null : Qty::normalize($received),
            null,
        ];
    }
}
