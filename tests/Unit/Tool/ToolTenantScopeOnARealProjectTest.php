<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Tool;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Core\Tests\Support\StaticState;
use Semitexa\Core\Tool\ToolArgumentPolicy;
use Semitexa\Core\Tool\ToolConfirmation;
use Semitexa\Core\Tool\ToolDefinition;
use Semitexa\Core\Tool\ToolTenantScope;

/**
 * The scope's default inputs, read off a project on disk: which package is the
 * framework's, and which module owns a class in a nested namespace.
 */
final class ToolTenantScopeOnARealProjectTest extends TestCase
{
    private string $root;

    private string|false $previousCwd;

    /** @var array{class: class-string, values: array<string, mixed>} */
    private array $projectRootState;

    protected function setUp(): void
    {
        $this->previousCwd = getcwd();
        $this->root = sys_get_temp_dir() . '/semitexa-tool-scope-' . bin2hex(random_bytes(6));
        // ProjectRoot takes a directory with composer.json and src/modules.
        mkdir($this->root . '/src/modules', 0777, true);
        file_put_contents($this->root . '/composer.json', '{}');
        $this->package('semitexa-notes', 'semitexa/notes', 'Semitexa\\Notes\\');
        // A consumer's own package beside the framework's: not shared.
        $this->package('acme-admin', 'acme/admin', 'Acme\\Admin\\');
        // A module nested in another module's namespace owns its own classes.
        $this->package('acme-admin-reports', 'acme/admin-reports', 'Acme\\Admin\\Reports\\');
        // A project package that also autoloads a second prefix inside the framework's namespace.
        $this->package('acme-notes-tools', 'acme/notes-tools', 'Acme\\NotesTools\\', ['Semitexa\\Notes\\Custom\\' => 'custom/']);
        // Registered after semitexa-blog, and claiming its very prefix.
        $this->package('semitexa-blog', 'semitexa/blog', 'Semitexa\\Blog\\');
        $this->package('zeta-blog', 'acme/zeta-blog', 'Acme\\Zeta\\', ['Semitexa\\Blog\\' => 'extra/']);

        $this->projectRootState = StaticState::snapshot(ProjectRoot::class);
        chdir($this->root);
        ProjectRoot::reset();
    }

    protected function tearDown(): void
    {
        if ($this->previousCwd !== false) {
            chdir($this->previousCwd);
        }
        StaticState::restore($this->projectRootState);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** @param array<string, string> $morePsr4 */
    private function package(string $dir, string $name, string $namespace, array $morePsr4 = []): void
    {
        mkdir($this->root . '/packages/' . $dir . '/src', 0777, true);
        foreach ($morePsr4 as $directory) {
            // ModuleRegistry keeps a prefix only when its directory exists.
            mkdir($this->root . '/packages/' . $dir . '/' . $directory, 0777, true);
        }
        file_put_contents($this->root . '/packages/' . $dir . '/composer.json', (string) json_encode([
            'name' => $name,
            'type' => 'semitexa-module',
            'autoload' => ['psr-4' => [$namespace => 'src/'] + $morePsr4],
        ]));
    }

    private static function tool(string $class): ToolDefinition
    {
        /** @var class-string $class a name only: nothing loads it */
        return new ToolDefinition(
            name: 'probe',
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
            operatorOnly: false,
            class: $class,
            command: null,
        );
    }

    #[Test]
    public function a_semitexa_package_is_shared_and_a_consumers_own_package_is_the_operators(): void
    {
        $scope = new ToolTenantScope();

        self::assertTrue($scope->isVisible(self::tool('Semitexa\\Notes\\Tool\\ReadNotes'), 'a'));
        self::assertFalse($scope->isVisible(self::tool('Acme\\Admin\\Tool\\DropTenant'), 'a'));
    }

    #[Test]
    public function the_longest_namespace_owns_a_class(): void
    {
        $registry = new ModuleRegistry();

        self::assertSame('acme-admin-reports', $registry->getModuleNameForClass('Acme\\Admin\\Reports\\Tool\\Export'));
        self::assertSame('acme-admin', $registry->getModuleNameForClass('Acme\\Admin\\Tool\\DropTenant'));
    }

    #[Test]
    public function a_second_psr4_prefix_belongs_to_the_module_that_declares_it(): void
    {
        self::assertSame('acme-notes-tools', (new ModuleRegistry())->getModuleNameForClass('Semitexa\\Notes\\Custom\\Export'));
        self::assertFalse((new ToolTenantScope())->isVisible(self::tool('Semitexa\\Notes\\Custom\\Export'), 'b'));
    }

    #[Test]
    public function a_prefix_two_modules_share_is_shared_only_when_both_are_the_frameworks(): void
    {
        $owners = array_map(static fn (array $m): string => $m['name'], (new ModuleRegistry())->getModulesForClass('Semitexa\\Blog\\DropTenant'));
        sort($owners);

        self::assertSame(['semitexa-blog', 'zeta-blog'], $owners);
        // getModuleForClass() names the earliest registered of them.
        self::assertSame('semitexa-blog', (new ModuleRegistry())->getModuleNameForClass('Semitexa\\Blog\\DropTenant'));
        self::assertFalse((new ToolTenantScope())->isVisible(self::tool('Semitexa\\Blog\\DropTenant'), 'a'));
    }

    #[Test]
    public function a_prefix_matches_on_a_namespace_boundary_only(): void
    {
        self::assertNull((new ModuleRegistry())->getModuleNameForClass('Acme\\AdminX\\Tool\\Drop'));
    }
}
