<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Tests\Buffer;

use PHPUnit\Framework\Attributes\DataProvider;
use Perfbase\Yii3\Buffer\FileBuffer;
use Perfbase\Yii3\Command\ClearCommand;
use Perfbase\Yii3\Command\SyncCommand;
use Perfbase\Yii3\Tests\Fixtures\BrokenCache;
use Perfbase\Yii3\Tests\Fixtures\ShortWriteBuffer;
use Perfbase\Yii3\Tests\Fixtures\TestApp;
use Psr\Log\AbstractLogger;
use Psr\SimpleCache\CacheInterface;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Db\Connection\ConnectionInterface;

require_once __DIR__ . '/BufferTestCase.php';

class BufferStoreTest extends BufferTestCase
{
    #[DataProvider('stores')]
    public function testFinishedTraceIsStoredAndNotSent(string $mode): void
    {
        $this->bootMode($mode);
        $this->command('firstCall');

        self::assertSame([], $this->sdkHttp->bodies);
        self::assertSame([], $this->extension->calls);

        $traces = $this->waiting();
        self::assertCount(1, $traces);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $traces[0]['id']);
        self::assertSame(1, $traces[0]['w']);
        self::assertSame('1.0.0', $traces[0]['v']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $traces[0]['t']);

        $data = json_decode($traces[0]['payload'], true);
        self::assertSame(['span:cli', 'firstCall'], $data['calls']);
        self::assertSame('0', $data['attributes']['feature_flags']);
        self::assertSame('test:index', $data['attributes']['action']);
        // A file also holds the header line.
        self::assertGreaterThanOrEqual(strlen($traces[0]['payload']), $this->buffer()->bytes());
    }

    #[DataProvider('stores')]
    public function testWebRequestIsStoredOnlyForTheProfiledStatuses(string $mode): void
    {
        $this->boot(['mode' => $mode]);
        if ($mode === 'database') {
            $this->createTable();
        }

        $this->request('found');
        $this->request('missing', 404);

        $traces = $this->waiting();
        self::assertCount(1, $traces);
        self::assertStringContainsString('found', $traces[0]['payload']);
        self::assertSame([], $this->extension->calls);
        self::assertSame([], $this->sdkHttp->bodies);
    }

    #[DataProvider('modes')]
    public function testSecondCommandHoldsNothingOfTheFirst(string $mode): void
    {
        $this->bootMode($mode);
        $this->command('firstCall', new \RuntimeException('boom'));
        $this->command('secondCall');

        $second = json_decode(
            $mode === 'sync' ? $this->sdkHttp->bodies[1] : $this->waiting()[1]['payload'],
            true
        );

        self::assertSame(['span:cli', 'secondCall'], $second['calls']);
        self::assertArrayNotHasKey('exception', $second['attributes']);
        self::assertSame([], $this->extension->calls);
    }

    #[DataProvider('modes')]
    public function testPersonalDataOfAnExceptionIsInNoTraceAndNoLog(string $mode): void
    {
        $this->bootMode($mode);

        $this->command('call', new \RuntimeException('No account for markerA1@example.test, token tok_markerB2abc'));

        $stored = $mode === 'sync' ? $this->sdkHttp->bodies[0] : $this->waiting()[0]['payload'];
        self::assertStringContainsString('RuntimeException', $stored);
        foreach ([$stored, $this->allLogs()] as $text) {
            self::assertStringNotContainsString('markerA1', $text);
            self::assertStringNotContainsString('markerB2', $text);
        }
    }

    public function testStorageThatFailsNeitherBreaksTheAppNorLogsTheTrace(): void
    {
        $this->boot(['mode' => 'database']); // no table

        $this->command('markerC3Call');

        self::assertCount(1, $this->logs(), implode("\n", $this->logs()));
        self::assertStringContainsString('trace could not be stored (PDOException)', $this->logs()[0]);
        self::assertStringNotContainsString('markerC3', $this->allLogs());
        self::assertStringNotContainsString(substr(base64_encode('{"calls":["markerC3Call"'), 0, 20), $this->allLogs());
        self::assertSame([], $this->extension->calls);
    }

    public function testQueryLogsHoldNoTrace(): void
    {
        $this->bootMode('database');
        $logger = new class () extends AbstractLogger {
            /** @var array<int, string> */
            public array $messages = [];

            /** @param array<mixed> $context */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
        $db = $this->db();
        self::assertTrue(method_exists($db, 'setLogger'));
        $db->setLogger($logger);
        $db->createCommand('SELECT 1')->queryScalar();

        $this->command('markerD4Call');

        self::assertSame(1, $this->buffer()->count());
        self::assertNotEmpty($logger->messages);
        self::assertStringNotContainsString(
            substr(base64_encode('{"calls":["span:cli","markerD4Call"'), 0, 30),
            implode('', $logger->messages) . $this->allLogs()
        );
    }

    public function testTraceIsStoredInsideAnOpenTransaction(): void
    {
        $this->bootMode('database');

        $transaction = $this->db()->beginTransaction();
        $this->command('call');
        self::assertNotNull($this->db()->getTransaction());
        $transaction->commit();

        self::assertSame(1, $this->buffer()->count());
    }

    public function testRolledBackTransactionTakesItsTraceWithIt(): void
    {
        $this->bootMode('database');

        $transaction = $this->db()->beginTransaction();
        $this->command('call');
        $transaction->rollBack();

        self::assertSame(0, $this->buffer()->count());
    }

    #[DataProvider('stores')]
    public function testFullBufferDropsTheTraceAndLogsOnce(string $mode): void
    {
        $this->boot(['mode' => $mode, 'max_megabytes' => 0.00001]);
        if ($mode === 'database') {
            $this->createTable();
        }

        $this->command('one');
        $this->command('two');

        self::assertSame(0, $this->buffer()->count());
        self::assertCount(1, $this->logs());
        self::assertStringContainsString('full', $this->logs()[0]);
    }

    #[DataProvider('stores')]
    public function testCacheThatIsDownDoesNotMatter(string $mode): void
    {
        $this->boot(['mode' => $mode], [], [CacheInterface::class => new BrokenCache()]);
        if ($mode === 'database') {
            $this->createTable();
        }

        $this->command('one');
        self::assertSame(1, $this->buffer()->count());
        self::assertSame([], $this->logs());
        $this->buffer()->renewCachedBytes();

        $this->reconfigure(['sending' => ['mode' => $mode, 'max_megabytes' => 0.00001]]);
        $this->command('two');
        self::assertSame(1, $this->buffer()->count());
        self::assertStringContainsString('full', implode('', $this->logs()));
    }

    public function testAnApplicationWithoutACacheRemembersTheSizeInRuntime(): void
    {
        $this->boot(['mode' => 'file'], [], [CacheInterface::class => null]);

        $this->command('one');

        self::assertSame(1, $this->buffer()->count());
        self::assertCount(1, glob($this->directory . '/runtime/perfbase-cache/perfbase-buffer-bytes-file-*') ?: []);
    }

    public function testAnApplicationWithoutRuntimeSendsAtOnceUnlessAPathIsGiven(): void
    {
        $this->boot(['mode' => 'file'], [], [Aliases::class => null]);

        $this->command('one');
        $this->command('two');

        self::assertCount(2, $this->sdkHttp->bodies);
        self::assertCount(1, $this->logs(), implode("\n", $this->logs()));
        self::assertStringContainsString('has no folder', $this->logs()[0]);

        $this->boot(['mode' => 'file', 'file' => ['path' => $this->directory . '/own']], [], [Aliases::class => null]);
        $this->command('three');
        self::assertSame(1, $this->buffer()->count());
        self::assertCount(2, $this->sdkHttp->bodies);
    }

    public function testAFolderInsideTheWebFolderIsRefused(): void
    {
        foreach (['@public/traces', $this->directory . '/runtime/../public/traces'] as $path) {
            $this->resetStatics();
            $this->boot(['mode' => 'file', 'file' => ['path' => $path]]);
            $this->command('one');

            self::assertNull($this->factory()->make(), $path);
        }
        self::assertCount(2, $this->sdkHttp->bodies);
        self::assertStringContainsString('inside the web folder', $this->logs()[0]);
        self::assertDirectoryDoesNotExist($this->directory . '/public/traces');
    }

    public function testFilesAreInRuntimeAndReadableByTheirOwnerOnly(): void
    {
        $this->boot(['mode' => 'file']);
        $this->command('one');

        $path = $this->directory . '/runtime/perfbase';
        clearstatcache();
        self::assertSame($path, $this->buffer()->location());
        self::assertSame(0700, fileperms($path) & 0777);
        self::assertCount(1, $this->files());
        self::assertSame(0600, fileperms($this->files()[0]) & 0777);
        self::assertSame([], glob($path . '/*.tmp'));
        self::assertSame("*\n", file_get_contents($path . '/.gitignore'));
    }

    public function testAPathOfTheDevelopersOwnMayBeAnAlias(): void
    {
        $this->boot(['mode' => 'file', 'file' => ['path' => '@runtime/elsewhere/']]);
        $this->command('one');

        self::assertCount(1, glob($this->directory . '/runtime/elsewhere/*.trace') ?: []);
    }

    public function testServersSharingACacheEachCountTheirOwnFolder(): void
    {
        $cache = new \Yiisoft\Cache\ArrayCache();
        $this->bootMode('file');
        $first = function (string $folder) use ($cache) : FileBuffer {
            return new FileBuffer(['mode' => 'file', 'directory' => $folder, 'max_megabytes' => 1], false, true, $cache);
        };
        $full = $first($this->directory . '/first');
        $full->store(str_repeat('x', 1000000), '1.0.0', 1);
        $full->renewCachedBytes();

        $other = $first($this->directory . '/second');
        $other->store(str_repeat('y', 100000), '1.0.0', 1);
        self::assertSame(1, $other->count(), 'The other folder must not fill this one.');

        // Servers usually have the same path, so the host name has to tell them apart.
        $elsewhere = function (string $folder) use ($cache) : FileBuffer {
            return new class (['mode' => 'file', 'directory' => $folder, 'max_megabytes' => 1], false, true, $cache) extends FileBuffer {
                protected function host(): string
                {
                    return 'another-server';
                }
            };
        };
        // This server counted its empty folder; then another one, at the same path, counts a full one.
        $full->clear();
        $full->renewCachedBytes();
        $full->store(str_repeat('x', 1000000), '1.0.0', 1);
        $elsewhere($this->directory . '/first')->renewCachedBytes();
        $full->store(str_repeat('z', 100000), '1.0.0', 1);
        self::assertSame(2, $full->count(), 'Another server must not fill this one.');
    }

    public function testDiskThatFillsUpLeavesNoPartOfATrace(): void
    {
        $this->boot(['mode' => 'file']);
        $buffer = new ShortWriteBuffer(['directory' => $this->directory . '/runtime/perfbase'] + $this->factory()->settings());

        $buffer->store('the payload', '1.0.0', 1);

        self::assertSame(0, $buffer->count());
        self::assertSame([], glob($this->directory . '/runtime/perfbase/*.tmp'));
        self::assertCount(1, $this->logs());
        // The package's own message reaches the log, not only its class.
        self::assertStringContainsString('Short write', implode('', $this->logs()));
    }

    /** Set PERFBASE_TEST_TINY_DIR to a folder on a very small file system. */
    public function testRealFullDisk(): void
    {
        $tiny = getenv('PERFBASE_TEST_TINY_DIR');
        if (!$tiny) {
            self::markTestSkipped('No small file system given.');
        }

        $this->boot(['mode' => 'file', 'file' => ['path' => $tiny . '/buffer']]);
        $this->buffer()->clear();
        for ($i = 0; $i < 40; $i++) {
            $this->command(str_repeat('x', 10000));
        }

        $stored = $this->buffer()->count();
        self::assertGreaterThan(0, $stored);
        self::assertLessThan(40, $stored);
        self::assertSame([], glob($tiny . '/buffer/*.tmp'));
        self::assertCount($stored, $this->waiting());
        self::assertNotEmpty($this->logs());
        $this->buffer()->clear();
    }

    public function testDebugRethrows(): void
    {
        $this->boot(['mode' => 'database'], ['debug' => true]); // no table

        $this->expectException(\PDOException::class);
        $this->command('one');
    }

    public function testSyncSendsAsBeforeAndTouchesNoStore(): void
    {
        $this->boot(['mode' => 'sync'], [], [
            ConnectionInterface::class => static fn () => throw new \LogicException('sync must not ask for the database'),
        ]);

        $this->command('firstCall');

        self::assertCount(1, $this->sdkHttp->bodies);
        self::assertNull($this->provider()->getBuffer());
        self::assertSame([], $this->logs());
        self::assertDirectoryDoesNotExist($this->directory . '/runtime/perfbase');
    }

    public function testUnknownModeIsReportedOnceAndSendsAtOnce(): void
    {
        $this->boot(['mode' => 'carrier-pigeon']);

        $this->command('firstCall');
        $this->command('secondCall');

        self::assertCount(2, $this->sdkHttp->bodies);
        self::assertCount(1, $this->logs(), implode("\n", $this->logs()));
        self::assertStringContainsString('unknown sending mode', $this->logs()[0]);
    }

    public function testSettingsWithoutTheNewOnesKeepWorking(): void
    {
        /** @var array<int, array<string, mixed>|null> $older */
        $older = [null, [], ['mode' => ''], ['mode' => null]];
        foreach ($older as $sending) {
            $this->boot($sending);
            self::assertSame('sync', $this->factory()->settings()['mode']);
            self::assertNull($this->provider()->getBuffer());
        }
        $this->command('call');
        self::assertCount(1, $this->sdkHttp->bodies);
        self::assertSame([], $this->logs());
    }

    public function testSettingsMayBePartialAndStrings(): void
    {
        $this->boot([
            'mode' => ' database ',
            'max_megabytes' => '5',
            'max_age_hours' => '0',
            'database' => ['table' => '', 'connection' => null],
        ]);

        self::assertSame([
            'mode' => 'database',
            'max_megabytes' => 5.0,
            'max_age_hours' => 24.0,
            'connection' => ConnectionInterface::class,
            'table' => '{{%perfbase_traces}}',
            'path' => '',
        ], $this->factory()->settings());
    }

    public function testConnectionTableAndPrefixCanBeChosen(): void
    {
        $other = TestApp::connection(
            ['driver' => 'sqlite', 'dsn' => 'sqlite:' . $this->directory . '/other.sqlite', 'prefix' => 'app_']
        );
        foreach (['{{%waiting}}' => 'app_waiting', 'plain' => 'plain', '' => 'app_perfbase_traces'] as $table => $expected) {
            $this->boot(['mode' => 'database', 'database' => ['connection' => 'traces', 'table' => $table]], [], ['traces' => $other]);
            $this->createTable();

            $this->command('call');

            self::assertSame($expected, $this->buffer()->location());
            self::assertSame(1, (int) $other->createCommand("SELECT COUNT(*) FROM $expected")->queryScalar());
        }
    }

    public function testWithoutAConnectionTheLogSaysSoAndTheAppRuns(): void
    {
        $this->boot(['mode' => 'database'], [], [ConnectionInterface::class => null]);

        $this->command('call');

        self::assertStringContainsString('trace could not be stored (The "database" sending mode needs', $this->logs()[0]);
    }

    #[DataProvider('stores')]
    public function testOwnCommandsAreNeverProfiled(string $mode): void
    {
        // No setting can include them.
        $this->boot(['mode' => $mode], ['include' => ['console' => ['*']], 'exclude' => ['console' => []]]);
        if ($mode === 'database') {
            $this->createTable();
        }

        $this->command('call', null, 'perfbase:sync');
        $this->command('call', null, 'perfbase:clear');

        self::assertSame(0, $this->buffer()->count());
        self::assertSame([], $this->sdkHttp->bodies);
        $this->command('call');
        self::assertSame(1, $this->buffer()->count());
    }

    public function testCommandsAreRegisteredThroughTheParams(): void
    {
        $params = require dirname(__DIR__, 2) . '/config/params.php';

        self::assertSame(
            [
                'perfbase:sync' => SyncCommand::class,
                'perfbase:clear' => ClearCommand::class,
                'perfbase:show' => \Perfbase\Yii3\Command\ShowCommand::class,
            ],
            $params['yiisoft/yii-console']['commands']
        );
        self::assertSame('sync', $params['perfbase']['sending']['mode']);
    }
}
