<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Command;

use Perfbase\Yii3\Buffer\BufferException;
use Perfbase\Yii3\Profiling\AbstractProfiler;
use Perfbase\Yii3\Support\PerfbaseClientProvider;
use Perfbase\Yii3\Support\TraceText;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `yii perfbase:show` prints what a trace holds and sends nothing. Never profiled.
 */
#[AsCommand(name: 'perfbase:show', description: 'Print what a trace holds, without sending it')]
class ShowCommand extends Command
{
    public function __construct(private PerfbaseClientProvider $clientProvider)
    {
        parent::__construct('perfbase:show');
    }

    protected function configure(): void
    {
        $this->setDescription('Print what a trace holds, without sending it')
            ->addOption('run', null, InputOption::VALUE_REQUIRED, 'Run this command, print its trace and send nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!function_exists('perfbase_decode')) {
            return $this->refused($output, 'The installed Perfbase extension cannot print traces. Update it, then try again.');
        }

        $run = $input->getOption('run');
        $status = Command::SUCCESS;
        $failure = null;

        if (is_string($run) && $run !== '') {
            $traces = AbstractProfiler::capture(function () use ($run, $input, $output, &$status, &$failure): void {
                $inner = new StringInput($run);
                $inner->setInteractive($input->isInteractive());
                try {
                    // doRun() raises the console events, so the run is profiled as usual.
                    $status = $this->getApplication()?->doRun($inner, $output) ?? Command::FAILURE;
                } catch (\Throwable $e) {
                    // Its trace is printed first.
                    $failure = $e;
                }
            });
            if ($traces === [] && $failure === null) {
                return $this->refused($output, 'Nothing was recorded. See "enabled", "include" and "exclude" in the perfbase params.');
            }
        } else {
            try {
                $buffer = $this->clientProvider->getBuffer();
                if ($buffer === null) {
                    return $this->refused($output, 'Traces are sent at once, so none is waiting. Name a command: yii perfbase:show --run="..."');
                }
                $newest = $buffer->newest();
            } catch (BufferException $e) {
                return $this->refused($output, 'Perfbase: ' . $e->getMessage());
            } catch (\Throwable $e) {
                return $this->refused($output, sprintf('Perfbase: reading failed (%s).', get_class($e)));
            }
            if ($newest === null) {
                $output->writeln('No trace is waiting.');

                return Command::SUCCESS;
            }
            $traces = [$newest];
        }

        foreach ($traces as $payload) {
            /** @var array<string, mixed>|false $trace */
            $trace = perfbase_decode($payload);
            if ($trace === false) {
                return $this->refused($output, 'The trace is damaged.');
            }
            foreach (TraceText::lines($trace) as $line) {
                // Raw: a trace may hold what looks like a colour tag.
                $output->writeln($line, OutputInterface::OUTPUT_RAW);
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

        return $status;
    }

    private function refused(OutputInterface $output, string $message): int
    {
        $output->writeln($message, OutputInterface::OUTPUT_RAW);

        return Command::FAILURE;
    }
}
