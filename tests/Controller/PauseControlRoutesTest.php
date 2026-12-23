<?php

namespace Laravel\Horizon\Tests\Controller;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Tests\ControllerTest;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;
use Laravel\Horizon\Tests\Feature\Jobs\ChainedRunJob;

class PauseControlRoutesTest extends ControllerTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Gate::define('controlHorizon', fn ($user = null) => true);
    }

    public function test_it_lists_nothing_when_nothing_is_paused()
    {
        $this->get('/horizon/api/flow/pauses')
            ->assertOk()
            ->assertJsonPath('targets', []);
    }

    public function test_it_pauses_and_lists_a_class()
    {
        Queue::push(new ChainedRunJob(2));

        $this->postJson('/horizon/api/flow/pauses', ['type' => 'class', 'value' => ChainedRunJob::class])
            ->assertOk()
            ->assertJsonPath('action', 'paused')
            ->assertJsonPath('key', 'class:'.ChainedRunJob::class)
            ->assertJsonPath('parked_now', 1);

        $this->get('/horizon/api/flow/pauses')
            ->assertOk()
            ->assertJsonPath('targets.0.value', ChainedRunJob::class)
            ->assertJsonPath('targets.0.parked', 1)
            ->assertJsonPath('targets.0.queues.0.queue', 'default');
    }

    public function test_pausing_by_job_targets_its_run_when_it_declares_one()
    {
        $id = Queue::push(new ChainedRunJob(4));

        $this->postJson('/horizon/api/flow/pauses', ['job' => $id])
            ->assertOk()
            ->assertJsonPath('type', 'run')
            ->assertJsonPath('value', 'test-run:4');
    }

    public function test_pausing_by_job_targets_its_class_otherwise()
    {
        $id = Queue::push(new BasicJob);

        $this->postJson('/horizon/api/flow/pauses', ['job' => $id])
            ->assertOk()
            ->assertJsonPath('type', 'class')
            ->assertJsonPath('value', BasicJob::class);
    }

    public function test_it_resumes_a_paused_target()
    {
        Queue::push(new ChainedRunJob(2));
        $this->postJson('/horizon/api/flow/pauses', ['type' => 'run', 'value' => 'test-run:2'])->assertOk();

        $this->postJson('/horizon/api/flow/pauses/resume', ['type' => 'run', 'value' => 'test-run:2'])
            ->assertOk()
            ->assertJsonPath('resumed', true)
            ->assertJsonPath('restored', 1);

        $this->assertSame(1, Queue::size('default'));
        $this->get('/horizon/api/flow/pauses')->assertJsonPath('targets', []);
    }

    public function test_it_removes_every_waiting_job_of_a_class()
    {
        Queue::push(new ChainedRunJob(1));
        Queue::push(new ChainedRunJob(2));
        Queue::push(new BasicJob);

        $this->postJson('/horizon/api/flow/pauses/remove', ['type' => 'class', 'value' => ChainedRunJob::class])
            ->assertOk()
            ->assertJsonPath('action', 'removed')
            ->assertJsonPath('purged', 2);

        $this->assertSame(1, Queue::size('default'));
    }

    public function test_it_reports_the_class_and_pauses_of_a_job()
    {
        $id = Queue::push(new ChainedRunJob(3));
        $this->postJson('/horizon/api/flow/pauses', ['type' => 'run', 'value' => 'test-run:3'])->assertOk();

        $this->get("/horizon/api/jobs/{$id}/run")
            ->assertOk()
            ->assertJsonPath('class', ChainedRunJob::class)
            ->assertJsonPath('paused_run.value', 'test-run:3')
            ->assertJsonPath('paused_class', null);
    }

    public function test_it_refuses_an_unknown_target_type()
    {
        $this->postJson('/horizon/api/flow/pauses', ['type' => 'queue', 'value' => 'default'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The target type must be "class" or "run".');
    }

    public function test_it_refuses_a_class_name_that_could_address_other_keys()
    {
        $this->postJson('/horizon/api/flow/pauses', ['type' => 'class', 'value' => 'App\\Jobs\\Foo:bar'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'The job class name is invalid.');
    }

    public function test_it_refuses_a_request_that_names_nothing()
    {
        $this->postJson('/horizon/api/flow/pauses', [])
            ->assertStatus(422)
            ->assertJsonPath('message', 'A class, a run, or a job that belongs to one is required.');
    }

    public function test_it_requires_the_control_gate()
    {
        Gate::define('controlHorizon', fn ($user = null) => false);

        $this->postJson('/horizon/api/flow/pauses', ['type' => 'class', 'value' => BasicJob::class])
            ->assertForbidden();
    }
}
