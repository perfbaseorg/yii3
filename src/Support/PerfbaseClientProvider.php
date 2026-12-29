<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Support;

use Perfbase\SDK\Config;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Extension\PerfbaseExtension;
use Perfbase\SDK\FeatureFlags;
use Perfbase\SDK\Perfbase;
use Perfbase\Yii3\Buffer\BufferFactory;
use Perfbase\Yii3\Buffer\Sender;
use Perfbase\Yii3\Buffer\TraceBuffer;

class PerfbaseClientProvider
{
    private const DEFAULT_API_URL = 'https://ingress.perfbase.cloud';

    /** @var array<string, mixed> */
    private array $config;

    /** @var callable */
    private $clientFactory;

    private ?Perfbase $client = null;
    private bool $initialized = false;
    private bool $traceClaimed = false;

    /**
     * @param array<string, mixed> $config
     * @param callable|null $clientFactory
     * @param BufferFactory|null $buffers Without it, traces are sent at once
     */
    public function __construct(
        array $config,
        private PerfbaseErrorHandler $errorHandler,
        $clientFactory = null,
        private ?BufferFactory $buffers = null
    ) {
        $this->config = $config;
        $this->clientFactory = $clientFactory ?? static fn (Config $config): Perfbase => new Perfbase($config);
    }

    /**
     * The extension holds one trace per process, so only one profile may use it
     * at a time. A profile started inside another one gets false and stays out:
     * its calls are part of the outer trace.
     */
    public function claimTrace(): bool
    {
        if ($this->traceClaimed) {
            return false;
        }

        return $this->traceClaimed = true;
    }

    public function releaseTrace(): void
    {
        $this->traceClaimed = false;
    }

    public function getClient(): ?Perfbase
    {
        if ($this->initialized) {
            return $this->client;
        }

        $this->initialized = true;

        try {
            $sdkConfig = $this->createSdkConfig();

            $factory = $this->clientFactory;
            $client = $factory($sdkConfig);

            if (!$client instanceof Perfbase) {
                throw new \RuntimeException('Perfbase client factory must return a Perfbase instance.');
            }

            $this->client = $client;
        } catch (\Throwable $throwable) {
            $this->client = null;
            $this->errorHandler->handle($throwable, 'sdk_init');
        }

        return $this->client;
    }

    public function createSdkConfig(): Config
    {
        // Config::fromArray() is type-strict; values from env vars arrive as strings.
        return Config::fromArray([
            'api_key' => ConfigValue::stringOrNull($this->config['api_key'] ?? null),
            'api_url' => ConfigValue::stringOrNull($this->config['api_url'] ?? null) ?? self::DEFAULT_API_URL,
            'flags' => ConfigValue::int($this->config['flags'] ?? null, FeatureFlags::DefaultFlags),
            'timeout' => ConfigValue::int($this->config['timeout'] ?? null, 10),
            'proxy' => ConfigValue::stringOrNull($this->config['proxy'] ?? null),
        ]);
    }

    /** The native extension, for what the client does not tell. */
    public function getExtension(): ExtensionInterface
    {
        return new PerfbaseExtension();
    }

    /**
     * Where traces wait for `perfbase:sync`, or null when they are sent at once.
     */
    public function getBuffer(): ?TraceBuffer
    {
        return $this->buffers?->make();
    }

    public function createSender(TraceBuffer $buffer): Sender
    {
        $config = $this->createSdkConfig();

        return new Sender(
            $buffer,
            $config->getApiUrl(),
            (string) $config->getApiKey(),
            $config->getTimeout(),
            $config->getProxy()
        );
    }
}
