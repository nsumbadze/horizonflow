<?php

namespace Laravel\Horizon\Http\Controllers;

use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\HorizonCommandQueue;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Http\Middleware\AuthenticateControl;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\SupervisorCommands\ContinueWorking;
use Laravel\Horizon\SupervisorCommands\Pause;

class SupervisorControlController extends Controller
{
    public function __construct()
    {
        parent::__construct();

        $this->middleware(AuthenticateControl::class);
    }

    /**
     * Pause all Horizon master supervisors for this application.
     *
     * @return array<string, mixed>
     */
    public function pauseMasters(MasterSupervisorRepository $masters, HorizonCommandQueue $commands): array
    {
        return $this->signalMasters($masters, $commands, Pause::class, 'paused');
    }

    /**
     * Continue all Horizon master supervisors for this application.
     *
     * @return array<string, mixed>
     */
    public function continueMasters(MasterSupervisorRepository $masters, HorizonCommandQueue $commands): array
    {
        return $this->signalMasters($masters, $commands, ContinueWorking::class, 'continued');
    }

    /**
     * Pause a single Horizon supervisor.
     *
     * @return array<string, mixed>
     */
    public function pauseSupervisor(string $name, SupervisorRepository $supervisors, HorizonCommandQueue $commands): array
    {
        return $this->signalSupervisor($name, $supervisors, $commands, Pause::class, 'paused');
    }

    /**
     * Continue a single Horizon supervisor.
     *
     * @return array<string, mixed>
     */
    public function continueSupervisor(string $name, SupervisorRepository $supervisors, HorizonCommandQueue $commands): array
    {
        return $this->signalSupervisor($name, $supervisors, $commands, ContinueWorking::class, 'continued');
    }

    /**
     * Queue the given command for every running master supervisor.
     *
     * @param  class-string  $command
     * @return array<string, mixed>
     */
    protected function signalMasters(
        MasterSupervisorRepository $masters,
        HorizonCommandQueue $commands,
        string $command,
        string $action,
    ): array {
        $names = collect($masters->all())->pluck('name')->values();

        if ($names->isEmpty()) {
            abort(409, 'No running Horizon master supervisors were found.');
        }

        $names->each(fn (string $name) => $commands->push(MasterSupervisor::commandQueueFor($name), $command));

        return [
            'action' => $action,
            'signalled' => $names->all(),
        ];
    }

    /**
     * Queue the given command for the supervisors matching the given name.
     *
     * The name may be the full "master:supervisor" name or the configured short
     * name, which addresses that supervisor on every machine running Horizon.
     *
     * @param  class-string  $command
     * @return array<string, mixed>
     */
    protected function signalSupervisor(
        string $name,
        SupervisorRepository $supervisors,
        HorizonCommandQueue $commands,
        string $command,
        string $action,
    ): array {
        $names = collect($supervisors->all())
            ->pluck('name')
            ->filter(fn (string $supervisor): bool => $supervisor === $name || Str::endsWith($supervisor, ':'.$name))
            ->values();

        if ($names->isEmpty()) {
            abort(404, 'Supervisor not found.');
        }

        $names->each(fn (string $supervisor) => $commands->push($supervisor, $command));

        return [
            'action' => $action,
            'supervisor' => $name,
            'signalled' => $names->all(),
        ];
    }
}
