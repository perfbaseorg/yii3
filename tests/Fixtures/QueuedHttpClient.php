<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Tests\Fixtures;

use Perfbase\SDK\Http\HttpClientInterface;
use Perfbase\SDK\SubmitResult;

class QueuedHttpClient implements HttpClientInterface
{
    /** @var array<int, string> */
    public array $bodies = [];

    /** @param array<int, SubmitResult|\Throwable> $responses */
    public function __construct(private array $responses = [])
    {
    }

    public function post(string $uri, array $options = []): SubmitResult
    {
        $this->bodies[] = (string) $options['body'];
        $response = array_shift($this->responses) ?? SubmitResult::success(202);

        if ($response instanceof \Throwable) {
            throw $response;
        }

        return $response;
    }
}
