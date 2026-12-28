<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Gate;
use Orchestra\Testbench\TestCase;

class HorizonServiceProviderStubTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        require_once __DIR__.'/../../stubs/HorizonServiceProvider.stub';

        $this->app->register('App\Providers\HorizonServiceProvider');
    }

    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return ['Laravel\Horizon\HorizonServiceProvider'];
    }

    public function test_the_stub_denies_control_outside_of_the_local_environment(): void
    {
        $this->app['env'] = 'production';

        $this->assertTrue(Gate::has('controlHorizon'));
        $this->assertFalse(Gate::forUser(null)->check('controlHorizon'));
    }

    public function test_the_stub_does_not_grant_control_based_on_the_environment(): void
    {
        $this->app['env'] = 'local';

        $this->assertFalse(Gate::forUser(null)->check('controlHorizon'));
    }
}
