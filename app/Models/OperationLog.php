<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 操作审计日志（《开发要求》9.3）。
 *
 * 由 App\Http\Middleware\RecordOperationLog 在关键写操作路由上自动落库；
 * 记录"谁在什么时候用什么参数做了什么"，payload 为已剔除敏感字段的请求参数（JSON）。
 * 只增不改，禁止软删除；库存流水本身就是审计依据，本表是补充。
 *
 * @property int $id
 * @property int|null $operator_id
 * @property string|null $operator_name
 * @property string $biz_type
 * @property int|null $biz_id
 * @property string|null $biz_no
 * @property string|null $method
 * @property string|null $path
 * @property array<string, mixed>|null $payload
 * @property string|null $ip
 * @property string|null $user_agent
 * @property int|null $http_status
 * @property int|null $response_code
 * @property int $status
 */
class OperationLog extends Model
{
    use HasFactory;

    protected $table = 'operation_log';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'operator_id',
        'operator_name',
        'biz_type',
        'biz_id',
        'biz_no',
        'method',
        'path',
        'payload',
        'ip',
        'user_agent',
        'http_status',
        'response_code',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'operator_id' => 'integer',
            'biz_id' => 'integer',
            'payload' => 'array',
            'http_status' => 'integer',
            'response_code' => 'integer',
            'status' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    // ---------- scope ----------

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfBizType(Builder $query, ?string $bizType): Builder
    {
        $bizType = trim((string) $bizType);

        return $bizType === '' ? $query : $query->where('operation_log.biz_type', $bizType);
    }

    /**
     * 业务类型前缀过滤（如 outbound.% 查全部领料相关操作）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfBizTypePrefix(Builder $query, string $prefix): Builder
    {
        $prefix = trim($prefix);

        return $prefix === '' ? $query : $query->where('operation_log.biz_type', 'like', $prefix.'%');
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfOperator(Builder $query, ?int $operatorId): Builder
    {
        return $operatorId === null ? $query : $query->where('operation_log.operator_id', $operatorId);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfBiz(Builder $query, string $bizType, ?int $bizId = null): Builder
    {
        $query->where('operation_log.biz_type', $bizType);

        return $bizId === null ? $query : $query->where('operation_log.biz_id', $bizId);
    }

    /**
     * 关键字：操作人姓名 / 单号 / 路径。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeKeyword(Builder $query, ?string $keyword): Builder
    {
        $keyword = trim((string) $keyword);

        if ($keyword === '') {
            return $query;
        }

        $like = '%'.$keyword.'%';

        return $query->where(function (Builder $q) use ($like): void {
            $q->where('operation_log.operator_name', 'like', $like)
                ->orWhere('operation_log.biz_no', 'like', $like)
                ->orWhere('operation_log.path', 'like', $like);
        });
    }

    /**
     * 时间范围（按 created_at）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeBetweenDates(Builder $query, mixed $from = null, mixed $to = null): Builder
    {
        if ($from !== null && $from !== '') {
            $query->where('operation_log.created_at', '>=', $from);
        }

        if ($to !== null && $to !== '') {
            $query->where('operation_log.created_at', '<=', $to);
        }

        return $query;
    }

    /**
     * 只看失败记录（排障）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeFailed(Builder $query): Builder
    {
        return $query->where('operation_log.status', 0);
    }

    // ---------- 辅助 ----------

    public function isSuccessful(): bool
    {
        return (int) $this->status === 1;
    }
}
