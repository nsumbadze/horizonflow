<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Laravel\Horizon\Contracts\QueueFlowRepository;
use Laravel\Horizon\Repositories\CachedQueueFlowRepository;
use Mockery;
use Orchestra\Testbench\TestCase;

class CachedQueueFlowRepositoryTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return ['Laravel\Horizon\HorizonServiceProvider'];
    }

    /**
     * @param  \Illuminate\Foundation\Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
    }

    public function test_it_serves_cached_payload_within_ttl(): void
    {
        config(['horizonxflow.flow.cache.payload_ttl' => 10]);

        $inner = Mockery::mock(QueueFlowRepository::class);
        $inner->shouldReceive('get')->once()->andReturn(['source' => 'redis']);

        $cache = $this->app->make(CacheRepository::class);
        $cache->forget(CachedQueueFlowRepository::CACHE_KEY);

        $repository = new CachedQueueFlowRepository($inner, $cache);

        $this->assertSame(['source' => 'redis'], $repository->get());
        $this->assertSame(['source' => 'redis'], $repository->get());
    }

    public function test_it_bypasses_cache_when_ttl_is_zero(): void
    {
        config(['horizonxflow.flow.cache.payload_ttl' => 0]);

        $inner = Mockery::mock(QueueFlowRepository::class);
        $inner->shouldReceive('get')->twice()->andReturn(['source' => 'redis']);

        $cache = $this->app->make(CacheRepository::class);

        $repository = new CachedQueueFlowRepository($inner, $cache);

        $repository->get();
        $repository->get();
    }

    public function test_it_clamps_the_window_used_in_the_cache_key(): void
    {
        config(['horizonxflow.flow.cache.payload_ttl' => 10]);

        $inner = Mockery::mock(QueueFlowRepository::class);
        $inner->shouldReceive('get')->twice()->andReturn(['source' => 'redis']);

        $cache = $this->app->make(CacheRepository::class);

        $repository = new CachedQueueFlowRepository($inner, $cache);

        foreach (['-5', '0', '59', 'invalid', '60', '2592000', '2592001', '99999999999'] as $window) {
            request()->query->set('window', $window);

            $repository->get();
        }

        $this->assertTrue($cache->has(CachedQueueFlowRepository::CACHE_KEY.':60'));
        $this->assertTrue($cache->has(CachedQueueFlowRepository::CACHE_KEY.':2592000'));
    }

    public function test_it_falls_back_to_the_documented_ttl_when_the_option_is_missing(): void
    {
        $documented = (require __DIR__.'/../../config/horizonxflow.php')['flow']['cache']['payload_ttl'];

        config(['horizonxflow.flow.cache' => []]);

        $cache = Mockery::mock(CacheRepository::class);
        $cache->shouldReceive('remember')->once()->with(Mockery::any(), $documented, Mockery::any())->andReturn(['source' => 'redis']);

        $repository = new CachedQueueFlowRepository(Mockery::mock(QueueFlowRepository::class), $cache);

        $this->assertSame(['source' => 'redis'], $repository->get());
    }
}
