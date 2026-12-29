<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Tests\Fixtures;

use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Http\HttpClientInterface;
use Perfbase\SDK\Perfbase;
use Perfbase\Yii3\Buffer\BufferFactory;
use Perfbase\Yii3\Support\PerfbaseClientProvider;
use Perfbase\Yii3\Support\PerfbaseErrorHandler;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Cache\ArrayCache;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * The container of an application that uses the package's config files.
 */
final class TestApp
{
    /**
     * @param array<string, mixed> $perfbase `params['perfbase']`
     * @param array<string, mixed> $entries Entries to add or replace; null removes one
     */
    public static function container(
        array $perfbase,
        array $entries,
        InMemoryExtension $extension,
        ?HttpClientInterface $sdkHttp,
        string $url
    ): SharedContainer {
        $params = ['perfbase' => $perfbase];
        $config = dirname(__DIR__, 2) . '/config/';
        $defined = array_merge(
            require $config . 'di.php',
            require $config . 'di-web.php',
            [
                PerfbaseClientProvider::class => static fn (SharedContainer $c): PerfbaseClientProvider => new BufferClientProvider(
                    $perfbase,
                    $c->get(PerfbaseErrorHandler::class),
                    $c->get(BufferFactory::class),
                    static fn (Config $sdk): Perfbase => new Perfbase($sdk, $extension, new ApiClient($sdk, $sdkHttp)),
                    $extension,
                    $url
                ),
            ],
            $entries
        );

        return new SharedContainer(array_filter($defined, static fn (mixed $entry): bool => $entry !== null));
    }

    /**
     * @param array{driver: string, dsn: string, user?: string, password?: string, prefix?: string} $db
     */
    public static function connection(array $db): ConnectionInterface
    {
        $namespace = 'Yiisoft\\Db\\' . ['sqlite' => 'Sqlite', 'mysql' => 'Mysql', 'pgsql' => 'Pgsql'][$db['driver']];
        $driver = $namespace . '\\Driver';
        $connection = $namespace . '\\Connection';

        $made = new $connection(
            $db['driver'] === 'sqlite'
                ? new $driver($db['dsn'])
                : new $driver($db['dsn'], $db['user'] ?? '', $db['password'] ?? ''),
            new SchemaCache(new ArrayCache())
        );
        $made->setTablePrefix($db['prefix'] ?? '');

        return $made;
    }

    public static function aliases(string $directory): Aliases
    {
        return new Aliases(['@runtime' => $directory . '/runtime', '@public' => $directory . '/public']);
    }
}
