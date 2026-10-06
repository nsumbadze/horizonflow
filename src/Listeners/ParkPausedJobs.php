<?php

namespace Laravel\Horizon\Listeners;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\Events\JobProcessing;
use Laravel\Horizon\Contracts\JobControlRepository;
use Laravel\Horizon\Exceptions\CancellationStateUnavailableException;
use Throwable;

/**
 * Park a job whose class or run is paused, before it runs.
 *
 * The original payload is moved into the target's parking list and the
 * reserved copy is removed, so the job neither runs nor spends an attempt.
 * This is what holds back a self-chained walk: the job in flight may still
 * queue its successor, but that successor is parked the moment a worker picks
 * it up, and runs once the target is resumed.
 *
 * The lookups fail in the same directions as run cancellation: an unreadable
 * "is anything paused?" lets work carry on, while an unreadable "is this
 * job's target paused?" holds the job back unless
 * `cancellation.on_lookup_failure` is `run`.
 */
class ParkPausedJobs
{
    /**
     * Create a new listener instance.
     *
     * @return void
     */
    public function __construct(
        protected JobControlRepository $controls,
        protected ExceptionHandler $exceptions,
    ) {
    }

    /**
     * Handle the event.
     *
     * @return void
     *
     * @throws \Laravel\Horizon\Exceptions\CancellationStateUnavailableException
     */
    public function handle(JobProcessing $event)
    {
        $job = $event->job;

        if ($job->isDeleted() || $job->isReleased()) {
            return;
        }

        try {
            if (! $this->controls->anyTargetPaused()) {
                return;
            }
        } catch (Throwable $e) {
            $this->exceptions->report($e);

            return;
        }

        $payload = $job->payload();

        if (! is_array($payload)) {
            return;
        }

        try {
            $target = $this->controls->pausedTargetFor($payload);

            if ($target === null) {
                return;
            }

            $this->controls->parkReservedJob($target, $job);
        } catch (Throwable $e) {
            $this->exceptions->report($e);

            if ($this->deferWhenUnknown()) {
                throw new CancellationStateUnavailableException(
                    'Could not determine whether this job is paused, so the job was not run.'
                );
            }
        }
    }

    /**
     * Determine whether an unreadable pause should hold the job back.
     *
     * @return bool
     */
    protected function deferWhenUnknown()
    {
        return config('horizonxflow.cancellation.on_lookup_failure', 'defer') !== 'run';
    }
}
