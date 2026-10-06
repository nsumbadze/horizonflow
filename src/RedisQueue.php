<?php

namespace Laravel\Horizon;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Queue\RedisQueue as BaseQueue;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\JobControlRepository;
use Laravel\Horizon\Events\JobDeleted;
use Laravel\Horizon\Events\JobPending;
use Laravel\Horizon\Events\JobPushed;
use Laravel\Horizon\Events\JobReleased;
use Laravel\Horizon\Events\JobReserved;
use Laravel\Horizon\Events\JobsMigrated;

class RedisQueue extends BaseQueue
{
    /**
     * The job that last pushed to queue via the "push" method.
     *
     * @var object|string
     */
    protected $lastPushed;

    /**
     * Reserved jobs removed without running, so not recorded as completed.
     *
     * @var \WeakMap<\Illuminate\Queue\Jobs\RedisJob, bool>|null
     */
    protected $silentlyDeleted;

    /**
     * Get the number of queue jobs that are ready to process.
     *
     * @param  string|null  $queue
     * @return int
     */
    public function readyNow($queue = null)
    {
        $key = method_exists(parent::class, 'getQueueRedisKey')
            ? $this->getQueueRedisKey($queue)
            : $this->getQueue($queue);

        return $this->getConnection()->llen($key);
    }

    /**
     * Push a new job onto the queue.
     *
     * @param  object|string  $job
     * @param  mixed  $data
     * @param  string|null  $queue
     * @return mixed
     */
    #[\Override]
    public function push($job, $data = '', $queue = null)
    {
        return $this->enqueueUsing(
            $job,
            $this->createPayload($job, $this->getQueue($queue), $data),
            $queue,
            null,
            function ($payload, $queue) use ($job) {
                $this->lastPushed = $job;

                return $this->pushRaw($payload, $queue);
            }
        );
    }

    /**
     * Push a raw payload onto the queue.
     *
     * @param  string  $payload
     * @param  string|null  $queue
     * @param  array  $options
     * @return mixed
     */
    #[\Override]
    public function pushRaw($payload, $queue = null, array $options = [])
    {
        $payload = (new JobPayload($payload))->prepare($this->lastPushed);

        $this->event($this->getQueue($queue), new JobPending($payload->value));

        parent::pushRaw($payload->value, $queue, $options);

        $this->event($this->getQueue($queue), new JobPushed($payload->value));

        return $payload->id();
    }

    /**
     * Create a payload string from the given job and data.
     *
     * @param  string  $job
     * @param  string  $queue
     * @param  mixed  $data
     * @return array
     */
    #[\Override]
    protected function createPayloadArray($job, $queue, $data = '')
    {
        $payload = parent::createPayloadArray($job, $queue, $data);

        $payload['id'] = $payload['uuid'];

        return $payload;
    }

    /**
     * Push a new job onto the queue after a delay.
     *
     * @param  \DateTimeInterface|\DateInterval|int  $delay
     * @param  string  $job
     * @param  mixed  $data
     * @param  string|null  $queue
     * @return mixed
     */
    #[\Override]
    public function later($delay, $job, $data = '', $queue = null)
    {
        $args = version_compare(Application::VERSION, '12.11.0', '>=')
            ? [$job, $queue, $data, $delay]
            : [$job, $queue, $data];

        $payload = (new JobPayload($this->createPayload(...$args)))->prepare($job)->value;

        if (method_exists($this, 'enqueueUsing')) {
            return $this->enqueueUsing(
                $job,
                $payload,
                $queue,
                $delay,
                function ($payload, $queue, $delay) {
                    $this->event($this->getQueue($queue), new JobPending($payload));

                    return tap(parent::laterRaw($delay, $payload, $queue), function () use ($payload, $queue) {
                        $this->event($this->getQueue($queue), new JobPushed($payload));
                    });
                }
            );
        }

        $this->event($this->getQueue($queue), new JobPending($payload));

        return tap(parent::laterRaw($delay, $payload, $queue), function () use ($payload, $queue) {
            $this->event($this->getQueue($queue), new JobPushed($payload));
        });
    }

    /**
     * Pop the next job off of the queue.
     *
     * @param  string|null  $queue
     * @param  int  $index
     * @return \Illuminate\Contracts\Queue\Job|null
     */
    #[\Override]
    public function pop($queue = null, $index = 0)
    {
        $queueName = $this->controlQueueName($queue);
        $controls = $this->jobControls();

        if ($controls?->pausedQueue((string) $this->getConnectionName(), $queueName) !== null) {
            return null;
        }

        $result = parent::pop($queue, $index);

        // Jobs of a cancelled run are dropped, and jobs of a paused class or
        // run are parked, as they come off the queue: the worker never sees
        // them, and the next job is tried instead. The bound keeps one pop
        // from walking an arbitrarily long held-back backlog.
        for (
            $skipped = 0;
            $result && $skipped < 100 && ($this->dropIfCancelled($controls, $result) || $this->parkIfPaused($controls, $result));
            $skipped++
        ) {
            $result = parent::pop($queue, $index);
        }

        if (! $result) {
            return null;
        }

        $this->event($this->getQueue($queue), new JobReserved($result->getReservedJob()));

        // A cancellation may have lost the ready-list reservation race. Honor
        // its request before user code starts whenever the marker is already
        // visible at this boundary.
        if ($controls?->cancellationRequested((string) $result->getJobId())) {
            $controls->acknowledgeCancellation((string) $result->getJobId());
            $result->delete();

            return null;
        }

        return $result;
    }

    /**
     * Atomically remove an exact payload while it is still ready or delayed.
     */
    public function removePending(string $queue, string $payload): bool
    {
        $key = method_exists(parent::class, 'getQueueRedisKey')
            ? $this->getQueueRedisKey($queue)
            : $this->getQueue($queue);

        return (int) $this->getConnection()->eval(
            LuaScripts::cancelPending(),
            3,
            $key,
            $key.':delayed',
            $key.':notify',
            $payload
        ) > 0;
    }

    /**
     * Atomically move an exact payload from the queue into a parking list.
     */
    public function parkPending(string $queue, string $payload, string $parking): bool
    {
        $key = $this->queueKey($queue);

        return (int) $this->getConnection()->eval(
            LuaScripts::parkPending(),
            4,
            $key,
            $key.':delayed',
            $key.':notify',
            $this->parkingKey($queue, $parking),
            $payload
        ) > 0;
    }

    /**
     * Move a reserved job into a parking list instead of running it.
     *
     * The original payload is parked, so the attempt this reservation counted
     * is given back. The job is then marked deleted for the worker without
     * being recorded as completed.
     *
     * @param  \Illuminate\Queue\Jobs\RedisJob  $job
     */
    public function parkReserved($job, string $parking): bool
    {
        $queue = (string) $job->getQueue();
        $key = $this->queueKey($queue);

        $parked = (int) $this->getConnection()->eval(
            LuaScripts::parkReserved(),
            2,
            $key.':reserved',
            $this->parkingKey($queue, $parking),
            $job->getReservedJob(),
            $job->getRawBody()
        ) > 0;

        if ($parked) {
            $this->deleteSilently($job);
        }

        return $parked;
    }

    /**
     * Move every job in a parking list back onto the queue.
     *
     * @return array<int, string>
     */
    public function unpark(string $queue, string $parking): array
    {
        $key = $this->queueKey($queue);

        $payloads = $this->getConnection()->eval(
            LuaScripts::unparkAll(),
            4,
            $key,
            $key.':delayed',
            $key.':notify',
            $this->parkingKey($queue, $parking)
        );

        $payloads = is_array($payloads) ? array_values(array_filter($payloads, 'is_string')) : [];

        foreach ($payloads as $payload) {
            $this->event($this->getQueue($queue), new JobPending($payload));
        }

        return $payloads;
    }

    /**
     * Remove and return every job in a parking list without queueing it.
     *
     * @return array<int, string>
     */
    public function discardParked(string $queue, string $parking): array
    {
        $key = $this->parkingKey($queue, $parking);
        $entries = [];

        while (is_string($entry = $this->getConnection()->lpop($key))) {
            $job = json_decode($entry, true);

            if (is_array($job) && is_string($job['payload'] ?? null)) {
                $entries[] = $job['payload'];
            }
        }

        return $entries;
    }

    /**
     * Get the number of jobs in a parking list.
     */
    public function parkedSize(string $queue, string $parking): int
    {
        return (int) $this->getConnection()->llen($this->parkingKey($queue, $parking));
    }

    /**
     * Get the parking list key for the given queue.
     *
     * It shares the queue key's hash tag, so it lives in the same cluster slot
     * as the ready list it moves jobs to and from.
     */
    protected function parkingKey(string $queue, string $parking): string
    {
        return $this->queueKey($queue).':parked:'.$parking;
    }

    /**
     * Get the Redis key of the given queue.
     */
    protected function queueKey(?string $queue): string
    {
        return method_exists(parent::class, 'getQueueRedisKey')
            ? $this->getQueueRedisKey($queue)
            : $this->getQueue($queue);
    }

    /**
     * Migrate the delayed jobs that are ready to the regular queue.
     *
     * @param  string  $from
     * @param  string  $to
     * @return void
     */
    #[\Override]
    public function migrateExpiredJobs($from, $to)
    {
        return tap(parent::migrateExpiredJobs($from, $to), function ($jobs) use ($to) {
            $this->event($to, new JobsMigrated($jobs === false ? [] : $jobs));
        });
    }

    /**
     * Delete a reserved job from the queue.
     *
     * @param  string  $queue
     * @param  \Illuminate\Queue\Jobs\RedisJob  $job
     * @return void
     */
    #[\Override]
    public function deleteReserved($queue, $job)
    {
        parent::deleteReserved($queue, $job);

        if (isset($this->silentlyDeleted[$job])) {
            unset($this->silentlyDeleted[$job]);

            return;
        }

        $this->event($this->getQueue($queue), new JobDeleted($job, $job->getReservedJob()));
    }

    /**
     * Delete a reserved job from the reserved queue and release it.
     *
     * @param  string  $queue
     * @param  \Illuminate\Queue\Jobs\RedisJob  $job
     * @param  int  $delay
     * @return void
     */
    #[\Override]
    public function deleteAndRelease($queue, $job, $delay)
    {
        parent::deleteAndRelease($queue, $job, $delay);

        $this->event($this->getQueue($queue), new JobReleased($job->getReservedJob(), $delay));
    }

    /**
     * Fire the given event if a dispatcher is bound.
     *
     * @param  string  $queue
     * @param  mixed  $event
     * @return void
     */
    protected function event($queue, $event)
    {
        if ($this->container && $this->container->bound(Dispatcher::class)) {
            $queue = Str::replaceFirst('queues:', '', $queue);

            $this->container->make(Dispatcher::class)->dispatch(
                $event->connection($this->getConnectionName())->queue($queue)
            );
        }
    }

    /**
     * Remove a reserved job without recording it as completed.
     *
     * The worker still sees it as deleted, so it is never run, but Horizon
     * keeps whatever status the caller gave it, such as cancelled or paused.
     *
     * @param  \Illuminate\Queue\Jobs\RedisJob  $job
     */
    public function deleteSilently($job): void
    {
        $this->silentlyDeleted ??= new \WeakMap;
        $this->silentlyDeleted[$job] = true;

        $job->delete();
    }

    /**
     * Drop a freshly reserved job if its run is cancelled.
     *
     * A lookup that fails here leaves the job alone: the DropCancelledRunJobs
     * listener checks again before it runs and applies the configured
     * failure policy there.
     *
     * @param  \Illuminate\Queue\Jobs\RedisJob  $job
     */
    protected function dropIfCancelled(?JobControlRepository $controls, $job): bool
    {
        if ($controls === null || ! $this->container) {
            return false;
        }

        try {
            if (! $controls->anyRunCancelled()) {
                return false;
            }

            $payload = $job->payload();
            $group = is_array($payload) ? $this->container->make(JobRunInspector::class)->groupForPayload($payload) : null;

            if ($group === null || ! $controls->runCancelled($group)) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        try {
            $controls->recordRunDrop($group, is_string($id = $job->getJobId()) ? $id : null);
        } catch (\Throwable) {
            // Bookkeeping never decides whether the drop happens.
        }

        $this->deleteSilently($job);

        return true;
    }

    /**
     * Park a freshly reserved job if its class or run is paused.
     *
     * A lookup that fails here leaves the job alone: the ParkPausedJobs
     * listener checks again before it runs and applies the configured
     * failure policy there.
     *
     * @param  \Illuminate\Queue\Jobs\RedisJob  $job
     */
    protected function parkIfPaused(?JobControlRepository $controls, $job): bool
    {
        if ($controls === null) {
            return false;
        }

        try {
            if (! $controls->anyTargetPaused()) {
                return false;
            }

            $payload = $job->payload();
            $target = is_array($payload) ? $controls->pausedTargetFor($payload) : null;

            return $target !== null && $controls->parkReservedJob($target, $job);
        } catch (\Throwable) {
            return false;
        }
    }

    protected function jobControls(): ?JobControlRepository
    {
        if (! $this->container || ! $this->container->bound(JobControlRepository::class)) {
            return null;
        }

        return $this->container->make(JobControlRepository::class);
    }

    protected function controlQueueName(?string $queue): string
    {
        return Str::replaceFirst('queues:', '', $this->getQueue($queue));
    }
}
