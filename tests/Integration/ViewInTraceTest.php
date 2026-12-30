<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Tests\Integration;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use Perfbase\Yii3\Middleware\PerfbaseHttpMiddleware;
use Perfbase\Yii3\Support\PerfbaseClientProvider;
use Perfbase\Yii3\Support\PerfbaseErrorHandler;
use Perfbase\Yii3\Tests\Fixtures\InMemoryExtension;
use Perfbase\Yii3\Tests\Fixtures\QueuedHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Aliases\Aliases;
use Yiisoft\DataResponse\DataResponse;
use Yiisoft\DataResponse\DataResponseFactory;
use Yiisoft\DataResponse\DataStream\DataStream;
use Yiisoft\DataResponse\Formatter\FormatterInterface;
use Yiisoft\DataResponse\Formatter\HtmlDataResponseFormatter;
use Yiisoft\DataResponse\Formatter\JsonDataResponseFormatter;
use Yiisoft\DataResponse\Formatter\JsonFormatter;
use Yiisoft\View\WebView;
use Yiisoft\Yii\View\Renderer\ViewRenderer;
use Yiisoft\Yii\View\Renderer\WebViewRenderer;

/**
 * Yii renders a view when something reads the response, which is after all
 * middleware. The trace has to hold it, and the response has to stay as it was.
 */
class ViewInTraceTest extends TestCase
{
    private InMemoryExtension $extension;
    private QueuedHttpClient $http;
    private int $rendered = 0;

    protected function setUp(): void
    {
        $this->extension = new InMemoryExtension();
        $this->http = new QueuedHttpClient();
    }

    /**
     * The responses of Yii that render late, each made from what the view does.
     *
     * @return array<string, array{\Closure(\Closure): ResponseInterface}>
     */
    public static function lateResponses(): array
    {
        return [
            'WebViewRenderer' => [static fn (\Closure $work): ResponseInterface => self::webView($work)],
            'ViewRenderer' => [static fn (\Closure $work): ResponseInterface => self::view($work)],
            'ViewRenderer with a formatter' => [
                static fn (\Closure $work): ResponseInterface => self::view($work)
                    ->withResponseFormatter(new HtmlDataResponseFormatter()),
            ],
            'DataStream' => [static fn (\Closure $work): ResponseInterface => self::dataStream($work)],
        ];
    }

    /**
     * @param \Closure(\Closure): ResponseInterface $make
     */
    #[DataProvider('lateResponses')]
    public function test_the_trace_holds_the_view(\Closure $make): void
    {
        $response = $this->process(fn (): ResponseInterface => $make($this->work())->withHeader('X-App', 'kept'));

        self::assertCount(1, $this->http->bodies);
        $trace = $this->trace(0);
        self::assertSame(['span:http', 'action', 'view'], $trace['calls']);
        self::assertSame('200', $trace['attributes']['http_status_code']);
        self::assertArrayNotHasKey('exception', $trace['attributes']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('kept', $response->getHeaderLine('X-App'));
        self::assertSame('<h1>Articles</h1>', trim((string) $response->getBody()));
        self::assertSame(1, $this->rendered, 'The view must not be rendered again when the response is sent.');
    }

    /**
     * @param \Closure(\Closure): ResponseInterface $make
     */
    #[DataProvider('lateResponses')]
    public function test_an_exception_in_the_view_reaches_the_application_and_ends_the_trace(\Closure $make): void
    {
        $error = new \DomainException('No article for jane@example.test');

        try {
            $this->process(fn (): ResponseInterface => $make(static fn () => throw $error));
            self::fail('The exception of the view must reach the application.');
        } catch (\DomainException $thrown) {
            self::assertSame($error, $thrown);
        }

        $attributes = $this->trace(0)['attributes'];
        self::assertSame(\DomainException::class, $attributes['exception']);
        self::assertArrayNotHasKey('http_status_code', $attributes, 'The page was not a success.');
        self::assertSame([], $this->extension->calls);

        // The next request of the same worker.
        $this->process(fn (): ResponseInterface => new Response(200));
        self::assertSame(['span:http', 'action'], $this->trace(1)['calls']);
        self::assertArrayNotHasKey('exception', $this->trace(1)['attributes']);
    }

    public function test_a_middleware_further_out_can_still_format_a_data_response(): void
    {
        $factory = new Psr17Factory();
        $response = $this->process(
            static fn (): ResponseInterface => (new DataResponseFactory($factory, $factory))->createResponse(['id' => 7])
        );

        self::assertInstanceOf(DataResponse::class, $response);
        self::assertSame(
            '{"id":7}',
            (string) $response->withResponseFormatter(new JsonDataResponseFormatter())->getBody()
        );
        self::assertSame('200', $this->trace(0)['attributes']['http_status_code']);
    }

    public function test_a_middleware_further_out_can_still_format_a_data_stream(): void
    {
        $response = $this->process(static fn (): ResponseInterface => new Response(200, [], new DataStream(['id' => 7])));

        $body = $response->getBody();
        self::assertInstanceOf(DataStream::class, $body);
        self::assertFalse($body->hasFormatter());
        $body->changeFormatter(new JsonFormatter());
        self::assertSame('{"id":7}', (string) $body);
        self::assertSame('200', $this->trace(0)['attributes']['http_status_code']);
    }

    public function test_other_bodies_are_left_alone(): void
    {
        // A download, or a stream that never ends.
        $stream = $this->createMock(StreamInterface::class);
        $stream->expects(self::never())->method(self::anything());

        $response = $this->process(static fn (): ResponseInterface => new Response(200, [], $stream));

        self::assertSame($stream, $response->getBody());
        self::assertCount(1, $this->http->bodies);
    }

    /**
     * @return array<int, array{int}>
     */
    public static function statusesWithoutBody(): array
    {
        return ['204' => [204], '304' => [304]];
    }

    #[DataProvider('statusesWithoutBody')]
    public function test_a_body_that_is_never_sent_is_not_rendered(int $status): void
    {
        $this->process(fn (): ResponseInterface => self::webView($this->work())->withStatus($status));

        self::assertSame(0, $this->rendered);
        self::assertSame((string) $status, $this->trace(0)['attributes']['http_status_code']);
    }

    public function test_a_request_that_is_not_recorded_renders_when_it_always_did(): void
    {
        $response = $this->process(fn (): ResponseInterface => self::webView($this->work()), ['enabled' => false]);

        self::assertSame(0, $this->rendered);
        self::assertSame('<h1>Articles</h1>', trim((string) $response->getBody()));
        self::assertSame([], $this->http->bodies);
    }

    private static function webView(\Closure $work): ResponseInterface
    {
        $factory = new Psr17Factory();
        $renderer = new WebViewRenderer($factory, $factory, new Aliases(), new WebView(), self::viewPath());

        return $renderer->render('page', ['work' => $work]);
    }

    private static function view(\Closure $work): DataResponse
    {
        $factory = new Psr17Factory();
        $renderer = new ViewRenderer(new DataResponseFactory($factory, $factory), new Aliases(), new WebView(), self::viewPath());

        return $renderer->render('page', ['work' => $work]);
    }

    private static function dataStream(\Closure $work): ResponseInterface
    {
        $formatter = new class implements FormatterInterface {
            public function formatData(mixed $data): string
            {
                if ($data instanceof \Closure) {
                    $data();
                }

                return '<h1>Articles</h1>';
            }

            public function formatResponse(ResponseInterface $response): ResponseInterface
            {
                return $response;
            }
        };

        return new Response(200, [], new DataStream($work, $formatter));
    }

    private static function viewPath(): string
    {
        return dirname(__DIR__) . '/Fixtures/views';
    }

    private function work(): \Closure
    {
        return function (): void {
            $this->rendered++;
            $this->extension->record('view');
        };
    }

    /**
     * @return array{calls: array<int, string>, attributes: array<string, string>}
     */
    private function trace(int $index): array
    {
        return json_decode($this->http->bodies[$index], true);
    }

    /**
     * @param \Closure(): ResponseInterface $action
     * @param array<string, mixed> $config
     */
    private function process(\Closure $action, array $config = []): ResponseInterface
    {
        $errorHandler = new PerfbaseErrorHandler(false, false);
        $middleware = new PerfbaseHttpMiddleware(
            $config + ['enabled' => true, 'sample_rate' => 1.0, 'profile_http_status_codes' => [200, 204, 304]],
            new PerfbaseClientProvider(
                ['api_key' => 'test-key', 'api_url' => 'https://receiver.perfbase.local'],
                $errorHandler,
                fn (Config $config): Perfbase => new Perfbase($config, $this->extension, new ApiClient($config, $this->http))
            ),
            $errorHandler
        );

        $handler = new class ($this->extension, $action) implements RequestHandlerInterface {
            public function __construct(private InMemoryExtension $extension, private \Closure $action)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->extension->record('action');

                return ($this->action)();
            }
        };

        return $middleware->process(new ServerRequest('GET', 'https://example.com/articles'), $handler);
    }
}
