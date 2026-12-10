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
    private const MODULE_OF = [
        'Tool\\Shop' => 'Shop',          // project module mapped to tenant a
        'Tool\\Clients' => 'Clients',    // project module mapped to no tenant
        'Tool\\Notes' => 'Notes',        // packaged module mapped to no tenant
        'Tool\\Loose' => null,           // in no module
    ];

    private function scope(): ToolTenantScope
    {
        return new ToolTenantScope(
            moduleOf: static fn (string $class): ?string => self::MODULE_OF[$class] ?? null,
            isPackaged: static fn (string $module): bool => $module === 'Notes',
            tenantsOf: static fn (string $module): array => $module === 'Shop' ? ['a'] : [],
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
}
