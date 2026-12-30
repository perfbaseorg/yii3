<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Middleware;

use Perfbase\Yii3\Lifecycle\HttpRequestLifecycle;
use Perfbase\Yii3\Support\PerfbaseClientProvider;
use Perfbase\Yii3\Support\PerfbaseErrorHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\DataResponse\DataResponse;
use Yiisoft\DataResponse\DataStream\DataStream;

class PerfbaseHttpMiddleware implements MiddlewareInterface
{
    /** Yii's runner removes the body of these without reading it. */
    private const STATUSES_WITHOUT_BODY = [100, 101, 102, 204, 205, 304];

    /**
     * @param array<string, mixed> $config
     * @param object|null $currentRoute `Yiisoft\Router\CurrentRoute` when yiisoft/router is installed.
     *                                  The router fills it while the inner handler runs, so the matched
     *                                  pattern is read after the handler returns.
     */
    public function __construct(
        private array $config,
        private PerfbaseClientProvider $clientProvider,
        private PerfbaseErrorHandler $errorHandler,
        private string $environment = 'production',
        private string $appVersion = '',
        private ?object $currentRoute = null
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $lifecycle = new HttpRequestLifecycle(
            $request,
            $this->resolveRouteTemplate($request),
            $this->resolveRouteName($request),
            $this->resolveController($request),
            $this->clientProvider,
            $this->errorHandler,
            $this->config,
            $this->environment,
            $this->appVersion
        );

        $lifecycle->startProfiling();

        try {
            $response = $handler->handle($request);
            if ($lifecycle->hasStarted()) {
                $this->renderView($response);
            }
            // After the view: a page whose view fails has no status code yet.
            $lifecycle->setResponseStatusCode($response->getStatusCode());

            return $response;
        } catch (\Throwable $throwable) {
            $lifecycle->setException($throwable);
            throw $throwable;
        } finally {
            $this->applyMatchedRoute($lifecycle);
            $lifecycle->stopProfiling();
        }
    }

    /**
     * Yii renders a view when something reads the response, by default after
     * all middleware. Asked for here, it is part of the trace. Yii keeps what
     * was rendered and sends it later; an exception goes to the application,
     * as it would from there.
     *
     * Only the bodies Yii makes late are touched: a download or a stream is
     * not read.
     */
    private function renderView(ResponseInterface $response): void
    {
        if (in_array($response->getStatusCode(), self::STATUSES_WITHOUT_BODY, true)) {
            return;
        }

        if ($response instanceof DataResponse && !$response->hasResponseFormatter()) {
            // A middleware further out adds the formatter. Until then only the
            // data can be asked for, which is where a view renders.
            $response->getData();

            return;
        }

        $body = $response->getBody();
        if ($body instanceof DataStream && $body->hasFormatter()) {
            $body->getSize();
        }
    }

    private function applyMatchedRoute(HttpRequestLifecycle $lifecycle): void
    {
        if ($this->currentRoute === null || !method_exists($this->currentRoute, 'getPattern')) {
            return;
        }

        try {
            $pattern = $this->currentRoute->getPattern();
            if (is_string($pattern) && $pattern !== '') {
                $lifecycle->setRouteTemplate($pattern);
            }
        } catch (\Throwable $throwable) {
            try {
                $this->errorHandler->handle($throwable, 'http_route');
            } catch (\Throwable) {
                // Never replace the application's response or exception.
            }
        }
    }

    private function resolveRouteTemplate(ServerRequestInterface $request): ?string
    {
        foreach (['routePattern', 'route', '_route'] as $attribute) {
            $value = $request->getAttribute($attribute);
            if (is_string($value) && $value !== '') {
                return str_starts_with($value, '/') ? $value : '/' . ltrim($value, '/');
            }
        }

        return null;
    }

    private function resolveRouteName(ServerRequestInterface $request): ?string
    {
        foreach (['routeName', 'route_name'] as $attribute) {
            $value = $request->getAttribute($attribute);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function resolveController(ServerRequestInterface $request): ?string
    {
        foreach (['controller', 'action'] as $attribute) {
            $value = $request->getAttribute($attribute);
            if (is_string($value) && $value !== '') {
                return $value;
            }

            if (is_object($value)) {
                return get_class($value);
            }
        }

        return null;
    }
}
