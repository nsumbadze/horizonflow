<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Bus\BatchRepository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Jobs\MonitorTag;
use Laravel\Horizon\Jobs\RetryFailedJob;
use Laravel\Horizon\Jobs\StopMonitoringTag;
use Laravel\Horizon\Tests\ControllerTest;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

class ControlAuthorizationTest extends ControllerTest
{
    /**
     * @return array<string, array{0: string, 1: string, 2: class-string}>
     */
    public static function mutations(): array
    {
        return [
            'batch retry' => ['POST', '/horizon/api/batches/retry/batch-1', RetryFailedJob::class],
            'start monitoring' => ['POST', '/horizon/api/monitoring', MonitorTag::class],
            'stop monitoring' => ['DELETE', '/horizon/api/monitoring/orders', StopMonitoringTag::class],
        ];
    }

    /**
     * @dataProvider mutations
     */
    #[DataProvider('mutations')]
    public function test_mutations_are_forbidden_when_the_control_gate_denies(string $method, string $uri, string $job): void
    {
        $this->fakeMutationDependencies();

        Gate::define('controlHorizon', fn ($user = null) => false);

        $this->actingAs(new Fakes\User)->json($method, $uri, ['tag' => 'orders'])->assertForbidden();

        Bus::assertNotDispatched($job);
    }

    /**
     * @dataProvider mutations
     */
    #[DataProvider('mutations')]
    public function test_mutations_are_forbidden_in_production_when_the_control_gate_is_undefined(string $method, string $uri, string $job): void
    {
        $this->fakeMutationDependencies();

        $this->app['env'] = 'production';
        $this->app['config']->set('session.driver', 'array');

        // CSRF verification is only skipped automatically in the testing environment.
        $this->withSession(['_token' => 'token'])->withHeader('X-CSRF-TOKEN', 'token');

        $this->actingAs(new Fakes\User)->json($method, $uri, ['tag' => 'orders'])->assertForbidden();

        Bus::assertNotDispatched($job);
    }

    /**
     * @dataProvider mutations
     */
    #[DataProvider('mutations')]
    public function test_mutations_are_allowed_when_the_control_gate_passes(string $method, string $uri, string $job): void
    {
        $this->fakeMutationDependencies();

        Gate::define('controlHorizon', fn ($user = null) => true);

        $this->actingAs(new Fakes\User)->json($method, $uri, ['tag' => 'orders'])->assertOk();

        Bus::assertDispatched($job);
    }

    public function test_monitoring_and_batches_remain_readable_without_the_control_gate(): void
    {
        $this->fakeMutationDependencies();

        Gate::define('controlHorizon', fn ($user = null) => false);

        $this->actingAs(new Fakes\User)->getJson('/horizon/api/monitoring')->assertOk();
        $this->actingAs(new Fakes\User)->getJson('/horizon/api/batches')->assertOk();
    }

    /**
     * Fake the bus and expose a batch holding a single failed job.
     */
    protected function fakeMutationDependencies(): void
    {
        Bus::fake();

        $batches = Mockery::mock(BatchRepository::class);
        $batches->shouldReceive('get')->andReturn([]);
        $batches->shouldReceive('find')->andReturn((object) ['failedJobIds' => ['job-1']]);

        $jobs = Mockery::mock(JobRepository::class);
        $jobs->shouldReceive('getJobs')->andReturn(collect([(object) ['id' => 'job-1', 'payload' => '{}']]));

        $this->app->instance(BatchRepository::class, $batches);
        $this->app->instance(JobRepository::class, $jobs);
    }
}
