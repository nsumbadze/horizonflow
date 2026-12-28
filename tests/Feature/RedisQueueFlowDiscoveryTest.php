<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Repositories\RedisQueueFlowRepository;
use Laravel\Horizon\Tests\IntegrationTest;

class RedisQueueFlowDiscoveryTest extends IntegrationTest
{
    /**
     * @param  \Illuminate\Foundation\Application  $app
     */
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // Connections only dispatch command events when enabled before they resolve.
        $app['redis']->enableEvents();

        $app['config']->set('cache.default', 'array');
        $app['config']->set('horizon.defaults', [
            'supervisor-1' => ['connection' => 'redis', 'queue' => ['orders', 'emails']],
        ]);
    }

    public function test_it_measures_known_queues_without_walking_the_keyspace(): void
    {
        $connection = Redis::connection();
        $connection->rpush('queues:orders', 'job-1', 'job-2');
        $connection->zadd('queues:emails:delayed', 100, 'job-3');
        $connection->zadd('queues:reports:reserved', 100, 'job-4');

        $this->app->make(MetricsRepository::class)->incrementQueue('reports', 1);

        $commands = [];

        Event::listen(CommandExecuted::class, function (CommandExecuted $event) use (&$commands) {
            $commands[] = strtolower($event->command);
        });

        $payload = $this->app->make(RedisQueueFlowRepository::class)->get();
        $queues = collect($payload['queues'])->keyBy('name');

        $this->assertSame(2, $queues['orders']['pending']);
        $this->assertSame(1, $queues['emails']['delayed']);
        $this->assertSame(1, $queues['reports']['reserved']);

        $this->assertContains('llen', $commands);
        $this->assertNotContains('keys', $commands);
        $this->assertNotContains('scan', $commands);
    }
}
