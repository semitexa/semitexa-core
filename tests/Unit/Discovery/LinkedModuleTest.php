<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Discovery;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Discovery\SourceFiles;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Core\Tests\Support\StaticState;

/**
 * tk-discovery-does-not-follow-a-linked-module, found in review of core#343: a module linked into src/modules is
 * loaded by name, and none of its commands, handlers and listeners was found.
 */
final class LinkedModuleTest extends TestCase
{
    private string $root = '';
    private string $elsewhere = '';
    private string $module = '';

    /** @var list<array{class: class-string, values: array<string, mixed>}> */
    private array $state = [];

    /** @var list<array{\Composer\Autoload\ClassLoader, array<string, mixed>}> discovery adds the project's prefixes to Composer's loader */
    private array $loaders = [];

    protected function setUp(): void
    {
        $this->state = [StaticState::snapshot(ClassDiscovery::class), StaticState::snapshot(ProjectRoot::class)];
        foreach (\Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader) {
            $this->loaders[] = [$loader, array_map(static fn (string $of): mixed => (new \ReflectionProperty($loader, $of))->getValue($loader), ['prefixLengthsPsr4' => 'prefixLengthsPsr4', 'prefixDirsPsr4' => 'prefixDirsPsr4', 'classMap' => 'classMap', 'missingClasses' => 'missingClasses'])];
        }
        $this->module = 'Linked' . bin2hex(random_bytes(4));
        $base = (string) realpath(sys_get_temp_dir()) . '/semitexa-linked-' . bin2hex(random_bytes(4));
        [$this->root, $this->elsewhere] = [$base . '/project', $base . '/elsewhere'];
        mkdir($this->root . '/src/modules', 0o755, true);
        mkdir($this->root . '/vendor/composer', 0o755, true);
        mkdir($this->elsewhere . '/src', 0o755, true);
        file_put_contents($this->root . '/composer.json', '{}');
        file_put_contents($this->root . '/vendor/composer/autoload_classmap.php', '<?php return [];');
    }

    protected function tearDown(): void
    {
        foreach ($this->state as $of) {
            StaticState::restore($of);
        }
        foreach ($this->loaders as [$loader, $state]) {
            foreach ($state as $of => $value) {
                (new \ReflectionProperty($loader, $of))->setValue($loader, $value);
            }
        }
        exec('rm -rf ' . escapeshellarg(dirname($this->root)));
    }

    #[Test]
    public function the_command_of_a_linked_module_is_found(): void
    {
        symlink($this->elsewhere, $this->root . '/src/modules/' . $this->module);
        $this->command('Near', $this->elsewhere . '/src');

        self::assertSame(['App\\Modules\\' . $this->module . '\\Near'], $this->found(['App\\Modules\\' => 'src/modules']));
        self::assertSame($this->root . "/src/modules/{$this->module}/src/Near.php", (new ClassDiscovery())->getClassMap()['App\\Modules\\' . $this->module . '\\Near'] ?? null, 'under the path the project has it at');
    }

    /** The project's composer.json may name the module's own directory, which is not in the project by its real path. */
    #[Test]
    public function so_it_is_when_composer_names_the_linked_directory_itself(): void
    {
        symlink($this->elsewhere, $this->root . '/src/modules/' . $this->module);
        $this->command('Named', $this->elsewhere . '/src');
        $this->command('Stranger', $this->elsewhere . '/other');
        $this->command('Own', $this->root . '/src/own');
        mkdir($this->root . '/var');

        self::assertEqualsCanonicalizing(['App\\Modules\\' . $this->module . '\\Named', 'App\\Modules\\' . $this->module . '\\Own'], $this->found([
            "App\\Modules\\{$this->module}\\" => "src/modules/{$this->module}/src",
            'App\\Own\\' => 'var/../src/own', // the project's by where it is, however it is spelled
            'App\\Stranger\\' => '../elsewhere/other', // not the project's by any path
        ]));
    }

    /** Each file once, whatever the links: up to the project, to a neighbour, to itself, to each other and to nothing. */
    #[Test]
    public function the_walk_ends_and_meets_each_file_once(): void
    {
        $modules = $this->root . '/src/modules';
        foreach ([$modules . '/Own/deep', $this->elsewhere . '/src/more', dirname($this->root) . '/second', $this->root . '/src/modules-more'] as $directory) {
            mkdir($directory, 0o755, true);
        }
        foreach ([$modules . '/Own/deep/own.php', $this->elsewhere . '/src/far.php', $this->elsewhere . '/src/more/further.php', dirname($this->root) . '/second/second.php', $this->root . '/outside.php', $this->root . '/src/modules-more/beside.php'] as $file) {
            touch($file);
        }
        foreach ([
            $modules . '/Linked' => $this->elsewhere,
            $modules . '/Again' => $this->elsewhere,
            $modules . '/Own/up' => $this->root,
            $modules . '/Own/here' => $modules . '/Own',
            $modules . '/Neighbour' => $modules . '/Own/deep',
            $modules . '/Beside' => $this->root . '/src/modules-more',
            $modules . '/Nowhere' => $this->root . '/nowhere',
            $this->elsewhere . '/project' => $this->root,
            $this->elsewhere . '/modules' => $modules,
            $this->elsewhere . '/src/more/up' => $this->elsewhere . '/src',
            $this->elsewhere . '/second' => dirname($this->root) . '/second',
            dirname($this->root) . '/second/back' => $this->elsewhere,
        ] as $link => $to) {
            symlink($to, $link);
        }

        $met = [];
        foreach (SourceFiles::in($modules) as $file) {
            $met[] = $file->getFilename();
        }
        sort($met);

        self::assertSame(['beside.php', 'far.php', 'further.php', 'own.php', 'second.php'], $met);
    }

    private function command(string $name, string $directory): void
    {
        is_dir($directory) || mkdir($directory, 0o755, true);
        file_put_contents("{$directory}/{$name}.php", "<?php\nnamespace App\\Modules\\{$this->module};\n#[\\Semitexa\\Core\\Attribute\\AsCommand(name: 'linked:" . strtolower($name) . "', description: 'x')]\nfinal class {$name}\n{\n}\n");
    }

    /**
     * @param array<string, string> $psr4 as composer.json has it
     * @return list<string> what carries #[AsCommand] in the project
     */
    private function found(array $psr4): array
    {
        $map = array_map(fn (string $directory): array => [$this->root . '/' . $directory], $psr4);
        file_put_contents($this->root . '/vendor/composer/autoload_psr4.php', '<?php return ' . var_export($map, true) . ';');
        ClassDiscovery::resetSharedCache();
        (new \ReflectionProperty(ProjectRoot::class, 'root'))->setValue(null, $this->root);

        return (new ClassDiscovery())->findClassesWithAttribute(AsCommand::class);
    }
}
