<?php

namespace Laravel\Horizon\Tests\Feature\Jobs;

class JobWithReadonlyParameters
{
    /**
     * Create a new job instance.
     *
     * @param  array<string, mixed>  $options
     * @return void
     */
    public function __construct(
        public readonly int $orderId,
        protected readonly array $options,
        public string $name,
    ) {
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        //
    }
}
