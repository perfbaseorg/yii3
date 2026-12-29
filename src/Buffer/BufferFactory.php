<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Buffer;

use Perfbase\Yii3\Support\ConfigValue;
use Perfbase\Yii3\Support\PerfbaseErrorHandler;
use Psr\Container\ContainerInterface;
use Psr\SimpleCache\CacheInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Makes the store of the configured sending mode, from whatever the
 * application's container offers: a yiisoft/db connection, `@runtime` from
 * yiisoft/aliases and a PSR-16 cache are all optional.
 */
class BufferFactory
{
    private const CONNECTION = 'Yiisoft\\Db\\Connection\\ConnectionInterface';
    private const ALIASES = 'Yiisoft\\Aliases\\Aliases';
    private const CACHE = 'Psr\\SimpleCache\\CacheInterface';

    private static bool $modeReported = false;

    private bool $debug;
    private bool $logErrors;

    /**
     * @param array<string, mixed> $config `params['perfbase']`
     */
    public function __construct(
        private array $config,
        private PerfbaseErrorHandler $errorHandler,
        private ContainerInterface $container
    ) {
        $this->debug = ConfigValue::bool($config['debug'] ?? null, false);
        $this->logErrors = ConfigValue::bool($config['log_errors'] ?? null, true);
    }

    /**
     * The `sending` settings with every key present.
     *
     * @return array{mode: string, max_megabytes: float, max_age_hours: float, connection: string, table: string, path: string}
     */
    public function settings(): array
    {
        $sending = $this->config['sending'] ?? null;
        $given = is_array($sending) ? $sending : [];
        $database = is_array($given['database'] ?? null) ? $given['database'] : [];
        $file = is_array($given['file'] ?? null) ? $given['file'] : [];

        $number = static function ($value, int $default): float {
            return is_numeric($value) && $value > 0 ? (float) $value : (float) $default;
        };

        return [
            'mode' => $sending === null || is_array($sending)
                ? (ConfigValue::stringOrNull($given['mode'] ?? null) ?? 'sync')
                : 'invalid',
            'max_megabytes' => $number($given['max_megabytes'] ?? null, 100),
            'max_age_hours' => $number($given['max_age_hours'] ?? null, 24),
            'connection' => ConfigValue::stringOrNull($database['connection'] ?? null) ?? self::CONNECTION,
            'table' => ConfigValue::stringOrNull($database['table'] ?? null) ?? DatabaseBuffer::TABLE,
            'path' => ConfigValue::stringOrNull($file['path'] ?? null) ?? '',
        ];
    }

    /**
     * The store of the configured mode, or null when traces are sent at once.
     */
    public function make(): ?TraceBuffer
    {
        $settings = $this->settings();

        switch ($settings['mode']) {
            case 'sync':
                return null;
            case 'database':
                return $this->database();
            case 'file':
                return $this->file($settings);
            default:
                $this->report('unknown sending mode, using sync. Use sync, database or file.');

                return null;
        }
    }

    /** The database store, whatever the mode: the migration needs it too. */
    public function database(): DatabaseBuffer
    {
        $settings = $this->settings();

        return new DatabaseBuffer(
            $settings,
            function () use ($settings): ConnectionInterface {
                $db = $this->container->has($settings['connection'])
                    ? $this->container->get($settings['connection'])
                    : null;

                if (!$db instanceof ConnectionInterface) {
                    throw new BufferException(
                        'The "database" sending mode needs yiisoft/db and a connection in the container'
                    );
                }

                return $db;
            },
            $this->debug,
            $this->logErrors,
            $this->cache(),
            $this->alias('@runtime/perfbase-cache')
        );
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function file(array $settings): ?FileBuffer
    {
        $path = (string) $settings['path'];
        $directory = $path === '' ? $this->alias('@runtime/perfbase') : $this->resolve($path);

        if ($directory === null) {
            $this->report(
                'the "file" sending mode has no folder, using sync. Set sending.file.path, outside the web folder.'
            );

            return null;
        }

        $public = $this->alias('@public');
        if ($public !== null && $this->isInside($directory, $public)) {
            $this->report('the trace folder is inside the web folder, using sync. Choose another sending.file.path.');

            return null;
        }

        return new FileBuffer(
            ['directory' => rtrim($directory, '/')] + $settings,
            $this->debug,
            $this->logErrors,
            $this->cache(),
            $this->alias('@runtime/perfbase-cache')
        );
    }

    /** A configured path: a plain one, or one that starts with an alias. */
    private function resolve(string $path): ?string
    {
        return strpos($path, '@') === 0 ? $this->alias($path) : $path;
    }

    /** The path of an alias, or null when the application does not define it. */
    private function alias(string $alias): ?string
    {
        if (!$this->container->has(self::ALIASES)) {
            return null;
        }

        try {
            $aliases = $this->container->get(self::ALIASES);

            return is_object($aliases) && method_exists($aliases, 'get') ? (string) $aliases->get($alias) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function isInside(string $path, string $directory): bool
    {
        return strpos(self::normalize($path) . '/', self::normalize($directory) . '/') === 0;
    }

    /** `.`, `..` and links resolved, also for a path that does not exist yet. */
    private static function normalize(string $path): string
    {
        $parts = [];
        foreach (explode('/', strpos($path, '/') === 0 ? $path : getcwd() . '/' . $path) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
                $real = realpath('/' . implode('/', $parts));
                if ($real !== false) {
                    $parts = array_values(array_filter(explode('/', $real), static function (string $segment): bool {
                    return $segment !== '';
                }));
                }
            }
        }

        return '/' . implode('/', $parts);
    }

    private function cache(): ?CacheInterface
    {
        try {
            $cache = $this->container->has(self::CACHE) ? $this->container->get(self::CACHE) : null;
        } catch (\Throwable $e) {
            return null;
        }

        return $cache instanceof CacheInterface ? $cache : null;
    }

    /** A wrong setting is reported once per process, and never stops the application. */
    private function report(string $message): void
    {
        if (!self::$modeReported) {
            self::$modeReported = true;
            $this->errorHandler->handle(new BufferException($message), 'sending');
        }
    }
}
