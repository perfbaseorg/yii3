<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Tests\Fixtures;

use Psr\SimpleCache\CacheInterface;

class BrokenCache implements CacheInterface
{
    public function get(string $key, mixed $default = null): mixed
    {
        throw new \RuntimeException('cache down');
    }

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        throw new \RuntimeException('cache down');
    }

    public function delete(string $key): bool
    {
        throw new \RuntimeException('cache down');
    }

    public function clear(): bool
    {
        throw new \RuntimeException('cache down');
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        throw new \RuntimeException('cache down');
    }

    /** @param iterable<mixed> $values */
    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool
    {
        throw new \RuntimeException('cache down');
    }

    public function deleteMultiple(iterable $keys): bool
    {
        throw new \RuntimeException('cache down');
    }

    public function has(string $key): bool
    {
        throw new \RuntimeException('cache down');
    }
}
