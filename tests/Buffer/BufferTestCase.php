<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Tests\Buffer;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Perfbase\Yii3\Buffer\BufferFactory;
use Perfbase\Yii3\Buffer\DatabaseBuffer;
use Perfbase\Yii3\Buffer\TraceBuffer;
use Perfbase\Yii3\EventSubscriber\ConsoleProfilerSubscriber;
use Perfbase\Yii3\Middleware\PerfbaseHttpMiddleware;
use Perfbase\Yii3\Support\PerfbaseClientProvider;
use Perfbase\Yii3\Tests\Fixtures\InMemoryExtension;
use Perfbase\Yii3\Tests\Fixtures\QueuedHttpClient;
use Perfbase\Yii3\Tests\Fixtures\SharedContainer;
use Perfbase\Yii3\Tests\Fixtures\TestApp;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Cache\ArrayCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Injector\Injector;

/**
 * The package's own wiring with a buffer in a folder of its own.
 *
 * For MySQL and PostgreSQL set PERFBASE_TEST_MYSQL_HOST /
 * PERFBASE_TEST_PGSQL_HOST (database, user and password `perfbase`).
 */
abstract class BufferTestCase extends TestCase
{
    protected string $directory;
    protected string $ingest = '';
    protected int $port = 0;
    protected InMemoryExtension $extension;
    protected QueuedHttpClient $sdkHttp;
    protected ?SharedContainer $container = null;

    /** @var array<string, mixed> */
    protected array $perfbase = [];

    /** @var array<string, mixed> */
    private array $entries = [];

    /** @var array<int, resource> */
    protected array $processes = [];

    private string $errorLog = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/perfbase-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/runtime', 0700, true);
        $this->directory = (string) realpath($this->directory);

        $this->errorLog = (string) ini_get('error_log');
        ini_set('error_log', $this->directory . '/error.log');

        $this->extension = new InMemoryExtension();
        $this->sdkHttp = new QueuedHttpClient();
        $this->resetStatics();
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
        }
        $this->processes = [];
        $this->close();
        ini_set('error_log', $this->errorLog);
        self::remove($this->directory);
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return ['database' => ['database'], 'file' => ['file']];
    }

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return ['sync' => ['sync']] + self::stores();
    }

    /**
     * @param array<string, mixed>|null $sending The `sending` setting
     * @param array<string, mixed> $perfbase Other settings
     * @param array<string, mixed> $entries Container entries; null removes one
     */
    protected function boot(?array $sending, array $perfbase = [], array $entries = []): void
    {
        $this->close();
        $this->perfbase = $perfbase + [
            'enabled' => true,
            'sample_rate' => 1.0,
            'api_key' => 'test-key',
            'sending' => $sending,
        ];
        $directory = $this->directory;
        $this->entries = $entries + [
            ConnectionInterface::class => static fn (): ConnectionInterface => TestApp::connection(
                ['driver' => 'sqlite', 'dsn' => "sqlite:$directory/buffer.sqlite"]
            ),
            Aliases::class => TestApp::aliases($directory),
            CacheInterface::class => new ArrayCache(),
            // As in an application: migrations are built through it.
            Injector::class => static fn (SharedContainer $c): Injector => new Injector($c),
        ];
        $this->container = TestApp::container(
            $this->perfbase,
            $this->entries,
            $this->extension,
            $this->sdkHttp,
            'http://127.0.0.1:' . $this->port
        );
    }

    /**
     * Change the settings of the running application.
     *
     * @param array<string, mixed> $perfbase
     */
    protected function reconfigure(array $perfbase): void
    {
        $this->container = TestApp::container(
            $this->perfbase = $perfbase + $this->perfbase,
            [ConnectionInterface::class => $this->db()] + $this->entries,
            $this->extension,
            $this->sdkHttp,
            'http://127.0.0.1:' . $this->port
        );
    }

    /** Boot and create the table. */
    protected function bootMode(string $mode): void
    {
        $this->boot(['mode' => $mode]);
        if ($mode === 'database') {
            $this->createTable();
        }
    }

    protected function factory(): BufferFactory
    {
        return $this->container()->get(BufferFactory::class);
    }

    protected function createTable(): void
    {
        $buffer = $this->factory()->database();
        $db = $buffer->db();
        $db->createCommand('DROP TABLE IF EXISTS ' . $db->getQuoter()->quoteTableName($buffer->location()))->execute();
        foreach ($buffer->createTableSql() as $sql) {
            $db->createCommand($sql)->execute();
        }
    }

    protected function container(): SharedContainer
    {
        self::assertNotNull($this->container);

        return $this->container;
    }

    protected function db(): ConnectionInterface
    {
        return $this->container()->get(ConnectionInterface::class);
    }

    protected function provider(): PerfbaseClientProvider
    {
        return $this->container()->get(PerfbaseClientProvider::class);
    }

    protected function buffer(): TraceBuffer
    {
        $buffer = $this->factory()->make();
        self::assertNotNull($buffer);

        return $buffer;
    }

    /** One console command, run by Symfony's application with the subscriber. */
    protected function command(string $call, ?\Throwable $exception = null, string $name = 'test:index'): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($this->container()->get(ConsoleProfilerSubscriber::class));

        $command = new Command($name);
        $command->setCode(function () use ($call, $exception): int {
            $this->extension->record($call);
            if ($exception !== null) {
                throw $exception;
            }

            return 0;
        });

        $app = new Application();
        $app->setDispatcher($dispatcher);
        $app->setAutoExit(false);
        // What Perfbase throws with `debug` must reach the test.
        $app->setCatchExceptions(false);
        $app->addCommands([$command]);
        try {
            $app->run(new ArrayInput(['command' => $name]), new NullOutput());
        } catch (\Throwable $thrown) {
            if ($thrown !== $exception) {
                throw $thrown;
            }
        }
    }

    /** One web request through the middleware. */
    protected function request(string $call, int $status = 200): void
    {
        $handler = new class ($this->extension, $call, $status) implements RequestHandlerInterface {
            public function __construct(private InMemoryExtension $extension, private string $call, private int $status)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->extension->record($this->call);

                return new Response($this->status);
            }
        };

        $this->container()->get(PerfbaseHttpMiddleware::class)
            ->process(new ServerRequest('GET', 'https://example.com/site/index'), $handler);
    }

    /**
     * Everything waiting, oldest first, without keeping it claimed.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function waiting(): array
    {
        $buffer = $this->buffer();
        $traces = [];
        while (($batch = $buffer->claim('looking')) !== null) {
            $traces = array_merge($traces, $batch['traces']);
        }
        $buffer->release('looking');

        return $traces;
    }

    /** @return array<int, string> What the package logged */
    protected function logs(): array
    {
        return array_values(preg_grep('/Perfbase/', explode("\n", $this->allLogs())) ?: []);
    }

    protected function allLogs(): string
    {
        $file = $this->directory . '/error.log';

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    protected function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    protected function startIngest(): void
    {
        $this->ingest = $this->directory . '/ingest';
        if (!is_dir($this->ingest)) {
            mkdir($this->ingest, 0700, true);
        }
        $this->port = $this->freePort();

        $this->processes[] = $this->start(
            [PHP_BINARY, '-d', 'post_max_size=0', '-d', 'memory_limit=256M', '-S', "127.0.0.1:$this->port", __DIR__ . '/../Fixtures/ingest.php'],
            ['INGEST_DIR' => $this->ingest],
            'ingest'
        );
        $this->waitFor(function (): bool {
            $socket = @fsockopen('127.0.0.1', $this->port);

            return $socket !== false && fclose($socket);
        });
    }

    /** @param array<string, mixed> $script */
    protected function answer(array $script): void
    {
        file_put_contents($this->ingest . '/script', json_encode($script));
    }

    /**
     * @param array<int, string> $command
     * @param array<string, string> $environment
     * @return resource
     */
    protected function start(array $command, array $environment, string $name)
    {
        $output = ['file', $this->directory . "/$name.log", 'a'];
        $process = proc_open(
            array_values($command),
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
            null,
            $environment + getenv()
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start a process');
        }

        return $process;
    }

    /** @param resource $process */
    protected function finish($process): int
    {
        $code = -1;
        $this->waitFor(function () use ($process, &$code): bool {
            $status = proc_get_status($process);
            $code = $status['exitcode'];

            return !$status['running'];
        });

        return $code;
    }

    protected function waitFor(callable $condition): void
    {
        $until = microtime(true) + 90;
        while (!$condition()) {
            if (microtime(true) > $until) {
                $logs = '';
                foreach (glob($this->directory . '/*.log') ?: [] as $log) {
                    $logs .= file_get_contents($log);
                }
                self::fail('Timed out. ' . substr($logs, -2000));
            }
            usleep(20000);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @phpstan-impure
     */
    protected function requests(): array
    {
        clearstatcache();
        $requests = [];
        foreach (glob($this->ingest . '/request-*.json') ?: [] as $file) {
            $request = json_decode((string) file_get_contents($file), true);
            if (is_array($request)) {
                $requests[] = $request;
            }
        }

        return $requests;
    }

    /** @return array<int, string> */
    protected function files(): array
    {
        clearstatcache();

        return glob($this->directory . '/runtime/perfbase/*.trace*') ?: [];
    }

    protected function resetStatics(): void
    {
        (new \ReflectionProperty(TraceBuffer::class, 'remembered'))->setValue(null, []);
        (new \ReflectionProperty(BufferFactory::class, 'modeReported'))->setValue(null, false);
    }

    private function close(): void
    {
        if ($this->container !== null && $this->container->has(ConnectionInterface::class)) {
            try {
                $this->db()->close();
            } catch (\Throwable $e) {
                // A connection that was never usable.
            }
        }
        $this->container = null;
        $this->extension->reset();
    }

    private static function remove(string $path): void
    {
        if (is_dir($path)) {
            @chmod($path, 0700);
            foreach (array_diff((array) scandir($path), ['.', '..']) as $name) {
                self::remove($path . '/' . $name);
            }
            rmdir($path);
        } elseif (is_file($path)) {
            unlink($path);
        }
    }
}
