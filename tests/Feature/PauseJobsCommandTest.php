<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\JobControlRepository;
use Laravel\Horizon\JobTarget;
use Laravel\Horizon\Tests\Feature\Jobs\ChainedRunJob;
use Laravel\Horizon\Tests\IntegrationTest;

class PauseJobsCommandTest extends IntegrationTest
{
    public function test_it_pauses_and_resumes_a_class()
    {
        Queue::push(new ChainedRunJob(1));

        $this->artisan('horizon:pause-jobs', ['--class' => ChainedRunJob::class])
            ->expectsOutputToContain('1 waiting job(s) parked')
            ->assertSuccessful();

        $this->assertNotNull($this->controls()->pausedTarget(JobTarget::forClass(ChainedRunJob::class)));
        $this->assertSame(0, Queue::size('default'));

        $this->artisan('horizon:resume-jobs', ['--class' => ChainedRunJob::class])
            ->expectsOutputToContain('1 parked job(s) queued again')
            ->assertSuccessful();

        $this->assertSame(1, Queue::size('default'));
    }

    public function test_it_pauses_a_run()
    {
        $this->artisan('horizon:pause-jobs', ['--run' => 'test-run:2'])->assertSuccessful();

        $this->assertNotNull($this->controls()->pausedTarget(JobTarget::run('test-run:2')));
    }

    public function test_it_requires_exactly_one_target()
    {
        $this->artisan('horizon:pause-jobs')->assertFailed();
        $this->artisan('horizon:pause-jobs', ['--class' => 'A', '--run' => 'b'])->assertFailed();
        $this->artisan('horizon:resume-jobs', ['--run' => 'bad run/1'])->assertFailed();
    }

    protected function controls(): JobControlRepository
    {
        return $this->app->make(JobControlRepository::class);
    }
}
