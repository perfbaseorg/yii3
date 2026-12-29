<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Tests\Fixtures;

use Perfbase\SDK\Extension\ExtensionInterface;

/**
 * Behaves like the extension: everything is kept until reset().
 */
class InMemoryExtension implements ExtensionInterface
{
    /** @var array<int, string> */
    public array $calls = [];

    /** @var array<string, true> */
    private array $activeSpans = [];

    /** @var array<string, string> */
    public array $attributes = [];

    public ?\Throwable $setAttributeException = null;

    /** Stands for a function call of the application. */
    public function record(string $call): void
    {
        if ($this->activeSpans !== []) {
            $this->calls[] = $call;
        }
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function startSpan(string $spanName, int $flags, array $attributes = []): void
    {
        $this->activeSpans[$spanName] = true;
        $this->calls[] = 'span:' . $spanName;
    }

    public function stopSpan(string $spanName): void
    {
        unset($this->activeSpans[$spanName]);
    }

    public function getSpanData(string $spanName = ''): string
    {
        return (string) json_encode(['calls' => $this->calls, 'attributes' => $this->attributes]);
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getWireVersion(): int
    {
        return 1;
    }

    public function getFlags(): int
    {
        return 0;
    }

    public function setAttribute(string $key, string $value): void
    {
        if ($this->setAttributeException !== null && $key === 'action') {
            throw $this->setAttributeException;
        }

        $this->attributes[$key] = $value;
    }

    public function reset(): void
    {
        $this->activeSpans = [];
        $this->calls = [];
        $this->attributes = [];
    }
}
