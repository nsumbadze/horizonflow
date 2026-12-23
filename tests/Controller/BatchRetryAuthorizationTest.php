<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Bus\BatchRepository;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Tests\ControllerTest;
use Mockery;

class BatchRetryAuthorizationTest extends ControllerTest
{
    public function test_batch_retry_is_forbidden_when_the_control_gate_denies(): void
    {
        Gate::define('controlHorizon', fn ($user = null) => false);

        $batches = Mockery::mock(BatchRepository::class);
        $batches->shouldNotReceive('find');
        $this->app->instance(BatchRepository::class, $batches);

        $this->actingAs(new Fakes\User)->post('/horizon/api/batches/retry/batch-id')->assertForbidden();
    }

    public function test_batch_retry_is_allowed_when_the_control_gate_passes(): void
    {
        Gate::define('controlHorizon', fn ($user = null) => true);

        $batches = Mockery::mock(BatchRepository::class);
        $batches->shouldReceive('find')->once()->with('batch-id')->andReturnNull();
        $this->app->instance(BatchRepository::class, $batches);

        $this->actingAs(new Fakes\User)->post('/horizon/api/batches/retry/batch-id')->assertOk();
    }

    public function test_viewers_without_control_can_still_read_batches(): void
    {
        Gate::define('controlHorizon', fn ($user = null) => false);

        $batches = Mockery::mock(BatchRepository::class);
        $batches->shouldReceive('get')->once()->andReturn([]);
        $this->app->instance(BatchRepository::class, $batches);

        $this->actingAs(new Fakes\User)->get('/horizon/api/batches')->assertOk();
    }
}
