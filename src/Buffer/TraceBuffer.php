<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Buffer;

use Psr\SimpleCache\CacheInterface;

/**
 * Finished traces that wait for `yii perfbase:sync`.
 *
 * A trace is an array with `key` (how the store finds it again), `id`, `w`
 * (wire version), `v` (extension version), `t` (created at) and `payload`.
 */
abstract class TraceBuffer
{
    /** A claim that is not finished within this time is free again. */
    public const CLAIM_SECONDS = 120;

    public const BATCH_TRACES = 100;

    /** The ingest's limit on the whole body of a request. */
    public const BATCH_BYTES = 16777216;

    /** `PBB1`, before the first trace. */
    protected const BODY_BYTES = 4;

    /** The ingest refuses the whole request over a longer header. */
    private const HEADER_BYTES = 1024;

    /** Around each payload: two lengths of 4 bytes and the header. */
    private const FRAME_BYTES = self::HEADER_BYTES + 8;

    /** @var array<string, array{0: int, 1: int}> Value and expiry, for this process. */
    private static array $remembered = [];

    /** @var array<string, mixed> The normalised `sending` settings. */
    protected array $settings;

    private bool $debug;
    private bool $logErrors;
    private ?CacheInterface $cache;
    private ?string $markerDirectory;

    /**
     * @param array<string, mixed> $settings The normalised `sending` settings
     * @param ?CacheInterface $cache The application's cache, when it has one
     * @param ?string $markerDirectory Where to remember the size without a cache
     */
    public function __construct(
        array $settings,
        bool $debug = false,
        bool $logErrors = true,
        ?CacheInterface $cache = null,
        ?string $markerDirectory = null
    ) {
        $this->settings = $settings;
        $this->debug = $debug;
        $this->logErrors = $logErrors;
        $this->cache = $cache;
        $this->markerDirectory = $markerDirectory;
    }

    /**
     * Keep a trace for later. A full buffer drops it.
     */
    public function store(string $payload, string $extensionVersion, int $wireVersion): void
    {
        try {
            $this->isolated(function () use ($payload, $extensionVersion, $wireVersion): void {
                $limit = (float) ($this->settings['max_megabytes'] ?? 100) * 1048576;
                if ($this->cachedBytes() + strlen($payload) > $limit) {
                    $this->logFull();
                    return;
                }

                $this->write([
                    'id' => self::uuid(),
                    'w' => $wireVersion,
                    'v' => $extensionVersion,
                    't' => gmdate('Y-m-d\TH:i:s\Z'),
                ], $payload);
            });
        } catch (\Throwable $e) {
            if ($this->debug) {
                throw $e;
            }

            $this->log(sprintf('a trace could not be stored (%s).', self::reason($e)));
        }
    }

    /**
     * The header of a trace in a request, or null when the ingest could never read it.
     *
     * @param array<string, mixed> $trace
     */
    public static function header(array $trace): ?string
    {
        $header = json_encode(['id' => $trace['id'], 'w' => $trace['w'], 'v' => $trace['v'], 't' => $trace['t']]);

        return $header === false || strlen($header) > self::HEADER_BYTES ? null : $header;
    }

    /** What may be said about a failure: a database error, for one, quotes the whole trace. */
    public static function reason(\Throwable $e): string
    {
        return $e instanceof BufferException ? $e->getMessage() : get_class($e);
    }

    public function maxAgeSeconds(): int
    {
        return (int) ((float) ($this->settings['max_age_hours'] ?? 24) * 3600);
    }

    public function log(string $message): void
    {
        if ($this->logErrors) {
            error_log('Perfbase: ' . $message);
        }
    }

    /** Add up the size again, so that requests see what was just sent. */
    public function renewCachedBytes(): void
    {
        try {
            $this->remember($this->bytesKey(), $this->bytes(), 10);
        } catch (\Throwable $e) {
            // Remembering only saves time.
        }
    }

    /** Run the storing of a trace so that its failure stays its own. */
    protected function isolated(\Closure $store): void
    {
        $store();
    }

    /** What a trace adds to the body of a request, at most. */
    protected static function bytesInRequest(int $payloadBytes): int
    {
        return $payloadBytes + self::FRAME_BYTES;
    }

    private function cachedBytes(): int
    {
        $bytes = $this->recall($this->bytesKey());

        if ($bytes === null) {
            $bytes = $this->bytes();
            $this->remember($this->bytesKey(), $bytes, 10);
        }

        return $bytes;
    }

    protected function bytesKey(): string
    {
        return 'perfbase-buffer-bytes-' . ($this->settings['mode'] ?? '');
    }

    private function logFull(): void
    {
        if ($this->recall('perfbase-buffer-full') !== null) {
            return;
        }

        $this->remember('perfbase-buffer-full', 1, 3600);
        $this->log('the trace buffer is full, new traces are dropped. Is perfbase:sync running?');
    }

    /** A number remembered by the cache, the marker file or, failing both, this process. */
    private function recall(string $key): ?int
    {
        if ($this->cache !== null) {
            try {
                $value = $this->cache->get($key);

                return is_int($value) ? $value : null;
            } catch (\Throwable $e) {
                // The cache is down: this process's own memory.
            }
        } elseif ($this->markerDirectory !== null) {
            $parts = explode(' ', (string) @file_get_contents($this->markerDirectory . '/' . $key));

            return count($parts) === 2 && (int) $parts[1] > time() ? (int) $parts[0] : null;
        }

        $entry = self::$remembered[$this->localKey($key)] ?? null;

        return $entry !== null && $entry[1] > time() ? $entry[0] : null;
    }

    private function remember(string $key, int $value, int $seconds): void
    {
        $until = time() + $seconds;
        self::$remembered[$this->localKey($key)] = [$value, $until];

        try {
            if ($this->cache !== null) {
                $this->cache->set($key, $value, $seconds);
            } elseif ($this->markerDirectory !== null) {
                if (!is_dir($this->markerDirectory)) {
                    @mkdir($this->markerDirectory, 0700, true);
                }
                @file_put_contents($this->markerDirectory . '/' . $key, $value . ' ' . $until, LOCK_EX);
            }
        } catch (\Throwable $e) {
            // Remembering only saves time.
        }
    }

    private function localKey(string $key): string
    {
        return $key . '|' . $this->location();
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @param array{id: string, w: int, v: string, t: string} $header
     */
    abstract protected function write(array $header, string $payload): void;

    abstract public function count(): int;

    abstract public function bytes(): int;

    /** Where the traces wait, in words. */
    abstract public function location(): string;

    /** The payload of the trace that came last, left where it is. */
    abstract public function newest(): ?string;

    /**
     * Claim the oldest free traces for one request. Damaged ones are removed.
     *
     * @return array{traces: array<int, array<string, mixed>>, damaged: int}|null Null when nothing is free
     */
    abstract public function claim(string $token): ?array;

    /** Free again whatever is still claimed with this token. */
    abstract public function release(string $token): void;

    /** @param array<int, int|string> $keys */
    abstract public function delete(array $keys): void;

    /** Delete unclaimed traces older than the given time, return how many. */
    abstract public function expire(int $before): int;

    abstract public function clear(): int;
}
