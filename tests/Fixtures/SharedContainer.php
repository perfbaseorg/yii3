<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Tests\Fixtures;

use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Yiisoft\Injector\Injector;

/**
 * As the application's container: each service is made once, and classes it
 * was not told about are built from their constructors.
 */
class SharedContainer implements ContainerInterface
{
    /** @var array<string, mixed> */
    private array $made = [];

    /** @param array<string, mixed> $entries Services, or closures that make them */
    public function __construct(private array $entries)
    {
    }

    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->made)) {
            return $this->made[$id];
        }

        if (array_key_exists($id, $this->entries)) {
            $entry = $this->entries[$id];

            return $this->made[$id] = $entry instanceof \Closure ? $entry($this) : $entry;
        }

        if (class_exists($id)) {
            return $this->made[$id] = (new Injector($this))->make($id);
        }

        throw new class ("Nothing for $id") extends \RuntimeException implements NotFoundExceptionInterface {
        };
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->entries);
    }
}
