<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Tool;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolConfirmation;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolResult;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'fixture:report', description: 'Print the fixture report.')]
#[AsTool(
    title: 'Fixture report',
    useWhen: 'Someone asks for the report.',
    avoidWhen: 'Someone asks to change it.',
    readOnly: true,
    openWorld: false,
    confirmation: ToolConfirmation::Never,
    exposeArguments: ['json', 'limit', 'tag', 'unknown'],
    requiredArguments: ['limit', 'not-exposed'],
    argumentHints: ['unknown' => 'Something without an option.'],
    surfaces: ['console', 'mcp'],
)]
final class ToolFixtureReportCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('fixture:report')
            ->addOption('json', null, InputOption::VALUE_NONE, 'As JSON')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'How many rows')
            ->addOption('tag', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these tags');
    }
}

#[AsTool(
    name: 'fixture-note',
    summary: 'Write a note.',
    requiredArguments: ['text'],
    inputSchema: ['properties' => ['text' => ['type' => 'string'], 'pinned' => ['type' => 'boolean']]],
    surfaces: 'web, mcp, crm',
)]
final class ToolFixtureNote implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('noted');
    }
}

/** Says nothing of itself: every hint stays at its pessimistic default. */
#[AsTool(name: 'fixture-silent', argumentPolicy: 'none')]
final class ToolFixtureSilent implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('');
    }
}

#[AsTool(name: 'fixture-off', allowed: false)]
final class ToolFixtureOff implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('');
    }
}

/** Not a command and nothing to call. */
#[AsTool(name: 'fixture-uncallable')]
final class ToolFixtureUncallable
{
}

/** A window the shell opens is an app, not a tool. */
#[AsTool(name: 'fixture-window', surfaces: ['ui'])]
final class ToolFixtureWindow implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('');
    }
}

#[AsTool(summary: 'No name and no command.')]
final class ToolFixtureNameless implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('');
    }
}

#[AsCommand(name: 'fixture:admin', description: 'For the operator.')]
#[AsTool(readOnly: true, operatorOnly: true, surfaces: ['console', 'mcp'])]
final class ToolFixtureAdminCommand extends Command
{
}

/** Needs the container: its options cannot be read here. */
#[AsCommand(name: 'fixture:wired', description: 'Wired.', options: [['name' => 'limit', 'description' => 'How many']])]
#[AsTool(exposeArguments: ['limit', 'force'])]
final class ToolFixtureWiredCommand extends Command
{
    public function __construct()
    {
        throw new \LogicException('Built by the container only.');
    }
}

/** Takes the name fixture:report already has. */
#[AsTool(name: 'fixture.report')]
final class ToolFixtureZClash implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('');
    }
}

/** A tool that is not a command has no options to expose. */
#[AsTool(name: 'fixture-all', argumentPolicy: 'all')]
final class ToolFixtureAllWithoutSchema implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('');
    }
}

#[AsTool(name: 'fixture-abstract')]
abstract class ToolFixtureAbstract implements ToolInterface
{
}

/** #[AsCommand] on a class that is no Command. */
#[AsCommand(name: 'fixture:broken')]
#[AsTool]
final class ToolFixtureBrokenCommand
{
}

#[AsTool(name: 'fixture-numbered', inputSchema: ['properties' => ['0' => ['type' => 'string']]])]
final class ToolFixtureNumbered implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('');
    }
}

#[AsTool(name: 'fixture-zero', exposeArguments: ['0'])]
final class ToolFixtureZero implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('');
    }
}

#[AsTool(name: 'fixture-both')]
#[AsApp(name: 'FixtureBoth', title: 'Both', entry: '/both')]
final class ToolFixtureBoth implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('');
    }
}

#[AsTool(name: 'fixture-required', requiredArguments: ['text'], inputSchema: ['properties' => ['text' => ['type' => 'string']], 'required' => []])]
final class ToolFixtureRequired implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text('');
    }
}

final class ToolFixtureDiscovery extends \Semitexa\Core\Discovery\ClassDiscovery
{
    /** @var list<class-string> */
    public array $classes = [];

    public int $scans = 0;

    public function findClassesWithAttribute(string $attributeClass): array
    {
        $this->scans++;

        return $this->classes;
    }
}
