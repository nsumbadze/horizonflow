<?php

namespace Laravel\Horizon\Console;

use Illuminate\Console\Command;
use Laravel\Horizon\Contracts\JobControlRepository;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'horizon:resume-jobs')]
class ResumeJobsCommand extends Command
{
    use Concerns\ResolvesJobTarget;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'horizon:resume-jobs
                            {--class= : Resume every job of this class}
                            {--run= : Resume every job of this run}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Resume a paused class or run, putting its parked jobs back on their queues';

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

        $result = $controls->resumeTarget($target);

        $this->components->info("Resumed [{$target->key()}]: {$result['restored']} parked job(s) queued again.");

        return self::SUCCESS;
    }
}
