<?php

namespace Laravel\Horizon;

use InvalidArgumentException;

/**
 * A set of queued jobs an operator can pause, resume, or remove together.
 *
 * A target is either every job of one class, which needs nothing from the
 * application, or every job of one run, which needs the job to declare a
 * cancellationGroup(). Both resolve to a stable key that is safe to store.
 */
final class JobTarget
{
    public const CLASS_TYPE = 'class';

    public const RUN_TYPE = 'run';

    private function __construct(
        public string $type,
        public string $value,
    ) {
    }

    /**
     * Target every job of the given class.
     */
    public static function forClass(string $class): self
    {
        $class = ltrim(trim($class), '\\');

        if (! self::validClass($class)) {
            throw new InvalidArgumentException('The job class name is invalid.');
        }

        return new self(self::CLASS_TYPE, $class);
    }

    /**
     * Target every job of the given run.
     */
    public static function run(string $group): self
    {
        $group = trim($group);

        if (! preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $group)) {
            throw new InvalidArgumentException('The run group may only contain letters, numbers, dashes, underscores, dots, and colons.');
        }

        return new self(self::RUN_TYPE, $group);
    }

    /**
     * Build a target from a type and value, as given by a request or command.
     */
    public static function from(string $type, string $value): self
    {
        return match ($type) {
            self::CLASS_TYPE => self::forClass($value),
            self::RUN_TYPE => self::run($value),
            default => throw new InvalidArgumentException('The target type must be "class" or "run".'),
        };
    }

    /**
     * Build a target from its stored key.
     */
    public static function fromKey(string $key): ?self
    {
        $parts = explode(':', $key, 2);

        if (count($parts) !== 2) {
            return null;
        }

        try {
            return self::from($parts[0], $parts[1]);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Get the narrowest target the job in the given payload belongs to.
     *
     * A job that declares a run is addressed by that run, so pausing it leaves
     * other runs of the same class alone. Anything else is addressed by class.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function forPayload(array $payload, JobRunInspector $runs): ?self
    {
        $group = $runs->groupForPayload($payload);

        if ($group !== null) {
            return self::run($group);
        }

        $class = self::classOf($payload);

        return $class === null ? null : self::forClass($class);
    }

    /**
     * Get the job class named by the given payload, without unserializing it.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function classOf(array $payload): ?string
    {
        $class = $payload['data']['commandName'] ?? null;

        if (! is_string($class)) {
            return null;
        }

        $class = ltrim($class, '\\');

        return self::validClass($class) ? $class : null;
    }

    /**
     * Get the key this target is stored under.
     */
    public function key(): string
    {
        return $this->type.':'.$this->value;
    }

    /**
     * Get a short, key-safe hash of this target.
     */
    public function hash(): string
    {
        return sha1($this->key());
    }

    public function isClass(): bool
    {
        return $this->type === self::CLASS_TYPE;
    }

    public function isRun(): bool
    {
        return $this->type === self::RUN_TYPE;
    }

    /**
     * Determine whether the job in the given payload belongs to this target.
     *
     * @param  array<string, mixed>  $payload
     */
    public function matches(array $payload, JobRunInspector $runs): bool
    {
        return $this->isClass()
            ? self::classOf($payload) === $this->value
            : $runs->groupForPayload($payload) === $this->value;
    }

    /**
     * @return array{type: string, value: string, key: string}
     */
    public function toArray(): array
    {
        return ['type' => $this->type, 'value' => $this->value, 'key' => $this->key()];
    }

    private static function validClass(string $class): bool
    {
        return (bool) preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/', $class)
            && strlen($class) <= 255;
    }
}
