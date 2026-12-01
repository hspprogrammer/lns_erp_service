<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * BOM 版本对比出参（GET /bom/versions/{a}/diff/{b}）。
 *
 * changed 行带 before_qty/after_qty、before_source/after_source、before_status/after_status；
 * summary 为计数（added / removed / changed / unchanged）。
 */
class BomVersionDiffResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $diff */
        $diff = $this->resource;

        return [
            'version_a' => $diff['version_a'] ?? null,
            'version_b' => $diff['version_b'] ?? null,
            'added' => $diff['added'] ?? [],
            'removed' => $diff['removed'] ?? [],
            'changed' => $diff['changed'] ?? [],
            'summary' => $diff['summary'] ?? [],
        ];
    }
}
