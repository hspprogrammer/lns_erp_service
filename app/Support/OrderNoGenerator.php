<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * 单号生成器（docs/CONVENTIONS.md 4）。
 *
 * 格式：前缀 + Ymd + 4 位当日序号，例如 OB202611300001（长度 14，列 VARCHAR(32) 足够）。
 *
 * 并发实现说明（CACHE_STORE=database，无 Redis）：
 *  1. Cache::lock(prefix+date) 串行化"取号"这段极短临界区（database 驱动走 cache_locks 表 + 行锁）；
 *  2. 锁内 Cache::add(key, 0) 初始化计数器（database 驱动是 insertOrIgnore，唯一键天然原子），
 *     再 Cache::increment(key)（database 驱动内部是事务 + lockForUpdate 的原子自增）；
 *  3. 取号后回查业务表 order_no 是否已存在：若缓存被清理导致计数器漂移，
 *     用 DB 当日最大序号重建计数器后重试（最多 MAX_RETRY 次），保证唯一索引不冲突；
 *  4. 计数器 TTL 到当日结束 + 缓冲，跨天自动换 key。
 *
 * 注意：generate() 只是"取号"，不写业务表；调用方必须在自己的事务里落库。
 */
final class OrderNoGenerator
{
    /** 入库单（type=PURCHASE / ADJUST_IN）。 */
    public const PREFIX_INBOUND = 'IN';

    /** 退库入库单（inbound_order.type=RETURN_IN，与退库单 RT 区分）。 */
    public const PREFIX_RETURN_IN = 'RN';

    /** 领料出库单。 */
    public const PREFIX_OUTBOUND = 'OB';

    /** 项目退库单。 */
    public const PREFIX_RETURN = 'RT';

    /** 采购单。 */
    public const PREFIX_PURCHASE = 'PO';

    public const SEQ_LENGTH = 4;

    private const MAX_RETRY = 5;

    private const LOCK_SECONDS = 10;

    /**
     * 前缀 => 单号所在表（用于冲突回查与计数器重建）。
     *
     * @var array<string, string>
     */
    private const TABLE_MAP = [
        self::PREFIX_INBOUND => 'inbound_order',
        self::PREFIX_RETURN_IN => 'inbound_order',
        self::PREFIX_OUTBOUND => 'outbound_order',
        self::PREFIX_RETURN => 'return_order',
        self::PREFIX_PURCHASE => 'purchase_order',
    ];

    private function __construct() {}

    /**
     * 生成单号。$date 传 null 时取当天（应用时区 Asia/Shanghai）。
     */
    public static function generate(string $prefix, ?string $date = null): string
    {
        $prefix = strtoupper(trim($prefix));

        if (preg_match('/^[A-Z]{2,6}$/', $prefix) !== 1) {
            throw new InvalidArgumentException(sprintf('非法单号前缀：%s', $prefix));
        }

        $date ??= now()->format('Ymd');

        if (preg_match('/^\d{8}$/', $date) !== 1) {
            throw new InvalidArgumentException(sprintf('非法单号日期：%s（应为 Ymd）', $date));
        }

        for ($attempt = 1; $attempt <= self::MAX_RETRY; $attempt++) {
            $orderNo = $prefix.$date.str_pad((string) self::nextSequence($prefix, $date), self::SEQ_LENGTH, '0', STR_PAD_LEFT);

            if (! self::orderNoExists($prefix, $orderNo)) {
                return $orderNo;
            }

            // 计数器漂移（缓存被清）：用 DB 当日最大序号重建后重试
            self::resyncCounter($prefix, $date);
        }

        throw new RuntimeException(sprintf('单号生成失败：%s%s 连续 %d 次冲突', $prefix, $date, self::MAX_RETRY));
    }

    // ---------- 业务快捷方法 ----------

    public static function inbound(): string
    {
        return self::generate(self::PREFIX_INBOUND);
    }

    public static function returnInbound(): string
    {
        return self::generate(self::PREFIX_RETURN_IN);
    }

    public static function outbound(): string
    {
        return self::generate(self::PREFIX_OUTBOUND);
    }

    public static function returnOrder(): string
    {
        return self::generate(self::PREFIX_RETURN);
    }

    public static function purchase(): string
    {
        return self::generate(self::PREFIX_PURCHASE);
    }

    // ---------- 内部实现 ----------

    /**
     * 锁内原子自增，返回当日序号（从 1 开始）。
     */
    private static function nextSequence(string $prefix, string $date): int
    {
        $counterKey = self::counterKey($prefix, $date);

        try {
            $sequence = Cache::lock(self::lockKey($prefix, $date), self::LOCK_SECONDS)
                ->block(self::LOCK_SECONDS, function () use ($counterKey): int {
                    Cache::add($counterKey, 0, self::counterTtl());

                    $next = Cache::increment($counterKey);

                    if (! is_int($next) || $next <= 0) {
                        throw new RuntimeException('单号计数器自增失败');
                    }

                    return $next;
                });
        } catch (LockTimeoutException $e) {
            throw new RuntimeException('单号生成繁忙，请重试', 0, $e);
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException('单号生成失败：'.$e->getMessage(), 0, $e);
        }

        if ($sequence === null || (int) $sequence <= 0) {
            throw new RuntimeException('单号生成失败：未取得有效序号');
        }

        return (int) $sequence;
    }

    /**
     * 单号是否已被占用（未知前缀不回查，直接放行由唯一索引兜底）。
     */
    private static function orderNoExists(string $prefix, string $orderNo): bool
    {
        $table = self::TABLE_MAP[$prefix] ?? null;

        return $table !== null && DB::table($table)->where('order_no', $orderNo)->exists();
    }

    /**
     * 用业务表当日最大序号重建计数器。
     */
    private static function resyncCounter(string $prefix, string $date): void
    {
        $counterKey = self::counterKey($prefix, $date);
        $table = self::TABLE_MAP[$prefix] ?? null;
        $current = (int) Cache::get($counterKey, 0);

        if ($table === null) {
            Cache::put($counterKey, $current + 1, self::counterTtl());

            return;
        }

        $prefixLen = strlen($prefix.$date);
        $maxSeq = (int) DB::table($table)
            ->where('order_no', 'like', $prefix.$date.'%')
            ->max(DB::raw('CAST(SUBSTRING(order_no, '.($prefixLen + 1).') AS UNSIGNED)'));

        Cache::put($counterKey, max($maxSeq, $current), self::counterTtl());
    }

    private static function counterKey(string $prefix, string $date): string
    {
        return sprintf('wms:order_no:seq:%s:%s', $prefix, $date);
    }

    private static function lockKey(string $prefix, string $date): string
    {
        return sprintf('wms:order_no:lock:%s:%s', $prefix, $date);
    }

    /**
     * 计数器存活到当天结束（+60s 缓冲），跨天自然换 key。
     */
    private static function counterTtl(): int
    {
        $seconds = (int) abs((float) now()->diffInSeconds(now()->endOfDay()));

        return max(60, $seconds + 60);
    }
}
