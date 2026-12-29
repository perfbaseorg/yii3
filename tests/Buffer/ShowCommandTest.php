<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Tests\Buffer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Perfbase\Yii3\Command\ShowCommand;
use Perfbase\Yii3\EventSubscriber\ConsoleProfilerSubscriber;
use Perfbase\Yii3\Support\TraceText;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

require_once __DIR__ . '/BufferTestCase.php';

/**
 * `perfbase show`: what a trace holds, without sending it.
 */
class ShowCommandTest extends BufferTestCase
{
    private string $printed = '';

    /**
     * @param array<string, mixed> $perfbase
     */
    private function prepare(string $mode, array $perfbase = []): void
    {
        $this->boot(['mode' => $mode], $perfbase);
        if ($mode === 'database') {
            $this->createTable();
        }
    }

    /**
     * `yii perfbase:show` in a console application with the commands to run.
     *
     * @return array{int, string}
     */
    private function show(?string $run = null, bool $withDecoder = true): array
    {
        $GLOBALS['perfbase_test_no_decoder'] = !$withDecoder;
        require_once __DIR__ . '/../Fixtures/decode.php';

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($this->container()->get(ConsoleProfilerSubscriber::class));

        $import = new Command('orders:import');
        $import->addOption('limit', null, InputOption::VALUE_REQUIRED);
        $import->setCode(function (InputInterface $input, OutputInterface $output): int {
            $this->extension->record('import of ' . $input->getOption('limit'));
            $output->writeln('imported');

            return 3;
        });
        $failing = new Command('orders:fail');
        $failing->setCode(function (InputInterface $input, OutputInterface $output): int {
            $this->extension->record('failing');
            throw new \RuntimeException('made-up failure');
        });

        $application = new Application();
        $application->setDispatcher($dispatcher);
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $application->addCommands([$this->container()->get(ShowCommand::class), $import, $failing]);

        $output = new BufferedOutput();
        try {
            $status = $application->run(
                new ArrayInput(['command' => 'perfbase:show'] + ($run === null ? [] : ['--run' => $run])),
                $output
            );
        } finally {
            $this->printed = $output->fetch();
        }

        return [$status, $this->printed];
    }

    private function assertTheNextTraceIsSent(): void
    {
        $this->command('call of the next job');

        self::assertCount(1, $this->sdkHttp->bodies);
        self::assertStringContainsString('call of the next job', $this->sdkHttp->bodies[0]);
        self::assertStringNotContainsString('import of', $this->sdkHttp->bodies[0]);
    }

    #[DataProvider('modes')]
    public function testRunsACommandAndPrintsItsTraceUnsent(string $mode): void
    {
        $this->prepare($mode, ['sample_rate' => 0.0]);

        [$status, $text] = $this->show('orders:import --limit=5');

        self::assertSame(3, $status, 'The status of the command itself');
        self::assertStringContainsString("imported\n", $text);
        self::assertStringContainsString('calls: span:cli, import of 5', $text);
        self::assertStringContainsString('  action: orders:import', $text);
        self::assertSame(1, substr_count($text, '  action: '), 'One trace, and none of the show command');
        self::assertSame([], $this->sdkHttp->bodies, 'Nothing is sent');
        if ($mode !== 'sync') {
            self::assertSame(0, $this->buffer()->count(), 'Nothing is kept');
        }
        self::assertSame([], $this->extension->calls, 'Nothing is left for the next trace');
    }

    public function testACommandThatIsLeftOutIsNamedAsSuch(): void
    {
        $this->boot(['mode' => 'sync'], ['exclude' => ['console' => ['orders:*']]]);

        [$status, $text] = $this->show('orders:import');

        self::assertSame(1, $status);
        self::assertStringContainsString('Nothing was recorded', $text);
    }

    public function testACommandThatThrowsHasItsTracePrintedAndLeavesNothing(): void
    {
        $this->prepare('sync');

        try {
            $this->show('orders:fail');
            self::fail('The failure of the command is not swallowed');
        } catch (\RuntimeException $e) {
            self::assertSame('made-up failure', $e->getMessage());
        }

        self::assertStringContainsString('calls: span:cli, failing', $this->printed);
        self::assertStringContainsString('exception: RuntimeException', $this->printed);
        self::assertSame([], $this->sdkHttp->bodies);
        $this->assertTheNextTraceIsSent();
    }

    public function testTracesAreSentAgainAfterwards(): void
    {
        $this->prepare('sync');
        $this->show('orders:import');

        $this->assertTheNextTraceIsSent();
    }

    #[DataProvider('stores')]
    public function testPrintsTheNewestWaitingTraceAndLeavesIt(string $mode): void
    {
        $this->prepare($mode);
        self::assertStringContainsString('No trace is waiting', $this->show()[1]);

        $this->command('older call');
        // Files are ordered by the microsecond, rows by the second and then their id.
        usleep(2000);
        $this->command('newer call');

        [$status, $text] = $this->show();
        self::assertSame(0, $status);
        self::assertStringContainsString('newer call', $text);
        self::assertStringNotContainsString('older call', $text);
        self::assertSame(2, $this->buffer()->count());
        self::assertCount(2, $this->waiting(), 'Both are still free to be sent');
    }

    public function testNothingWaitsWhenTracesAreSentAtOnce(): void
    {
        $this->prepare('sync');

        [$status, $text] = $this->show();

        self::assertSame(1, $status);
        self::assertStringContainsString('--run=', $text);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnExtensionThatCannotDecodeIsNamed(): void
    {
        $this->prepare('file');

        [$status, $text] = $this->show('orders:import', false);

        self::assertSame(1, $status);
        self::assertStringContainsString('Update it', $text);
        self::assertStringNotContainsString('imported', $text);
    }

    public function testATraceOfTheInstalledExtensionReadsAsText(): void
    {
        if (!extension_loaded('perfbase') || !function_exists('perfbase_decode')) {
            self::markTestSkipped('Needs an extension that can decode');
        }

        perfbase_enable('real', 0);
        usleep(2000);
        perfbase_disable('real');
        $trace = perfbase_decode((string) perfbase_get_data());
        perfbase_reset();
        self::assertIsArray($trace);

        $text = '';
        foreach (TraceText::lines($trace) as $line) {
            $text .= $line . "\n";
        }
        self::assertStringContainsString('calls of "real":', $text);
        self::assertStringContainsString('usleep', $text);
    }

    public function testATraceReadsAsText(): void
    {
        $lines = [];
        foreach (TraceText::lines([
            'formatVersion' => 2,
            'attributes' => ['action' => "GET /\e[31mx", 'empty' => ''],
            'exceptions' => ['count' => 1, 'samples' => [['class' => 'A', 'handled' => false, 'line' => null]]],
            'histogram' => ['timeMs' => [0, 25]],
            'processes' => [],
            'spans' => ['http' => [
                ['name' => 'main', 'depth' => 0],
                [
                    'name' => 'PDO::query', 'depth' => 1, 'callCount' => 2, 'totalWallTime' => 1500,
                    'details' => ['query' => 'SELECT <info>?</info>'],
                    'numbers' => ['rows' => ['count' => 2, 'sum' => 7]],
                    'callSite' => ['file' => '/app/a.php', 'line' => 3],
                ],
            ]],
        ]) as $line) {
            $lines[] = $line;
        }

        self::assertSame([
            'formatVersion: 2',
            'attributes:',
            '  action: GET / [31mx',
            '  empty: ',
            'exceptions:',
            '  count: 1',
            '  samples:',
            '    0:',
            '      class: A',
            '      handled: no',
            '      line: none',
            'histogram:',
            '  timeMs: 0, 25',
            'processes:',
            '',
            'calls of "http":',
            '  main',
            '    PDO::query  2 x  1.500 ms',
            '        file: /app/a.php',
            '        line: 3',
            '        query: SELECT <info>?</info>',
            '        rows:',
            '          count: 2',
            '          sum: 7',
        ], $lines);
    }
}
