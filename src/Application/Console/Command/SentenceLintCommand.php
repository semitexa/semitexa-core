<?php

declare(strict_types=1);

namespace Semitexa\Core\Application\Console\Command;

use Semitexa\Core\Console\BaseCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** `--json` for a lint whose findings are sentences: {"ok", "checked", "errors"}, and nothing else on stdout. */
abstract class SentenceLintCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Print {"ok", "checked", "errors"} and nothing else');
    }

    protected function styleFor(InputInterface $input, OutputInterface $output): SymfonyStyle
    {
        return new SymfonyStyle($input, $input->getOption('json') ? new NullOutput() : $output);
    }

    /** @param list<string> $errors */
    protected function writeJson(InputInterface $input, OutputInterface $output, array $errors, int $checked): void
    {
        if ($input->getOption('json')) {
            $output->writeln(json_encode(
                ['ok' => $errors === [], 'checked' => $checked, 'errors' => $errors],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            ), OutputInterface::OUTPUT_RAW);
        }
    }
}
