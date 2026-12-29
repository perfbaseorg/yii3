<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Command;

use Perfbase\SDK\Exception\PerfbaseException;
use Perfbase\Yii3\Buffer\BufferException;
use Perfbase\Yii3\Support\PerfbaseClientProvider;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `yii perfbase:sync` sends the buffered traces to Perfbase. Never profiled.
 */
#[AsCommand(name: 'perfbase:sync', description: 'Send the buffered traces to Perfbase')]
class SyncCommand extends Command
{
    public function __construct(private PerfbaseClientProvider $clientProvider)
    {
        parent::__construct('perfbase:sync');
    }

    protected function configure(): void
    {
        $this->setDescription('Send the buffered traces to Perfbase')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what is waiting and send nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $buffer = $this->clientProvider->getBuffer();

            if ($buffer === null) {
                $output->writeln('Traces are sent at once (sending mode "sync"), nothing is buffered.');

                return Command::SUCCESS;
            }

            if ($input->getOption('dry-run')) {
                $output->writeln(sprintf(
                    '%d traces waiting (%d bytes) in %s.',
                    $buffer->count(),
                    $buffer->bytes(),
                    $buffer->location()
                ), OutputInterface::OUTPUT_RAW);

                return Command::SUCCESS;
            }

            $result = $this->clientProvider->createSender($buffer)->send();
        } catch (BufferException | PerfbaseException $e) {
            return $this->failed($output, $e->getMessage());
        } catch (\Throwable $e) {
            // The class only: a database error can quote a trace.
            return $this->failed($output, sprintf('sending failed (%s), the traces are kept.', get_class($e)));
        }

        $output->writeln(sprintf('Sent %d traces.', $result['sent']));

        // Already logged by the sender.
        if ($result['error'] !== null) {
            $output->writeln('Perfbase: ' . $result['error'], OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function failed(OutputInterface $output, string $message): int
    {
        error_log('Perfbase: ' . $message);
        $output->writeln('Perfbase: ' . $message, OutputInterface::OUTPUT_RAW);

        return Command::FAILURE;
    }
}
