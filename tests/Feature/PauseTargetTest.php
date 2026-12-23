<?php

namespace Laravel\Horizon\Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\JobControlRepository;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobTarget;
use Laravel\Horizon\Repositories\RedisJobControlRepository;
use Laravel\Horizon\Repositories\RedisQueueFlowRepository;
use Laravel\Horizon\Tests\Feature\Doubles\FailingJobControlRepository;
use Laravel\Horizon\Tests\Feature\Jobs\BasicJob;
use Laravel\Horizon\Tests\Feature\Jobs\ChainedRunJob;
use Laravel\Horizon\Tests\IntegrationTest;

class PauseTargetTest extends IntegrationTest
{
    protected function setUp(): void
    {
        parent::setUp();

        $_SERVER['horizon.run.pages'] = [];
    }

    protected function tearDown(): void
    {
        unset($_SERVER['horizon.run.pages']);

        parent::tearDown();
    }

    /**
     * Get the ready list's key, which carries a hash tag on Redis Cluster.
     */
    protected function queueKey(): string
    {
        $queue = Queue::connection();

        return (fn () => $this->queueKey('default'))->call($queue);
    }

    public function test_pausing_a_class_parks_its_waiting_jobs_and_leaves_others_queued(): void
    {
        $paused = Queue::push(new ChainedRunJob(1));
        Queue::push(new ChainedRunJob(2));
        $unrelated = Queue::push(new BasicJob);

        $result = $this->controls()->pauseTarget(JobTarget::forClass(ChainedRunJob::class), 'operator:1');

        $this->assertSame(2, $result['parked_now']);
        $this->assertSame(2, $result['parked']);
        $this->assertSame('operator:1', $result['paused_by']);
        $this->assertSame(1, Queue::size('default'));
        $this->assertSame('paused', $this->job($paused)->status);
        $this->assertSame('pending', $this->job($unrelated)->status);
    }

    public function test_other_jobs_on_the_same_queue_keep_running_while_a_class_is_paused(): void
    {
        $this->controls()->pauseTarget(JobTarget::forClass(ChainedRunJob::class));

        Queue::push(new ChainedRunJob(1));
        $basic = Queue::push(new BasicJob);

        $this->work(2);

        $this->assertSame([], $_SERVER['horizon.run.pages']);
        $this->assertSame('completed', $this->job($basic)->status);
        $this->assertSame(1, $this->controls()->pausedTarget(JobTarget::forClass(ChainedRunJob::class))['parked']);
    }

    public function test_a_job_picked_up_while_paused_is_parked_without_spending_an_attempt(): void
    {
        $this->controls()->pauseTarget(JobTarget::run('test-run:2'));

        $id = Queue::push(new ChainedRunJob(2));
        $this->work();

        $this->assertSame([], $_SERVER['horizon.run.pages']);
        $this->assertSame(0, Queue::size('default'));
        $this->assertSame('paused', $this->job($id)->status);

        $this->controls()->resumeTarget(JobTarget::run('test-run:2'));

        $payload = json_decode(Redis::connection('default')->lindex($this->queueKey(), 0), true);
        $this->assertSame(0, $payload['attempts']);
        $this->assertSame('pending', $this->job($id)->status);
    }

    public function test_pausing_a_run_leaves_other_runs_of_the_same_class_alone(): void
    {
        $this->controls()->pauseTarget(JobTarget::run('test-run:1'));

        Queue::push(new ChainedRunJob(1));
        Queue::push(new ChainedRunJob(2));

        $this->work();

        $this->assertSame([1], $_SERVER['horizon.run.pages']);
        $this->assertSame(1, $this->controls()->pausedTarget(JobTarget::run('test-run:1'))['parked']);
        $this->assertNull($this->controls()->pausedTarget(JobTarget::run('test-run:2')));
    }

    public function test_pausing_holds_a_self_chaining_walk_and_resuming_continues_it(): void
    {
        Queue::push(new ChainedRunJob(2));
        $this->work();
        $this->assertSame([1], $_SERVER['horizon.run.pages']);

        $this->controls()->pauseTarget(JobTarget::run('test-run:2'));
        $this->work(3);

        $this->assertSame([1], $_SERVER['horizon.run.pages']);

        $result = $this->controls()->resumeTarget(JobTarget::run('test-run:2'));
        $this->assertSame(1, $result['restored']);

        $this->work(4);

        $this->assertSame([1, 2, 3, 4, 5], $_SERVER['horizon.run.pages']);
        $this->assertSame([], $this->controls()->pausedTargets());
    }

    public function test_resuming_returns_delayed_jobs_to_the_delayed_set_with_their_original_time(): void
    {
        Queue::later(600, new ChainedRunJob(3));
        $score = Redis::connection('default')->zrange($this->queueKey().':delayed', 0, -1, ['withscores' => true]);
        $this->assertCount(1, $score);

        $this->controls()->pauseTarget(JobTarget::run('test-run:3'));
        $this->assertSame(0, Redis::connection('default')->zcard($this->queueKey().':delayed'));

        $this->controls()->resumeTarget(JobTarget::run('test-run:3'));

        $this->assertEquals($score, Redis::connection('default')->zrange($this->queueKey().':delayed', 0, -1, ['withscores' => true]));
        $this->assertSame(0, Redis::connection('default')->llen($this->queueKey()));
    }

    public function test_resuming_restores_jobs_in_their_original_order(): void
    {
        Queue::push(new ChainedRunJob(4, 1));
        Queue::push(new ChainedRunJob(4, 2));
        Queue::push(new ChainedRunJob(4, 3));

        $this->controls()->pauseTarget(JobTarget::run('test-run:4'));
        $this->controls()->resumeTarget(JobTarget::run('test-run:4'));

        $pages = array_map(
            fn ($payload) => unserialize(json_decode($payload, true)['data']['command'])->page,
            Redis::connection('default')->lrange($this->queueKey(), 0, -1)
        );

        $this->assertSame([1, 2, 3], $pages);
    }

    public function test_removing_a_paused_class_cancels_its_waiting_and_parked_jobs(): void
    {
        $waiting = Queue::push(new ChainedRunJob(1));
        $this->controls()->pauseTarget(JobTarget::forClass(ChainedRunJob::class));
        $parked = Queue::push(new ChainedRunJob(2));
        $this->work();

        $result = $this->controls()->removeTarget(JobTarget::forClass(ChainedRunJob::class), 'operator:1');

        $this->assertSame(0, $result['purged']);
        $this->assertSame(2, $result['discarded']);
        $this->assertTrue($result['paused']);
        $this->assertSame('cancelled', $this->job($waiting)->status);
        $this->assertSame('cancelled', $this->job($parked)->status);
        $this->assertSame(0, $this->controls()->pausedTarget(JobTarget::forClass(ChainedRunJob::class))['parked']);
    }

    public function test_removing_a_class_that_is_not_paused_purges_its_waiting_jobs(): void
    {
        $id = Queue::push(new ChainedRunJob(1));
        $unrelated = Queue::push(new BasicJob);

        $result = $this->controls()->removeTarget(JobTarget::forClass(ChainedRunJob::class));

        $this->assertSame(1, $result['purged']);
        $this->assertFalse($result['paused']);
        $this->assertSame('cancelled', $this->job($id)->status);
        $this->assertSame('pending', $this->job($unrelated)->status);
    }

    public function test_removing_a_run_also_cancels_it(): void
    {
        Queue::push(new ChainedRunJob(2));

        $result = $this->controls()->removeTarget(JobTarget::run('test-run:2'));

        $this->assertSame(1, $result['purged']);
        $this->assertTrue($this->controls()->runCancelled('test-run:2'));
    }

    public function test_removing_a_paused_run_lifts_the_pause_and_counts_its_parked_jobs(): void
    {
        $this->controls()->pauseTarget(JobTarget::run('test-run:2'));
        Queue::push(new ChainedRunJob(2));
        Queue::push(new ChainedRunJob(2, 3));
        $this->work();

        $result = $this->controls()->removeTarget(JobTarget::run('test-run:2'));

        $this->assertSame(2, $result['discarded']);
        $this->assertFalse($result['paused']);
        $this->assertSame([], $this->controls()->pausedTargets());
        $this->assertSame(2, $this->controls()->cancelledRun('test-run:2')['purged']);
    }

    public function test_parked_jobs_never_reach_the_worker_so_the_next_job_runs_instead(): void
    {
        $this->controls()->pauseTarget(JobTarget::run('test-run:2'));

        Queue::push(new ChainedRunJob(2));
        Queue::push(new ChainedRunJob(2, 3));
        Queue::push(new ChainedRunJob(7));

        $processing = [];
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Queue\Events\JobProcessing::class, function ($event) use (&$processing) {
            $processing[] = $event->job->resolveName();
        });

        $this->work();

        $this->assertSame([1], $_SERVER['horizon.run.pages']);
        $this->assertCount(1, $processing);
        $this->assertSame(2, $this->controls()->pausedTarget(JobTarget::run('test-run:2'))['parked']);
    }

    public function test_a_job_is_held_back_when_its_pause_cannot_be_read(): void
    {
        $this->controls()->pauseTarget(JobTarget::run('test-run:2'));
        $this->failOn('pausedTargetFor');

        Queue::push(new ChainedRunJob(2));
        $this->work();

        $this->assertSame([], $_SERVER['horizon.run.pages']);
    }

    public function test_a_job_may_be_let_through_when_its_pause_cannot_be_read(): void
    {
        config()->set('horizonxflow.cancellation.on_lookup_failure', 'run');

        $this->controls()->pauseTarget(JobTarget::run('test-run:2'));
        $this->failOn('pausedTargetFor');

        Queue::push(new ChainedRunJob(2));
        $this->work();

        $this->assertSame([1], $_SERVER['horizon.run.pages']);
    }

    public function test_an_unreadable_registry_lets_work_carry_on(): void
    {
        $this->failOn('anyTargetPaused');

        Queue::push(new ChainedRunJob(2));
        $this->work();

        $this->assertSame([1], $_SERVER['horizon.run.pages']);
    }

    public function test_the_sweep_reports_when_it_hits_the_purge_limit(): void
    {
        config()->set('horizonxflow.cancellation.purge_limit', 2);

        Queue::push(new ChainedRunJob(1));
        Queue::push(new ChainedRunJob(1));
        Queue::push(new ChainedRunJob(1));

        $result = $this->controls()->pauseTarget(JobTarget::run('test-run:1'));

        $this->assertSame(2, $result['parked_now']);
        $this->assertTrue($result['truncated']);
    }

    public function test_it_refuses_unaddressable_targets(): void
    {
        $this->expectExceptionMessage('The job class name is invalid.');

        JobTarget::forClass('App\Jobs\Foo; rm -rf');
    }

    public function test_live_flow_shows_parked_jobs_apart_from_the_backlog(): void
    {
        $parked = Queue::push(new ChainedRunJob(1));
        Queue::push(new BasicJob);

        $this->controls()->pauseTarget(JobTarget::forClass(ChainedRunJob::class));

        $queue = collect($this->app->make(RedisQueueFlowRepository::class)->get()['queues'])->firstWhere('name', 'default');
        $job = collect($queue['jobs'])->firstWhere('id', $parked);
        $class = collect($queue['job_classes'])->firstWhere('name', ChainedRunJob::class);

        $this->assertSame('paused', $job['status']);
        $this->assertFalse($job['cancellable']);
        $this->assertSame(1, $class['paused']);
        $this->assertSame(1, $queue['pending']);
    }

    public function test_nothing_is_paused_by_default(): void
    {
        $this->assertFalse($this->controls()->anyTargetPaused());
        $this->assertSame([], $this->controls()->pausedTargets());
    }

    protected function job(string $id): object
    {
        return $this->app->make(JobRepository::class)->getJobs([$id])->first();
    }

    protected function controls(): JobControlRepository
    {
        return $this->app->make(JobControlRepository::class);
    }

    /**
     * Make the given repository methods fail the way an unreachable Redis would.
     */
    protected function failOn(string ...$methods): void
    {
        $this->app->instance(JobControlRepository::class, new FailingJobControlRepository(
            $this->app->make(RedisJobControlRepository::class),
            $methods
        ));
    }
}
