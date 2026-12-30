<?php

namespace Tests\Unit\Config;

use App\Jobs\ProcessBulkSkSubmission;
use App\Jobs\SendBlastJob;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class RedisQueueHardeningTest extends TestCase
{
    #[Test]
    public function database_config_does_not_contain_hardcoded_redis_password_fallback(): void
    {
        $configPath = base_path('config/database.php');
        $this->assertFileExists($configPath);

        $contents = file_get_contents($configPath);
        $this->assertNotFalse($contents);

        // Must never contain hardcoded literal fallback password in Redis connection config
        $this->assertStringNotContainsString('R3d1s_S1mm4c1_9f8a7b6c5d4e3f2nd74', $contents);
        $this->assertDoesNotMatchRegularExpression(
            "/'password'\s*=>\s*env\('REDIS_PASSWORD'\)\s*\?:\s*'[^']+'/",
            $contents,
            'config/database.php must not specify a hardcoded fallback Redis password string.'
        );
    }

    #[Test]
    public function redis_queue_retry_after_exceeds_max_job_and_worker_timeout(): void
    {
        $retryAfter = (int) config('queue.connections.redis.retry_after');

        $sendBlastJob = new SendBlastJob(1);
        $bulkSkJob = new ProcessBulkSkSubmission([], 'https://example.test/file.pdf', 1, 'op@example.test');

        $this->assertGreaterThan(
            $sendBlastJob->timeout,
            $retryAfter,
            'queue.connections.redis.retry_after must be strictly greater than SendBlastJob::$timeout.'
        );

        $this->assertGreaterThan(
            $bulkSkJob->timeout,
            $retryAfter,
            'queue.connections.redis.retry_after must be strictly greater than ProcessBulkSkSubmission::$timeout.'
        );

        // Also assert against the worker --timeout flag in docker-compose.coolify.yml
        $composePath = dirname(base_path()) . '/docker-compose.coolify.yml';
        $this->assertFileExists($composePath);
        $composeContent = file_get_contents($composePath);
        $this->assertNotFalse($composeContent);

        $this->assertMatchesRegularExpression('/--timeout=(\d+)/', $composeContent);
        preg_match('/--timeout=(\d+)/', $composeContent, $matches);
        $workerTimeout = (int) ($matches[1] ?? 0);

        $this->assertGreaterThan(0, $workerTimeout);
        $this->assertGreaterThan(
            $workerTimeout,
            $retryAfter,
            "queue.connections.redis.retry_after ({$retryAfter}s) must strictly exceed Coolify worker --timeout ({$workerTimeout}s)."
        );
    }

    #[Test]
    public function coolify_compose_aligns_redis_cache_store_and_queue_retry_after_across_app_containers(): void
    {
        $composePath = dirname(base_path()) . '/docker-compose.coolify.yml';
        $this->assertFileExists($composePath);

        $raw = file_get_contents($composePath);
        $this->assertNotFalse($raw);

        // Replace variable interpolation expressions with their default/dummy values for YAML parsing
        $resolved = preg_replace_callback('/\$\{([A-Z0-9_]+)(?::\?([^}]+)|:-([^}]*))?\}/', function (array $m): string {
            if (isset($m[3])) {
                return $m[3];
            }
            return 'dummy_value';
        }, $raw);

        $parsed = Yaml::parse((string) $resolved);
        $this->assertIsArray($parsed);

        foreach (['backend', 'queue', 'scheduler'] as $service) {
            $env = $parsed['services'][$service]['environment'] ?? [];
            $this->assertSame(
                'redis',
                $env['CACHE_STORE'] ?? null,
                "Service [{$service}] must default CACHE_STORE to redis in docker-compose.coolify.yml."
            );
            $this->assertGreaterThan(
                3600,
                (int) ($env['REDIS_QUEUE_RETRY_AFTER'] ?? 0),
                "Service [{$service}] must set REDIS_QUEUE_RETRY_AFTER > 3600 in docker-compose.coolify.yml."
            );
            $this->assertSame(
                'simmaci-redis-internal',
                $env['REDIS_HOST'] ?? null,
                "Service [{$service}] must target unique alias simmaci-redis-internal to avoid Coolify cross-stack DNS collisions."
            );
            $this->assertSame(
                'simmaci-db-internal',
                $env['DB_HOST'] ?? null,
                "Service [{$service}] must target unique alias simmaci-db-internal to avoid Coolify cross-stack DNS collisions."
            );
        }
    }
}
