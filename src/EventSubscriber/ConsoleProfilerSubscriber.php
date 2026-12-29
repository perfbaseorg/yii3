<?php

declare(strict_types=1);

namespace Perfbase\Yii3\EventSubscriber;

use Perfbase\Yii3\Command\ClearCommand;
use Perfbase\Yii3\Command\ShowCommand;
use Perfbase\Yii3\Command\SyncCommand;
use Perfbase\Yii3\Lifecycle\ConsoleCommandLifecycle;
use Perfbase\Yii3\Support\PerfbaseClientProvider;
use Perfbase\Yii3\Support\PerfbaseErrorHandler;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class ConsoleProfilerSubscriber implements EventSubscriberInterface
{
    /**
     * A stack per input: a command can run another one with the same input.
     *
     * @var array<int, non-empty-list<ConsoleCommandLifecycle>>
     */
    private array $lifecycles = [];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private array $config,
        private string $environment,
        private string $appVersion,
        private PerfbaseClientProvider $clientProvider,
        private PerfbaseErrorHandler $errorHandler
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => 'onCommand',
            ConsoleEvents::ERROR => 'onError',
            ConsoleEvents::TERMINATE => 'onTerminate',
        ];
    }

    public function onCommand(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();
        // Sending would make a new trace each time: no setting can include it.
        if ($command === null || $this->isOwn($command)) {
            return;
        }

        try {
            $lifecycle = new ConsoleCommandLifecycle(
                $command->getName() ?? 'unknown',
                $this->clientProvider,
                $this->errorHandler,
                $this->config,
                $this->environment,
                $this->appVersion
            );

            $key = spl_object_id($event->getInput());
            $this->lifecycles[$key][] = $lifecycle;
            $lifecycle->startProfiling();
        } catch (\Throwable $throwable) {
            $this->errorHandler->handle($throwable, 'console_command');
        }
    }

    public function onError(ConsoleErrorEvent $event): void
    {
        $command = $event->getCommand();
        if ($command !== null && $this->isOwn($command)) {
            return;
        }

        try {
            $lifecycle = $this->getLifecycle($event->getInput());
            if ($lifecycle === null) {
                return;
            }

            $lifecycle->setException($event->getError());
        } catch (\Throwable $throwable) {
            $this->errorHandler->handle($throwable, 'console_error');
        }
    }

    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        // Nothing was started for it; the stack belongs to a command around it.
        $command = $event->getCommand();
        if ($command !== null && $this->isOwn($command)) {
            return;
        }

        $key = spl_object_id($event->getInput());

        $stack = $this->lifecycles[$key] ?? [];
        $lifecycle = array_pop($stack);
        if ($stack === []) {
            unset($this->lifecycles[$key]);
        } else {
            $this->lifecycles[$key] = $stack;
        }

        try {
            if ($lifecycle === null) {
                return;
            }

            $lifecycle->setExitCode($event->getExitCode());
            $lifecycle->stopProfiling();
        } catch (\Throwable $throwable) {
            $this->errorHandler->handle($throwable, 'console_terminate');
        }
    }

    private function isOwn(Command $command): bool
    {
        if ($command instanceof LazyCommand) {
            // The name first: resolving an application's own command could fail.
            if (!in_array($command->getName(), ['perfbase:sync', 'perfbase:clear', 'perfbase:show'], true)) {
                return false;
            }
            $command = $command->getCommand();
        }

        return $command instanceof SyncCommand || $command instanceof ClearCommand || $command instanceof ShowCommand;
    }

    private function getLifecycle(InputInterface $input): ?ConsoleCommandLifecycle
    {
        $stack = $this->lifecycles[spl_object_id($input)] ?? [];

        return $stack === [] ? null : $stack[count($stack) - 1];
    }
}
