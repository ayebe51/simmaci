<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Redis 7 Integration Test (P1.2 CI Gate).
 *
 * Verifies real Redis connectivity across default/cache/queue connections and
 * distributed Cache::lock mutual exclusion when CACHE_STORE=redis is active.
 */
class RedisIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('cache.default') !== 'redis') {
            $this->markTestSkipped('Redis integration tests require CACHE_STORE=redis with an active Redis 7 server.');
        }
    }

    #[Test]
    public function redis_connections_respond_to_ping(): void
    {
        foreach (['default', 'cache', 'queue'] as $connection) {
            $pong = (string) Redis::connection($connection)->ping();
            $this->assertContains($pong, ['1', 'PONG', '+PONG'], "Redis connection '{$connection}' did not respond to PING.");
        }
    }

    #[Test]
    public function redis_cache_store_supports_put_get_and_distributed_lock_contention(): void
    {
        $cacheKey = 'ci:p12:redis_smoke_' . uniqid('', true);
        Cache::put($cacheKey, 'ok', 30);
        $this->assertSame('ok', Cache::get($cacheKey));
        Cache::forget($cacheKey);

        $lockKey = 'ci:p12:redis_lock_' . uniqid('', true);
        $lock1 = Cache::lock($lockKey, 15);
        $lock2 = Cache::lock($lockKey, 15);

        try {
            $this->assertTrue($lock1->get(), 'First process must acquire Redis distributed lock.');
            $this->assertFalse($lock2->get(), 'Second contender must be blocked while lock is held.');

            $lock1->release();

            $this->assertTrue($lock2->get(), 'Second contender must acquire lock after release.');
        } finally {
            $lock2->forceRelease();
        }
    }
}
