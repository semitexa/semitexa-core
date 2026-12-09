<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Tool;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolConfirmation;
use Semitexa\Core\Tool\ToolDefinition;
use Semitexa\Core\Tool\ToolRegistry;
use Semitexa\Core\Tool\ToolResult;

require_once __DIR__ . '/ToolFixtures.php';

final class ToolRegistryTest extends TestCase
{
    /** @return list<ToolDefinition> */
    private function tools(): array
    {
        return (new ToolRegistry())->fromClasses([
            ToolFixtureReportCommand::class,
            ToolFixtureNote::class,
            ToolFixtureSilent::class,
            ToolFixtureOff::class,
            ToolFixtureUncallable::class,
            ToolFixtureWindow::class,
            ToolFixtureNameless::class,
            ToolFixtureAdminCommand::class,
            ToolFixtureWiredCommand::class,
            ToolFixtureZClash::class,
            ToolFixtureAllWithoutSchema::class,
            ToolFixtureAbstract::class,
            ToolFixtureBrokenCommand::class,
            ToolFixtureNumbered::class,
            ToolFixtureZero::class,
        ]);
    }

    private function tool(string $name): ToolDefinition
    {
        foreach ($this->tools() as $tool) {
            if ($tool->name === $name) {
                return $tool;
            }
        }
        self::fail("No tool {$name}");
    }

    /**
     * @param array<int, ToolDefinition> $tools
     * @return list<string>
     */
    private static function names(array $tools): array
    {
        return array_values(array_map(static fn (ToolDefinition $t): string => $t->name, $tools));
    }

    #[Test]
    public function only_the_tools_that_can_be_read_and_are_allowed_are_listed_by_name(): void
    {
        self::assertSame(
            ['fixture-note', 'fixture-numbered', 'fixture-silent', 'fixture-zero', 'fixture:admin', 'fixture:report', 'fixture:wired'],
            array_map(static fn (ToolDefinition $t): string => $t->name, $this->tools()),
            'off, uncallable, a ui surface, nameless, a name taken (fixture.report), All without a schema, abstract, #[AsCommand] on no Command: left out',
        );
    }

    #[Test]
    public function a_command_tool_reads_its_schema_from_the_options_it_exposes(): void
    {
        $tool = $this->tool('fixture:report');

        self::assertSame('fixture:report', $tool->command);
        self::assertSame('Print the fixture report.', $tool->summary, 'the command description when there is no summary');
        self::assertSame(
            '{"type":"object","properties":{'
            . '"json":{"type":"boolean","description":"As JSON"},'
            . '"limit":{"type":"string","description":"How many rows"},'
            . '"tag":{"type":"array","items":{"type":"string"},"description":"Only these tags"},'
            . '"unknown":{"type":"string","description":"Something without an option."}},'
            // 'not-exposed' is no property, so it cannot be required.
            . '"required":["limit"]}',
            json_encode($tool->inputSchema),
        );
    }

    #[Test]
    public function the_mcp_entry_carries_title_description_schema_and_hints(): void
    {
        self::assertEquals([
            'name' => 'fixture.report',
            'title' => 'Fixture report',
            'description' => "Print the fixture report.\nUse when: Someone asks for the report.\nAvoid when: Someone asks to change it.",
            'inputSchema' => $this->tool('fixture:report')->inputSchema,
            'annotations' => [
                'readOnlyHint' => true,
                'destructiveHint' => false,
                'idempotentHint' => true,
                'openWorldHint' => false,
                'title' => 'Fixture report',
            ],
        ], $this->tool('fixture:report')->toMcp());
    }

    #[Test]
    public function a_tool_that_says_nothing_is_taken_at_its_worst(): void
    {
        $tool = $this->tool('fixture-silent');

        self::assertSame(
            ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => true],
            $tool->annotations(),
        );
        self::assertSame(ToolConfirmation::Always, $tool->confirmation);
        self::assertSame(['console'], $tool->surfaces);
        self::assertSame('{"type":"object","properties":{}}', json_encode($tool->inputSchema), 'no input is an empty object in JSON');
    }

    #[Test]
    public function surfaces_are_split_and_a_project_may_name_its_own(): void
    {
        self::assertSame(['web', 'mcp', 'crm'], $this->tool('fixture-note')->surfaces);
    }

    #[Test]
    public function a_surface_lists_no_operator_tool_unless_asked(): void
    {
        self::assertSame(['fixture-note', 'fixture:report'], self::names(ToolRegistry::onSurface($this->tools(), 'mcp')));
        self::assertSame(
            ['fixture-note', 'fixture:admin', 'fixture:report'],
            self::names(ToolRegistry::onSurface($this->tools(), 'mcp', includeOperatorOnly: true)),
        );
        self::assertSame([], ToolRegistry::onSurface($this->tools(), 'no-such-surface'));
    }

    #[Test]
    public function a_declared_schema_is_made_an_object_with_its_required_list(): void
    {
        self::assertSame(
            '{"type":"object","properties":{"text":{"type":"string"},"pinned":{"type":"boolean"}},"required":["text"]}',
            json_encode($this->tool('fixture-note')->inputSchema),
        );
    }

    #[Test]
    public function generated_properties_keyed_by_a_number_stay_an_object(): void
    {
        self::assertSame('{"type":"object","properties":{"0":{"type":"boolean"}}}', json_encode($this->tool('fixture-zero')->inputSchema));
    }

    #[Test]
    public function declared_properties_keyed_by_a_number_stay_an_object(): void
    {
        self::assertSame('{"type":"object","properties":{"0":{"type":"string"}}}', json_encode($this->tool('fixture-numbered')->inputSchema));
    }

    #[Test]
    public function a_command_that_cannot_be_built_lists_its_arguments_as_strings(): void
    {
        self::assertSame(
            '{"type":"object","properties":{"limit":{"type":"string","description":"How many"},"force":{"type":"string"}}}',
            json_encode($this->tool('fixture:wired')->inputSchema),
        );
    }

    #[Test]
    public function a_result_sends_empty_structured_content_as_an_object(): void
    {
        self::assertSame('{}', json_encode(ToolResult::text('x', [])->structuredContent()));
        self::assertNull(ToolResult::text('x')->structuredContent());
        self::assertTrue(ToolResult::error('no')->isError);
    }

    #[Test]
    public function a_surface_that_is_not_a_lowercase_word_is_refused(): void
    {
        $this->expectException(\ValueError::class);

        new AsTool(name: 'x', surfaces: ['Web UI']);
    }

    #[Test]
    public function a_ui_surface_is_refused_with_a_pointer_to_apps(): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('an app of semitexa/os');

        new AsTool(name: 'x', surfaces: ['ui']);
    }

    #[Test]
    public function no_surface_at_all_is_refused(): void
    {
        $this->expectException(\ValueError::class);

        new AsTool(name: 'x', surfaces: ' , ');
    }
}
