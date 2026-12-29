<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Tests\Fixtures;

use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\Yii3\Buffer\BufferFactory;
use Perfbase\Yii3\Buffer\Sender;
use Perfbase\Yii3\Buffer\TraceBuffer;
use Perfbase\Yii3\Support\ConfigValue;
use Perfbase\Yii3\Support\PerfbaseClientProvider;
use Perfbase\Yii3\Support\PerfbaseErrorHandler;

/**
 * The package's provider with the test's extension, and a sender for the test
 * ingest, which speaks plain HTTP.
 */
class BufferClientProvider extends PerfbaseClientProvider
{
    /**
     * @param array<string, mixed> $perfbase
     */
    public function __construct(
        private array $perfbase,
        PerfbaseErrorHandler $errorHandler,
        BufferFactory $buffers,
        callable $clientFactory,
        private ExtensionInterface $extension,
        private string $url
    ) {
        parent::__construct($perfbase, $errorHandler, $clientFactory, $buffers);
    }

    public function getExtension(): ExtensionInterface
    {
        return $this->extension;
    }

    public function createSender(TraceBuffer $buffer): Sender
    {
        return new Sender(
            $buffer,
            $this->url,
            (string) ($this->perfbase['api_key'] ?? ''),
            ConfigValue::int($this->perfbase['timeout'] ?? null, 10)
        );
    }
}
