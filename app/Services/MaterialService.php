<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\ManageType;
use App\Exceptions\BusinessException;
use App\Models\BomItem;
use App\Models\InboundOrderItem;
use App\Models\Inventory;
use App\Models\Material;
use App\Models\MaterialCategory;
use App\Models\OutboundOrderItem;
use App\Models\ProjectMaterialSummary;
use App\Models\PurchaseOrderItem;
use App\Models\ReturnOrderItem;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * 物料与物料分类服务（《开发要求》4.1 / 7.2 物料模块，B 组）。
 *
 * - code 全局唯一（含软删行，与 DB 唯一索引口径一致，由 FormRequest 校验 40001）；
 * - 新建自动生成 8 位短码（App\Support\ShortCode，经 Material::assignQrCode）；
 * - 停用不物理删除（status=0）；删除为软删，且被库存/单据/BOM 引用时拒绝（40900）。
 */
class MaterialService
{
    /**
     * 物料分页列表：keyword / category_id（含子分类）/ status / manage_type。
     *
     * @param  array{keyword?: string|null, category_id?: int|null, status?: int|string|null, manage_type?: string|null, page: int, size: int}  $filters
     * @return LengthAwarePaginator<int, Material>
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = Material::query()->with('category');

        $query->keyword($filters['keyword'] ?? null);

        $categoryId = (int) ($filters['category_id'] ?? 0);
        if ($categoryId > 0) {
            $category = MaterialCategory::query()->find($categoryId);
            $query->ofCategories($category !== null ? $category->selfAndDescendantIds() : [$categoryId]);
        }

        if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== null) {
            $query->where('material.status', (int) $filters['status']);
        }

        $manageType = $filters['manage_type'] ?? null;
        if (is_string($manageType) && $manageType !== '') {
            $query->where('material.manage_type', $manageType);
        }

        return $query->orderByDesc('material.id')->paginate($filters['size'], ['*'], 'page', $filters['page']);
    }

    /**
     * 新建物料并生成短码。
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Material
    {
        // NOT NULL 列兜底默认值（与 DB 列默认一致）
        $data['status'] = (int) ($data['status'] ?? 1);
        $data['safety_qty'] = $data['safety_qty'] ?? 0;
        $data['unit'] = $data['unit'] ?? 'PCS';
        $data['manage_type'] = $data['manage_type'] ?? ManageType::QTY->value;

        $material = new Material($data);
        $material->assignQrCode();
        $material->save();

        return $material->refresh()->load('category');
    }

    /**
     * 更新物料（code 可改但唯一性由 FormRequest 保证；qr_code 不可改）。
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Material $material, array $data): Material
    {
        // null 视为未修改，避免把 NOT NULL 列写成 null
        foreach (['status', 'safety_qty', 'unit', 'manage_type'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] === null) {
                unset($data[$key]);
            }
        }

        $material->fill($data)->save();

        return $material->refresh()->load('category');
    }

    /**
     * 软删除物料；被引用时拒绝并提示改用停用。
     */
    public function delete(Material $material): void
    {
        $reference = $this->firstReference($material);

        if ($reference !== null) {
            throw new BusinessException(
                sprintf('物料[%s]已被%s引用，不能删除；如不再使用请停用', $material->code, $reference),
                ErrorCode::BUSINESS_CONFLICT,
            );
        }

        $material->delete();
    }

    // ---------- 物料分类 ----------

    /**
     * 新建分类。
     *
     * @param  array{parent_id?: int, name: string, sort?: int}  $data
     */
    public function createCategory(array $data): MaterialCategory
    {
        return MaterialCategory::query()->create($data);
    }

    /**
     * 更新分类；parent 不能是自己或自己的子孙（防环）。
     *
     * @param  array{parent_id?: int, name?: string, sort?: int}  $data
     */
    public function updateCategory(MaterialCategory $category, array $data): MaterialCategory
    {
        $parentId = (int) ($data['parent_id'] ?? $category->parent_id);

        if ($parentId === (int) $category->id) {
            throw new BusinessException('父分类不能是自身', ErrorCode::BUSINESS_CONFLICT);
        }

        if ($parentId > 0 && in_array($parentId, $category->selfAndDescendantIds(), true)) {
            throw new BusinessException('父分类不能是自身的子分类', ErrorCode::BUSINESS_CONFLICT);
        }

        $category->fill($data)->save();

        return $category->refresh();
    }

    /**
     * 删除分类（软删）；有子分类或挂有物料时拒绝。
     */
    public function deleteCategory(MaterialCategory $category): void
    {
        if (MaterialCategory::query()->ofParent((int) $category->id)->exists()) {
            throw new BusinessException('该分类下还有子分类，不能删除', ErrorCode::BUSINESS_CONFLICT);
        }

        if (Material::query()->where('category_id', $category->id)->exists()) {
            throw new BusinessException('该分类下还有物料，不能删除', ErrorCode::BUSINESS_CONFLICT);
        }

        $category->delete();
    }

    /**
     * 全量分类（树在 Resource 层组装），sort/id 升序。
     *
     * @return Collection<int, MaterialCategory>
     */
    public function allCategories(): Collection
    {
        return MaterialCategory::query()->ordered()->get();
    }

    /**
     * 物料是否被引用：返回第一个引用来源的中文名，null 表示未引用。
     */
    private function firstReference(Material $material): ?string
    {
        $checks = [
            '库存' => fn (): Builder => Inventory::query()->where('material_id', $material->id),
            'BOM' => fn (): Builder => BomItem::query()->where('material_id', $material->id),
            '入库单' => fn (): Builder => InboundOrderItem::query()->where('material_id', $material->id),
            '领料单' => fn (): Builder => OutboundOrderItem::query()->where('material_id', $material->id),
            '退库单' => fn (): Builder => ReturnOrderItem::query()->where('material_id', $material->id),
            '采购单' => fn (): Builder => PurchaseOrderItem::query()->where('material_id', $material->id),
            '消耗汇总' => fn (): Builder => ProjectMaterialSummary::query()->where('material_id', $material->id),
        ];

        foreach ($checks as $label => $query) {
            if ($query()->exists()) {
                return $label;
            }
        }

        return null;
    }
}
