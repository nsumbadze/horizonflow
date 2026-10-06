<?php

namespace Laravel\Horizon\Console\Concerns;

use InvalidArgumentException;
use Laravel\Horizon\JobTarget;

trait ResolvesJobTarget
{
    /**
     * Get the class or run named by the --class or --run option.
     */
    protected function jobTarget(): ?JobTarget
    {
        $class = (string) $this->option('class');
        $run = (string) $this->option('run');

        if (($class === '') === ($run === '')) {
            $this->components->error('Pass exactly one of --class or --run.');

            return null;
        }

        try {
            return $class !== '' ? JobTarget::forClass($class) : JobTarget::run($run);
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return null;
        }
    }
}
