<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Profiling;

use Perfbase\SDK\Exception\PerfbaseException;
use Perfbase\SDK\Perfbase;
use Perfbase\Yii3\Buffer\TraceBuffer;
use Perfbase\Yii3\Support\PerfbaseClientProvider;
use Perfbase\Yii3\Support\PerfbaseErrorHandler;

abstract class AbstractProfiler
{
    /** @var array<string, mixed> */
    protected array $config;

    /** @var array<string, string> */
    protected array $attributes = [];

    private ?Perfbase $client = null;
    private bool $started = false;

    /** @var array<int, string>|null The traces of capture() while it runs. */
    private static ?array $captured = null;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        protected string $spanName,
        protected PerfbaseClientProvider $clientProvider,
        protected PerfbaseErrorHandler $errorHandler,
        array $config,
        protected string $environment,
        protected string $appVersion
    ) {
        $this->config = $config;
    }

    public function startProfiling(): void
    {
        if ($this->started) {
            return;
        }

        $claimed = false;

        try {
            // Decide before touching the SDK: a disabled or filtered context must
            // not build a client (which fails and logs when no API key is set).
            if ((self::$captured === null && !$this->passesSampleRateCheck()) || !$this->shouldProfile()) {
                return;
            }

            $this->client = $this->clientProvider->getClient();
            if ($this->client === null) {
                return;
            }

            if (!$this->client->isExtensionAvailable()) {
                return;
            }

            $claimed = $this->clientProvider->claimTrace();
            if (!$claimed) {
                return;
            }

            $this->client->startTraceSpan($this->spanName);
            $this->setDefaultAttributes();
            $this->started = true;
        } catch (\Throwable $throwable) {
            $this->started = false;
            if ($claimed) {
                $this->discardTrace();
            }
            $this->errorHandler->handle($throwable, 'start_profiling');
        }
    }

    public function stopProfiling(): void
    {
        if (!$this->started || $this->client === null) {
            return;
        }

        // The SDK clears the trace itself only after a successful upload, as
        // does taking the trace to keep it.
        $cleared = false;

        try {
            foreach ($this->attributes as $key => $value) {
                $this->client->setAttribute($key, $value);
            }

            if (!$this->client->stopTraceSpan($this->spanName)) {
                return;
            }

            if (!$this->shouldSubmitTrace()) {
                return;
            }

            if (self::$captured !== null) {
                self::$captured[] = $this->takeTrace($this->client)['payload'];
                return;
            }

            $buffer = $this->clientProvider->getBuffer();
            if ($buffer !== null) {
                $trace = $this->takeTrace($this->client);
                $buffer->store($trace['payload'], $trace['version'], $trace['wire']);
                return;
            }

            $result = $this->client->submitTrace();
            $cleared = $result->isSuccess();
            if (!$cleared) {
                $this->errorHandler->handle(
                    new \RuntimeException(sprintf(
                        'Trace submission failed (%s): %s',
                        $result->getStatus(),
                        $result->getMessage()
                    )),
                    'submit_trace'
                );
            }
        } catch (\Throwable $throwable) {
            $this->errorHandler->handle($throwable, 'stop_profiling');
        } finally {
            $this->started = false;
            if ($cleared) {
                $this->clientProvider->releaseTrace();
            } else {
                $this->discardTrace();
            }
        }
    }

    /**
     * Run something and return its traces instead of sending them. Nothing is
     * left out by the sample rate.
     *
     * @internal
     * @return array<int, string>
     */
    public static function capture(callable $run): array
    {
        self::$captured = [];

        try {
            $run();

            return self::$captured ?? [];
        } finally {
            self::$captured = null;
        }
    }

    /**
     * Take the finished trace from the extension.
     *
     * @return array{payload: string, version: string, wire: int}
     */
    private function takeTrace(Perfbase $client): array
    {
        $extension = $this->clientProvider->getExtension();

        try {
            // As submitTrace() does, so that both ways record the same.
            $client->setAttribute('feature_flags', (string) $extension->getFlags());
            $payload = $client->getTraceData();
            $version = $extension->getVersion();
            $wireVersion = $extension->getWireVersion();
        } finally {
            $client->reset();
        }

        if ($payload === '' || $version === '' || $wireVersion <= 0) {
            throw new PerfbaseException('Extension returned no usable trace');
        }

        return ['payload' => $payload, 'version' => $version, 'wire' => $wireVersion];
    }

    /**
     * Whatever happened to the upload, nothing of this request or command may
     * stay behind for the next one.
     */
    private function discardTrace(): void
    {
        try {
            $this->client?->reset();
        } catch (\Throwable $throwable) {
            $this->errorHandler->handle($throwable, 'reset_trace');
        } finally {
            $this->clientProvider->releaseTrace();
        }
    }

    public function setAttribute(string $key, string $value): void
    {
        $this->attributes[$key] = $value;
    }

    /**
     * @param array<string, string> $attributes
     */
    public function setAttributes(array $attributes): void
    {
        foreach ($attributes as $key => $value) {
            $this->setAttribute($key, $value);
        }
    }

    public function setException(\Throwable $throwable): void
    {
        // Class name only: messages can hold personal data, tokens or SQL values.
        $this->setAttribute('exception', get_debug_type($throwable));
    }

    public function setExitCode(int $exitCode): void
    {
        $this->setAttribute('exit_code', (string) $exitCode);
    }

    public function hasStarted(): bool
    {
        return $this->started;
    }

    protected function setDefaultAttributes(): void
    {
        $this->setAttributes([
            'hostname' => gethostname() ?: '',
            'environment' => $this->environment,
            'app_version' => $this->appVersion,
            'php_version' => phpversion() ?: '',
        ]);
    }

    protected function passesSampleRateCheck(): bool
    {
        $sampleRate = $this->config['sample_rate'] ?? 0.1;

        if (!is_numeric($sampleRate)) {
            throw new \RuntimeException('Configured perfbase sample_rate must be numeric.');
        }

        $sampleRate = (float) $sampleRate;

        if ($sampleRate < 0.0 || $sampleRate > 1.0) {
            throw new \RuntimeException('Configured perfbase sample_rate must be between 0.0 and 1.0.');
        }

        if ($sampleRate === 1.0) {
            return true;
        }

        if ($sampleRate === 0.0) {
            return false;
        }

        return (mt_rand() / mt_getrandmax()) <= $sampleRate;
    }

    abstract protected function shouldProfile(): bool;

    protected function shouldSubmitTrace(): bool
    {
        return true;
    }
}
