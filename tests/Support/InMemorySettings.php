<?php

namespace Ekumanov\LinkPreview\Tests\Support;

use Flarum\Settings\SettingsRepositoryInterface;

/**
 * Minimal in-memory implementation of Flarum's settings interface, shared by the
 * unit tests.
 */
final class InMemorySettings implements SettingsRepositoryInterface
{
    /** @param array<string,mixed> $values */
    public function __construct(private array $values = []) {}

    public function all(): array
    {
        return $this->values;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->values[$key] = $value;
    }

    public function delete(string $keyLike): void
    {
        // Real Flarum supports SQL LIKE patterns; tests don't need that.
        unset($this->values[$keyLike]);
    }
}
