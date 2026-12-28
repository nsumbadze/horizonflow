<?php

namespace Laravel\Horizon\Tests\Feature;

use Laravel\Horizon\Contracts\HorizonCommandQueue;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\SupervisorCommands\ContinueWorking;
use Laravel\Horizon\SupervisorCommands\Pause;
use Laravel\Horizon\Tests\ControllerTest;
use Mockery;

class SupervisorControlControllerTest extends ControllerTest
{
    public function test_masters_are_paused_and_continued_through_the_command_queue(): void
    {
        $this->fakeMasters(['web-1-abcd', 'web-2-efgh']);

        $this->postJson('/horizon/api/masters/pause')
            ->assertOk()
            ->assertExactJson(['action' => 'paused', 'signalled' => ['web-1-abcd', 'web-2-efgh']]);

        $this->assertSame([Pause::class], $this->pendingCommands(MasterSupervisor::commandQueueFor('web-1-abcd')));
        $this->assertSame([Pause::class], $this->pendingCommands(MasterSupervisor::commandQueueFor('web-2-efgh')));

        $this->postJson('/horizon/api/masters/continue')->assertOk()->assertJson(['action' => 'continued']);

        $this->assertSame([ContinueWorking::class], $this->pendingCommands(MasterSupervisor::commandQueueFor('web-1-abcd')));
    }

    public function test_an_error_is_returned_when_no_master_is_running(): void
    {
        $this->postJson('/horizon/api/masters/pause')->assertStatus(409);
        $this->postJson('/horizon/api/masters/continue')->assertStatus(409);
    }

    public function test_a_supervisor_is_paused_and_continued_by_its_full_name(): void
    {
        $this->fakeSupervisors(['web-1-abcd:orders', 'web-2-efgh:orders']);

        $this->postJson('/horizon/api/supervisors/web-1-abcd:orders/pause')
            ->assertOk()
            ->assertExactJson(['action' => 'paused', 'supervisor' => 'web-1-abcd:orders', 'signalled' => ['web-1-abcd:orders']]);

        $this->assertSame([Pause::class], $this->pendingCommands('web-1-abcd:orders'));
        $this->assertSame([], $this->pendingCommands('web-2-efgh:orders'));

        $this->postJson('/horizon/api/supervisors/web-1-abcd:orders/continue')->assertOk();

        $this->assertSame([ContinueWorking::class], $this->pendingCommands('web-1-abcd:orders'));
    }

    public function test_a_short_name_only_matches_whole_supervisor_names(): void
    {
        $this->fakeSupervisors(['web-1-abcd:orders', 'web-1-abcd:bulk-orders']);

        $this->postJson('/horizon/api/supervisors/orders/pause')
            ->assertOk()
            ->assertJson(['signalled' => ['web-1-abcd:orders']]);

        $this->assertSame([], $this->pendingCommands('web-1-abcd:bulk-orders'));
    }

    public function test_an_error_is_returned_when_the_supervisor_is_not_running(): void
    {
        $this->fakeSupervisors(['web-1-abcd:orders']);

        $this->postJson('/horizon/api/supervisors/missing/pause')->assertNotFound();
        $this->postJson('/horizon/api/supervisors/missing/continue')->assertNotFound();

        $this->assertSame([], $this->pendingCommands('web-1-abcd:orders'));
    }

    /**
     * @param  array<int, string>  $names
     */
    protected function fakeMasters(array $names): void
    {
        $masters = Mockery::mock(MasterSupervisorRepository::class);
        $masters->shouldReceive('all')->andReturn(array_map(fn (string $name): object => (object) ['name' => $name], $names));

        $this->app->instance(MasterSupervisorRepository::class, $masters);
    }

    /**
     * @param  array<int, string>  $names
     */
    protected function fakeSupervisors(array $names): void
    {
        $supervisors = Mockery::mock(SupervisorRepository::class);
        $supervisors->shouldReceive('all')->andReturn(array_map(fn (string $name): object => (object) ['name' => $name], $names));

        $this->app->instance(SupervisorRepository::class, $supervisors);
    }

    /**
     * Drain the commands waiting on the given command queue.
     *
     * @return array<int, class-string>
     */
    protected function pendingCommands(string $queue): array
    {
        return array_column($this->app->make(HorizonCommandQueue::class)->pending($queue), 'command');
    }
}
