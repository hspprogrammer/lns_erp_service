<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Models\Warehouse;
use App\Support\OrderNoGenerator;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Mockery;
use RuntimeException;
use Tests\TestCase;
use Throwable;
use TypeError;

/**
 * 单号生成器补强（《开发要求》10.2）：格式、序号递增、前缀/日期隔离、并发取号唯一、缓存漂移回查重建。
 */
class OrderNoGeneratorTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '20261130';

    public function test_format_is_prefix_plus_date_plus_four_digits(): void
    {
        $no = OrderNoGenerator::generate('OB', self::DATE);

        $this->assertSame('OB202611300001', $no);
        $this->assertSame(14, strlen($no));
        $this->assertMatchesRegularExpression('/^OB20261130\d{4}$/', $no);
    }

    public function test_sequence_increments_within_same_day(): void
    {
        $numbers = [
            OrderNoGenerator::generate('OB', self::DATE),
            OrderNoGenerator::generate('OB', self::DATE),
            OrderNoGenerator::generate('OB', self::DATE),
        ];

        $this->assertSame(
            ['OB202611300001', 'OB202611300002', 'OB202611300003'],
            $numbers,
        );
        $this->assertSame($numbers, array_unique($numbers));
    }

    public function test_different_prefixes_are_independent(): void
    {
        $this->assertSame('IN202611300001', OrderNoGenerator::generate('IN', self::DATE));
        $this->assertSame('RN202611300001', OrderNoGenerator::generate('RN', self::DATE));
        $this->assertSame('OB202611300001', OrderNoGenerator::generate('OB', self::DATE));
        $this->assertSame('RT202611300001', OrderNoGenerator::generate('RT', self::DATE));
        $this->assertSame('PO202611300001', OrderNoGenerator::generate('PO', self::DATE));

        // 前缀之间互不影响：OB 再来一单只递增自己
        $this->assertSame('OB202611300002', OrderNoGenerator::generate('OB', self::DATE));
        $this->assertSame('IN202611300002', OrderNoGenerator::generate('IN', self::DATE));
    }

    public function test_different_dates_restart_from_one(): void
    {
        $this->assertSame('OB202611300001', OrderNoGenerator::generate('OB', '20261130'));
        $this->assertSame('OB202612010001', OrderNoGenerator::generate('OB', '20261201'));
        $this->assertSame('OB202611300002', OrderNoGenerator::generate('OB', '20261130'));
    }

    public function test_prefix_is_upper_cased_and_trimmed(): void
    {
        $this->assertSame('OB202611300001', OrderNoGenerator::generate(' ob ', self::DATE));
        $this->assertSame('ABC202611300001', OrderNoGenerator::generate('abc', self::DATE));
    }

    public function test_each_invalid_prefix_throws_invalid_argument(): void
    {
        $caught = 0;
        foreach (['', 'X', 'O1', '-OB', 'ABCDEFG'] as $bad) {
            try {
                OrderNoGenerator::generate($bad, self::DATE);
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('非法单号前缀', $e->getMessage());
                $caught++;
            }
        }
        $this->assertSame(5, $caught);

        try {
            OrderNoGenerator::generate('OB', '2026-11-30');
            $this->fail('非法日期应抛异常');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('非法单号日期', $e->getMessage());
        }
    }

    public function test_business_shortcut_helpers_use_today_and_own_prefix(): void
    {
        $today = now()->format('Ymd');

        $this->assertMatchesRegularExpression('/^IN'.$today.'\d{4}$/', OrderNoGenerator::inbound());
        $this->assertMatchesRegularExpression('/^RN'.$today.'\d{4}$/', OrderNoGenerator::returnInbound());
        $this->assertMatchesRegularExpression('/^OB'.$today.'\d{4}$/', OrderNoGenerator::outbound());
        $this->assertMatchesRegularExpression('/^RT'.$today.'\d{4}$/', OrderNoGenerator::returnOrder());
        $this->assertMatchesRegularExpression('/^PO'.$today.'\d{4}$/', OrderNoGenerator::purchase());
    }

    public function test_looped_generation_produces_no_duplicates(): void
    {
        $numbers = [];
        for ($i = 0; $i < 20; $i++) {
            $numbers[] = OrderNoGenerator::generate('OB', self::DATE);
        }

        $this->assertCount(20, $numbers);
        $this->assertCount(20, array_unique($numbers), '并发/连续取号出现重复单号');
        $this->assertSame('OB202611300001', $numbers[0]);
        $this->assertSame('OB202611300020', $numbers[19]);

        // 另一前缀同样 20 个不重复，且与前缀序列互不干扰
        $others = [];
        for ($i = 0; $i < 20; $i++) {
            $others[] = OrderNoGenerator::generate('RT', self::DATE);
        }
        $this->assertCount(20, array_unique($others));
        $this->assertSame([], array_intersect($numbers, $others));
    }

    public function test_counter_drift_is_resynced_from_business_table(): void
    {
        $warehouse = Warehouse::factory()->create();
        $prefix = 'IN';

        // 正常取 3 个号并落库（模拟缓存丢失前的真实单据）
        $stored = [];
        for ($i = 0; $i < 3; $i++) {
            $no = OrderNoGenerator::generate($prefix, self::DATE);
            DB::table('inbound_order')->insert([
                'order_no' => $no,
                'type' => 'PURCHASE',
                'warehouse_id' => $warehouse->id,
                'status' => 'DRAFT',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $stored[] = $no;
        }
        $this->assertSame(['IN202611300001', 'IN202611300002', 'IN202611300003'], $stored);

        // 清空计数器（缓存被清理）：下一个号会与已存在单号冲突，应回查 DB 重建后跳过
        Cache::forget("wms:order_no:seq:{$prefix}:".self::DATE);
        $next = OrderNoGenerator::generate($prefix, self::DATE);

        $this->assertSame('IN202611300004', $next, '应基于业务表当日最大序号重建计数器');
        $this->assertDatabaseMissing('inbound_order', ['order_no' => $next]);
        $this->assertSame('IN202611300005', OrderNoGenerator::generate($prefix, self::DATE));
    }

    public function test_unmapped_prefix_is_not_checked_against_tables(): void
    {
        $this->assertSame('ZZ202611300001', OrderNoGenerator::generate('ZZ', self::DATE));
        $this->assertSame('ZZ202611300002', OrderNoGenerator::generate('ZZ', self::DATE));
    }

    public function test_counter_increment_failure_raises_runtime_exception(): void
    {
        $this->swapCache(increment: false);

        try {
            OrderNoGenerator::generate('OB', self::DATE);
            $this->fail('计数器自增失败应抛 RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertSame('单号计数器自增失败', $e->getMessage());
        }
    }

    public function test_lock_timeout_is_wrapped_as_busy(): void
    {
        $this->swapCache(lockTimeout: true);

        try {
            OrderNoGenerator::generate('OB', self::DATE);
            $this->fail('锁超时应抛 RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertSame('单号生成繁忙，请重试', $e->getMessage());
            $this->assertInstanceOf(LockTimeoutException::class, $e->getPrevious());
        }
    }

    public function test_unexpected_cache_error_is_wrapped(): void
    {
        $this->swapCache(throwAdd: new TypeError('cache backend down'));

        try {
            OrderNoGenerator::generate('OB', self::DATE);
            $this->fail('非业务异常应被包装为 RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertSame('单号生成失败：cache backend down', $e->getMessage());
            $this->assertInstanceOf(TypeError::class, $e->getPrevious());
        }
    }

    public function test_missing_sequence_is_rejected(): void
    {
        $this->swapCache(nullSequence: true);

        try {
            OrderNoGenerator::generate('OB', self::DATE);
            $this->fail('未取得序号应抛 RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertSame('单号生成失败：未取得有效序号', $e->getMessage());
        }
    }

    /**
     * 用 Mockery 顶掉 Cache 门面，注入取号临界区的各种故障。
     */
    private function swapCache(bool $increment = true, bool $lockTimeout = false, ?Throwable $throwAdd = null, bool $nullSequence = false): void
    {
        $lock = Mockery::mock();
        if ($lockTimeout) {
            $lock->shouldReceive('block')->andThrow(new LockTimeoutException);
        } elseif ($nullSequence) {
            $lock->shouldReceive('block')->andReturn(null);
        } else {
            $lock->shouldReceive('block')->andReturnUsing(fn ($seconds, callable $callback) => $callback());
        }
        $lock->shouldReceive('release');

        $manager = Mockery::mock(CacheManager::class);
        $manager->shouldReceive('lock')->andReturn($lock);
        $manager->shouldReceive('add')->andReturnUsing(function () use ($throwAdd) {
            if ($throwAdd !== null) {
                throw $throwAdd;
            }

            return true;
        });
        $manager->shouldReceive('increment')->andReturn($increment ? 1 : false);

        Cache::swap($manager);
    }
}
