<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Tests\Integration;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\SubmitResult;
use Perfbase\Yii3\EventSubscriber\ConsoleProfilerSubscriber;
use Perfbase\Yii3\Middleware\PerfbaseHttpMiddleware;
use Perfbase\Yii3\Support\PerfbaseClientProvider;
use Perfbase\Yii3\Support\PerfbaseErrorHandler;
use Perfbase\Yii3\Tests\Fixtures\InMemoryExtension;
use Perfbase\Yii3\Tests\Fixtures\QueuedHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Uses the real SDK client, so only reset() empties the trace.
 */
class TraceIsolationTest extends TestCase
{
    private InMemoryExtension $extension;

    protected function setUp(): void
    {
        $this->extension = new InMemoryExtension();
    }

    /**
     * @return array<string, array{SubmitResult|\Throwable}>
     */
    public static function failedUploads(): array
    {
        return [
            'refused' => [SubmitResult::retryableFailure(429, 'rate limited')],
            'throws' => [new \RuntimeException('network down')],
        ];
    }

    #[DataProvider('failedUploads')]
    public function test_trace_after_a_failed_upload_holds_only_its_own_data(SubmitResult|\Throwable $failure): void
    {
        $http = new QueuedHttpClient([$failure]);
        $middleware = $this->middleware($http);

        $middleware->process(
            (new ServerRequest('GET', 'https://example.com/first'))->withAttribute('userId', 'first-user'),
            $this->handler('firstCall')
        );
        self::assertSame([], $this->extension->calls);
        self::assertSame([], $this->extension->attributes);

        $middleware->process(new ServerRequest('GET', 'https://example.com/second'), $this->handler('secondCall'));

        self::assertCount(2, $http->bodies);
        $second = json_decode($http->bodies[1], true);
        self::assertSame(['span:http', 'secondCall'], $second['calls']);
        self::assertSame('GET /second', $second['attributes']['action']);
        self::assertArrayNotHasKey('user_id', $second['attributes']);
    }

    public function test_exception_attribute_is_the_class_name_without_the_message(): void
    {
        $http = new QueuedHttpClient();
        $error = new \DomainException('No account for markerA1@example.test, token tok_markerB2abc');

        try {
            $this->middleware($http)->process(
                new ServerRequest('GET', 'https://example.com/fail'),
                $this->handler('call', static fn () => throw $error)
            );
            self::fail('The application exception must be rethrown.');
        } catch (\DomainException $thrown) {
            self::assertSame($error, $thrown);
        }

        self::assertStringNotContainsString('markerA1', $http->bodies[0]);
        self::assertStringNotContainsString('markerB2', $http->bodies[0]);
        self::assertSame(\DomainException::class, json_decode($http->bodies[0], true)['attributes']['exception']);
    }

    public function test_console_error_attribute_is_the_class_name_without_the_message(): void
    {
        $http = new QueuedHttpClient();
        $subscriber = $this->subscriber($http);
        $command = new Command('app:sync');
        $input = new ArrayInput([]);
        $output = new BufferedOutput();

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $subscriber->onError(new ConsoleErrorEvent($input, $output, new \RuntimeException('markerA1@example.test'), $command));
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, 1));

        self::assertStringNotContainsString('markerA1', $http->bodies[0]);
        self::assertSame(\RuntimeException::class, json_decode($http->bodies[0], true)['attributes']['exception']);
    }

    public function test_trace_is_cleared_when_setting_an_attribute_throws(): void
    {
        $this->extension->setAttributeException = new \RuntimeException('attribute refused');

        // Held like in a long-running worker: a destroyed SDK client would reset.
        $middleware = $this->middleware(new QueuedHttpClient());
        $middleware->process(new ServerRequest('GET', 'https://example.com/first'), $this->handler('firstCall'));

        self::assertSame([], $this->extension->calls);
        self::assertSame([], $this->extension->attributes);
    }

    public function test_trace_is_cleared_when_starting_the_profile_fails(): void
    {
        $http = new QueuedHttpClient();
        $identity = new class {
            public function getId(): string
            {
                throw new \RuntimeException('identity unavailable');
            }
        };

        $middleware = $this->middleware($http);
        $middleware->process(
            (new ServerRequest('GET', 'https://example.com/first'))->withAttribute('identity', $identity),
            $this->handler('firstCall')
        );
        self::assertSame([], $this->extension->calls, 'No span may stay open for the failed start.');

        $middleware->process(new ServerRequest('GET', 'https://example.com/second'), $this->handler('secondCall'));
        self::assertCount(1, $http->bodies);
        self::assertSame(['span:http', 'secondCall'], json_decode($http->bodies[0], true)['calls']);
    }

    public function test_command_run_inside_a_request_leaves_the_request_trace_alone(): void
    {
        $http = new QueuedHttpClient();
        $provider = $this->provider($http);
        $subscriber = $this->subscriber($http, $provider);

        $this->middleware($http, $provider)->process(
            new ServerRequest('GET', 'https://example.com/outer'),
            $this->handler('before', function () use ($subscriber): void {
                $this->runCommand($subscriber, 'app:inner', new ArrayInput([]));
                $this->extension->record('after');
            })
        );

        self::assertCount(1, $http->bodies);
        $trace = json_decode($http->bodies[0], true);
        self::assertSame(['span:http', 'before', 'innerCall', 'after'], $trace['calls']);
        self::assertSame('GET /outer', $trace['attributes']['action']);
        self::assertSame([], $this->extension->calls);
    }

    public function test_nested_command_sharing_the_input_leaves_the_outer_trace_alone(): void
    {
        $http = new QueuedHttpClient();
        $subscriber = $this->subscriber($http);
        $input = new ArrayInput([]);

        $this->runCommand($subscriber, 'app:outer', $input, function () use ($subscriber, $input): void {
            $this->runCommand($subscriber, 'app:inner', $input);
        });

        self::assertCount(1, $http->bodies);
        self::assertSame('app:outer', json_decode($http->bodies[0], true)['attributes']['action']);
        self::assertSame([], $this->extension->calls);

        // The client is free again for the next command.
        $this->runCommand($subscriber, 'app:next', $input);
        self::assertCount(2, $http->bodies);
    }

    private function runCommand(ConsoleProfilerSubscriber $subscriber, string $name, ArrayInput $input, ?\Closure $body = null): void
    {
        $command = new Command($name);
        $output = new BufferedOutput();

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $this->extension->record('innerCall');
        if ($body !== null) {
            $body();
        }
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, 0));
    }

    private function handler(string $call, ?\Closure $then = null): RequestHandlerInterface
    {
        return new class ($this->extension, $call, $then) implements RequestHandlerInterface {
            public function __construct(
                private InMemoryExtension $extension,
                private string $call,
                private ?\Closure $then
            ) {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->extension->record($this->call);
                if ($this->then !== null) {
                    ($this->then)();
                }

                return new Response(200);
            }
        };
    }

    private function provider(QueuedHttpClient $http): PerfbaseClientProvider
    {
        return new PerfbaseClientProvider(
            ['api_key' => 'test-key', 'api_url' => 'https://receiver.perfbase.local'],
            new PerfbaseErrorHandler(false, false),
            fn (Config $config): Perfbase => new Perfbase($config, $this->extension, new ApiClient($config, $http))
        );
    }

    private function middleware(QueuedHttpClient $http, ?PerfbaseClientProvider $provider = null): PerfbaseHttpMiddleware
    {
        return new PerfbaseHttpMiddleware(
            ['enabled' => true, 'sample_rate' => 1.0],
            $provider ?? $this->provider($http),
            new PerfbaseErrorHandler(false, false)
        );
    }

    private function subscriber(QueuedHttpClient $http, ?PerfbaseClientProvider $provider = null): ConsoleProfilerSubscriber
    {
        return new ConsoleProfilerSubscriber(
            ['enabled' => true, 'sample_rate' => 1.0],
            'test',
            '1.2.3',
            $provider ?? $this->provider($http),
            new PerfbaseErrorHandler(false, false)
        );
    }
}
