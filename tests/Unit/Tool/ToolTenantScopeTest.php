<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Tool;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tool\ToolArgumentPolicy;
use Semitexa\Core\Tool\ToolConfirmation;
use Semitexa\Core\Tool\ToolDefinition;
use Semitexa\Core\Tool\ToolTenantScope;

/**
 * The modules here are named by class: the module map, the packaged set and the
 * tenant map are the scope's three inputs, given directly.
 */
final class ToolTenantScopeTest extends TestCase
{
    /** The owning module of each class, and whether that module ships with a package. */
    private const MODULE_OF = [
        'Tool\\Shop' => ['name' => 'Shop', 'packaged' => false],       // project module mapped to tenant a
        'Tool\\Clients' => ['name' => 'Clients', 'packaged' => false], // project module mapped to no tenant
        'Tool\\Notes' => ['name' => 'Notes', 'packaged' => true],      // packaged module mapped to no tenant
        // A project module named like a package's alias (local `tenancy` beside semitexa/tenancy).
        'Tool\\Tenancy' => ['name' => 'tenancy', 'packaged' => false],
        'Tool\\Numbered' => ['name' => 'Numbered', 'packaged' => false], // mapped to tenant 1
    ];

    private function scope(): ToolTenantScope
    {
        return new ToolTenantScope(
            moduleOf: static fn (string $class): ?array => self::MODULE_OF[$class] ?? null,
            // The resolver keys TENANT_1_MODULES by the integer 1.
            tenantsOf: static fn (string $module): array => match ($module) {
                'Shop' => ['a'],
                'Numbered' => [1],
                default => [],
            },
        );
    }

    private static function tool(string $class, bool $operatorOnly = false): ToolDefinition
    {
        /** @var class-string $class a name only: the scope never loads it */
        return new ToolDefinition(
            name: strtolower(str_replace('\\', '.', $class)),
            title: null,
            summary: 'A tool.',
            useWhen: '',
            avoidWhen: '',
            inputSchema: ['type' => 'object'],
            readOnly: true,
            destructive: false,
            idempotent: true,
            openWorld: false,
            confirmation: ToolConfirmation::Never,
            supportsDryRun: false,
            argumentPolicy: ToolArgumentPolicy::None,
            surfaces: ['mcp'],
            operatorOnly: $operatorOnly,
            class: $class,
            command: null,
        );
    }

    /**
     * @param list<ToolDefinition> $tools
     * @return list<string>
     */
    private static function classes(array $tools): array
    {
        return array_map(static fn (ToolDefinition $t): string => $t->class, $tools);
    }

    /** @return list<ToolDefinition> */
    private static function everyTool(): array
    {
        return [
            self::tool('Tool\\Shop'),
            self::tool('Tool\\Clients'),
            self::tool('Tool\\Notes'),
            self::tool('Tool\\Loose'),
            self::tool('Tool\\Notes', operatorOnly: true),
        ];
    }

    #[Test]
    public function the_operator_sees_every_tool_operator_only_ones_too(): void
    {
        self::assertCount(5, $this->scope()->visibleTo(self::everyTool(), null));
    }

    #[Test]
    public function a_tenant_sees_its_mapped_module_and_the_packaged_ones(): void
    {
        self::assertSame(['Tool\\Shop', 'Tool\\Notes'], self::classes($this->scope()->visibleTo(self::everyTool(), 'a')));
    }

    #[Test]
    public function another_tenant_does_not_see_a_module_mapped_to_someone_else(): void
    {
        self::assertSame(['Tool\\Notes'], self::classes($this->scope()->visibleTo(self::everyTool(), 'b')));
    }

    #[Test]
    public function an_operator_only_tool_is_hidden_from_a_tenant_whatever_its_module(): void
    {
        self::assertFalse($this->scope()->isVisible(self::tool('Tool\\Notes', operatorOnly: true), 'a'));
        self::assertTrue($this->scope()->isVisible(self::tool('Tool\\Notes'), 'a'));
    }

    #[Test]
    public function an_unmapped_project_module_and_a_moduleless_class_are_the_operators_only(): void
    {
        self::assertFalse($this->scope()->isVisible(self::tool('Tool\\Clients'), 'a'));
        self::assertFalse($this->scope()->isVisible(self::tool('Tool\\Loose'), 'a'));
    }

    #[Test]
    public function a_project_module_named_like_a_packages_alias_stays_the_operators(): void
    {
        self::assertFalse($this->scope()->isVisible(self::tool('Tool\\Tenancy'), 'a'));
    }

    #[Test]
    public function a_numeric_tenant_id_matches_its_integer_mapping(): void
    {
        self::assertTrue($this->scope()->isVisible(self::tool('Tool\\Numbered'), '1'));
        self::assertFalse($this->scope()->isVisible(self::tool('Tool\\Numbered'), '01'));
    }

    #[Test]
    public function the_module_rule_alone_answers_for_a_class_that_is_no_tool_definition(): void
    {
        $scope = $this->scope();

        self::assertTrue($scope->moduleAllows('Tool\\Shop', 'a'));
        self::assertFalse($scope->moduleAllows('Tool\\Shop', 'b'));
        self::assertTrue($scope->moduleAllows('Tool\\Notes', 'b'));
        self::assertFalse($scope->moduleAllows('Tool\\Clients', 'a'));
        self::assertFalse($scope->moduleAllows('Tool\\Loose', 'a'));
    }
}
