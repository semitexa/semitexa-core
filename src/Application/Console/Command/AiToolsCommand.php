<?php

declare(strict_types=1);

namespace Semitexa\Core\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolDefinition;
use Semitexa\Core\Tool\ToolRegistry;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'ai:tools', description: 'List the tools agents may call (#[AsTool]): name, surfaces, MCP hints and confirmation.')]
class AiToolsCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('ai:tools')
            ->setDescription('List the tools agents may call (#[AsTool]): name, surfaces, MCP hints and confirmation.')
            ->addOption('surface', null, InputOption::VALUE_REQUIRED, 'Only the tools offered on this surface (' . implode(', ', AsTool::SURFACES) . ', or a project\'s own)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $registry = new ToolRegistry();
        $surface = $input->getOption('surface');
        // The operator runs this, so operator-only tools are listed too.
        $tools = is_string($surface) ? $registry->forSurface($surface, includeOperatorOnly: true) : $registry->all();

        if ($input->getOption('json') === true) {
            $output->writeln((string) json_encode(
                ['artifact' => 'semitexa.tools/v1', 'tools' => array_map(static fn (ToolDefinition $t): array => $t->toArray(), $tools)],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ), OutputInterface::OUTPUT_RAW);

            return Command::SUCCESS;
        }

        $io = new SymfonyStyle($input, $output);
        if ($tools === []) {
            $io->text('No tools. Mark a command or a ToolInterface class with #[AsTool].');

            return Command::SUCCESS;
        }
        $io->table(
            ['Name', 'Surfaces', 'Hints', 'Confirmation'],
            array_map(static fn (ToolDefinition $t): array => [
                $t->name,
                implode(', ', $t->surfaces),
                self::hints($t),
                $t->confirmation->value,
            ], $tools),
        );

        return Command::SUCCESS;
    }

    private static function hints(ToolDefinition $tool): string
    {
        if ($tool->readOnly) {
            $hints = ['read-only'];
        } else {
            $hints = [$tool->destructive ? 'destructive' : 'additive'];
            if ($tool->idempotent) {
                $hints[] = 'idempotent';
            }
        }
        if ($tool->openWorld) {
            $hints[] = 'open world';
        }

        return implode(', ', $hints);
    }
}
