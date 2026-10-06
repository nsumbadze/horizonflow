<?php

namespace Laravel\Horizon\Console;

use Illuminate\Console\Command;
use Laravel\Horizon\Contracts\JobControlRepository;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'horizon:pause-jobs')]
class PauseJobsCommand extends Command
{
    use Concerns\ResolvesJobTarget;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'horizon:pause-jobs
                            {--class= : Pause every job of this class}
                            {--run= : Pause every job of this run}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Pause every job of a class or run, without pausing its queue';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(JobControlRepository $controls)
    {
        if (($target = $this->jobTarget()) === null) {
            return self::FAILURE;
        }

        $result = $controls->pauseTarget($target);

        $this->components->info("Paused [{$target->key()}]: {$result['parked_now']} waiting job(s) parked.");

        if ($result['parked_now'] === 0) {
            $this->components->warn("No waiting job matched [{$target->key()}]. If that is unexpected, check the name; jobs that match are still parked when a worker picks them up.");
        }

        if ($result['truncated']) {
            $this->components->warn("Only the first {$result['scanned']} pending jobs were checked; the rest are parked as workers reach them.");
        }

        return self::SUCCESS;
    }
}
