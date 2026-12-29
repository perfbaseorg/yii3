<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Command;

use Perfbase\Yii3\Buffer\BufferException;
use Perfbase\Yii3\Support\PerfbaseClientProvider;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * `yii perfbase:clear` deletes the buffered traces without sending them.
 */
#[AsCommand(name: 'perfbase:clear', description: 'Delete the buffered traces without sending them')]
class ClearCommand extends Command
{
    public function __construct(private PerfbaseClientProvider $clientProvider)
    {
        parent::__construct('perfbase:clear');
    }

    protected function configure(): void
    {
        $this->setDescription('Delete the buffered traces without sending them')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Do not ask first');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $buffer = $this->clientProvider->getBuffer();

            if ($buffer === null) {
                $output->writeln('Traces are sent at once (sending mode "sync"), nothing is buffered.');

                return Command::SUCCESS;
            }

            $waiting = $buffer->count();

            // Without a terminal the question is answered with no.
            if (
                $waiting === 0
                || (!$input->getOption('force')
                    && !(new SymfonyStyle($input, $output))->confirm("Delete $waiting waiting traces unsent?", false))
            ) {
                $output->writeln('Nothing was deleted.');

                return Command::SUCCESS;
            }

            $output->writeln(sprintf('Deleted %d traces.', $buffer->clear()));
            $buffer->renewCachedBytes();
        } catch (BufferException $e) {
            $output->writeln('Perfbase: ' . $e->getMessage(), OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        } catch (\Throwable $e) {
            $output->writeln(sprintf('Perfbase: clearing failed (%s).', get_class($e)), OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
