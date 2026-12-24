<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Discovery;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Application\Console\Command\CodeSealCommand;
use Semitexa\Core\Discovery\SealedCodeMap;

/**
 * An image's start reads the map made when it was built, and gets the answers a walk would give
 * (tk-core-cold-start-from-the-image). Every step is a PHP process of its own, as a start is.
 */
final class SealedCodeMapTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-sealed-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src/modules', 0o755, true);
        mkdir($this->root . '/src/Fixture');
        mkdir($this->root . '/vendor/composer', 0o755, true);
        file_put_contents($this->root . '/composer.json', '{}');
        file_put_contents($this->root . '/vendor/composer/installed.php', '<?php return [];');
        file_put_contents($this->root . '/vendor/composer/autoload_classmap.php', '<?php return [];');
        file_put_contents($this->root . '/vendor/composer/autoload_psr4.php', "<?php return ['Semitexa\\\\Sealed\\\\' => [__DIR__ . '/../../src/Fixture'], 'App\\\\' => [__DIR__ . '/../../src']];");
        $this->source('Kind', "#[\\Attribute]\nabstract class Kind {}");
        $this->source('Mark', "#[\\Attribute]\nfinal class Mark extends Kind {}");
        $this->source('Plain', '#[Mark] final class Plain {}');
        $this->source('Other', '#[Mark] #[Gone] final class Other {}');
        $this->source('Bare', 'final class Bare {}');
        $this->source('Face', '#[Mark] interface Face {}');
        $this->source('Part', '#[Mark] trait Part {}');
        $this->source('Broken', '#[Mark] final class Broken extends Missing {}');
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    #[Test]
    public function a_sealed_start_answers_as_a_walk_does_and_loads_no_class_for_it(): void
    {
        $walked = $this->start(false);
        self::assertSame(['Face', 'Other', 'Part', 'Plain'], self::sorted($walked['mark']));
        self::assertSame(['Face', 'Other', 'Part', 'Plain'], self::sorted($walked['kind']));
        self::assertSame(['Other', 'Plain'], self::sorted($walked['named']), 'the master asks for classes only');
        self::assertSame(['Other'], $walked['gone'], 'an attribute whose class is not there');
        self::assertSame(['Broken'], array_keys($walked['unloadable']));
        self::assertSame(['Bare', 'Broken', 'Kind', 'Mark', 'Other', 'Plain'], self::sorted($walked['loadedOrBroken']));

        $this->seal();
        $sealed = $this->start(true);

        self::assertSame(array_diff_key($walked, ['loadedOrBroken' => 1]), array_diff_key($sealed, ['loadedOrBroken' => 1]), 'the same answers in the same order, and the same warnings');
        self::assertSame(['Broken'], $sealed['loadedOrBroken'], 'nothing was loaded');
    }

    #[Test]
    public function the_map_is_read_only_where_the_code_is_declared_sealed(): void
    {
        $this->seal();
        $this->source('Later', '#[Mark] final class Later {}');

        self::assertContains('Later', $this->start(false)['mark'], 'a tree that can change is walked');
        self::assertSame(['Face', 'Other', 'Part', 'Plain'], self::sorted($this->start(true)['mark']), 'a sealed one is not');
    }

    /** An attribute of an optional part this install lacks: a walk names it and goes on, and so must the image's build. */
    #[Test]
    public function an_attribute_that_does_not_load_does_not_stop_the_seal(): void
    {
        $this->source('Opt', "#[\\Attribute]\nfinal class Opt extends \\Absent\\Constraint {}");
        $this->source('Optional', '#[Opt] #[Mark] final class Optional {}');
        $walked = $this->start(false);
        self::assertSame(['Face', 'Optional', 'Other', 'Part', 'Plain'], self::sorted($walked['mark']));

        $this->seal();
        $sealed = $this->start(true);

        self::assertSame($walked['mark'], $sealed['mark']);
        self::assertSame(['Broken', 'Opt'], self::sorted(array_keys($sealed['unloadable'])));
    }

    #[Test]
    public function a_map_made_for_other_packages_is_not_read(): void
    {
        $this->seal();
        $this->source('Later', '#[Mark] final class Later {}');
        file_put_contents($this->root . '/vendor/composer/installed.php', "<?php return ['changed' => true];");

        $start = $this->start(true);
        self::assertContains('Later', $start['mark']);
        self::assertStringContainsString('other modules, PHP or packages', implode("\n", $start['warnings']), 'a slow start says why');
    }

    /** The build may lack what the server has: a map that does not know the class must not hide it. */
    #[Test]
    public function a_class_that_loads_now_and_did_not_at_the_build_is_found(): void
    {
        $this->source('Late', "if (getenv('PART') === 'here') { class Late {} }");
        $this->source('NeedsLate', '#[Mark] final class NeedsLate extends Late {}');
        $this->seal();

        self::assertSame(['Face', 'Other', 'Part', 'Plain'], self::sorted($this->start(true)['mark']));
        $start = $this->start(true, ['PART' => 'here']);
        self::assertSame(['Face', 'NeedsLate', 'Other', 'Part', 'Plain'], self::sorted($start['mark']));
        self::assertStringContainsString('did not load when', implode("\n", $start['warnings']));
    }

    /** Sealed is what an image is. A line left in a project's .env must not come on in the workers alone. */
    #[Test]
    public function a_project_file_cannot_declare_the_code_sealed(): void
    {
        self::assertSame(
            [false, 'yes'],
            $this->php("putenv('SEMITEXA_SEALED_CODE'); \Semitexa\Core\Environment::promoteFileValues(['SEMITEXA_SEALED_CODE' => '1', 'OTHER_KEY' => 'yes']); echo json_encode([getenv('SEMITEXA_SEALED_CODE'), getenv('OTHER_KEY')]);", false),
        );
    }

    /** The image's ENV is set before the command runs: the map it replaces must not answer for the code. */
    #[Test]
    public function sealing_again_reads_the_code_and_not_the_old_map(): void
    {
        $this->seal();
        $this->source('Later', '#[Mark] final class Later {}');
        $this->seal();

        self::assertContains('Later', $this->start(true)['mark']);
    }

    /** The console starts on the map too, and a service of it whose file is gone would end the start before the command ran. */
    #[Test]
    public function the_command_replaces_a_map_that_names_a_class_since_removed(): void
    {
        file_put_contents($this->root . '/vendor/composer/autoload_classmap.php', '<?php return ' . var_export(
            [CodeSealCommand::class => (new \ReflectionClass(CodeSealCommand::class))->getFileName()],
            true,
        ) . ';');
        $this->source('Service', '#[\Semitexa\Core\Attribute\AsService] final class Service {}');
        $this->seal();
        unlink($this->root . '/src/Fixture/Service.php');
        $loader = (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName();
        self::assertIsString($loader);

        $said = $this->inAProcess(sprintf(
            '$GLOBALS["_composer_autoload_path"] = %s; $argv = $_SERVER["argv"] = ["semitexa", "code:seal"]; $argc = 2; require %s;',
            var_export(dirname($loader, 2) . '/autoload.php', true),
            var_export(dirname(__DIR__, 3) . '/bin/semitexa', true),
        ), true);

        self::assertStringContainsString('It is read when', $said);
        $map = include $this->root . '/' . SealedCodeMap::RELATIVE_FILE;
        self::assertIsArray($map);
        self::assertIsArray($map['attributes']);
        self::assertSame(
            ['Face', 'Kind', 'Mark', 'Other', 'Part', 'Plain'],
            self::sorted(array_values(array_filter(array_map(
                static fn (int|string $class): string => str_starts_with((string) $class, 'Semitexa\\Sealed\\') ? substr((string) $class, 16) : '',
                array_keys($map['attributes']),
            )))),
        );
    }

    /** Neither is Composer's to find. A walk loads them from their files, so their listeners and handlers are there. */
    #[Test]
    public function a_class_composer_cannot_find_loads_from_its_file(): void
    {
        mkdir($this->root . '/src/modules/Shop/src/Model', 0o755, true);
        file_put_contents($this->root . '/src/modules/Shop/src/Tables.php', "<?php\nnamespace App\Modules\Shop;\n#[\Semitexa\Sealed\Mark] final class Tables {}\n");
        file_put_contents($this->root . '/src/modules/Shop/src/Model/Moved.php', "<?php\nnamespace App\Modules\Shop\Odd;\n#[\Semitexa\Sealed\Mark] final class Moved {}\n");
        $ask = <<<'PHP'
            $discovery = new \Semitexa\Core\Discovery\NamedAttributeDiscovery();
            $found = array_values(array_filter($discovery->findClassesWithAttribute('Semitexa\Sealed\Mark'), static fn (string $class): bool => str_starts_with($class, 'App')));
            sort($found);
            echo json_encode([$found, array_map(static fn (string $class): string => (new \ReflectionClass($class))->getShortName(), $found)]);
            PHP;
        $expected = [['App\Modules\Shop\Odd\Moved', 'App\Modules\Shop\Tables'], ['Moved', 'Tables']];

        self::assertSame($expected, $this->php($ask, false), 'walked');
        $this->seal();
        self::assertSame($expected, $this->php($ask, true), 'sealed');
    }

    /** A host builds one image and mounts each customer's app into it: a map that does not know the app must not hide it. */
    #[Test]
    public function a_module_added_or_changed_after_the_build_is_found(): void
    {
        $module = $this->root . '/src/modules/Shop/src/Application';
        $write = static function (string $class) use ($module): void {
            file_put_contents($module . '/Page.php', "<?php\nnamespace App\Modules\Shop\Application;\n#[\Semitexa\Sealed\Mark] final class {$class} {}\n");
        };
        $this->seal();
        mkdir($module, 0o755, true);
        $write('Page');
        $start = $this->start(true);
        self::assertSame(['Face', 'Other', 'Page', 'Part', 'Plain'], self::sorted($start['mark']));
        self::assertStringContainsString('other modules, PHP or packages', implode("\n", $start['warnings']));

        $this->seal();
        $sealed = $this->start(true);
        self::assertSame(['Face', 'Other', 'Page', 'Part', 'Plain'], self::sorted($sealed['mark']));
        self::assertSame(['Broken'], $sealed['loadedOrBroken'], 'the new map is read');

        $write('Shelf');
        self::assertSame(['Face', 'Other', 'Part', 'Plain', 'Shelf'], self::sorted($this->start(true)['mark']), 'the same file with another class');
    }

    /** Composer names the directory of a module, and the host puts a link there. */
    #[Test]
    #[TestWith(['Shop', 'packages/shop'])]
    #[TestWith(['Shop/src', 'packages/shop/src'])]
    public function a_module_linked_in_after_the_build_is_found(string $link, string $target): void
    {
        // Spelled as Composer spells it: the walk takes a path by how it begins.
        file_put_contents($this->root . '/vendor/composer/autoload_psr4.php', "<?php \$base = dirname(__DIR__, 2); return ['Semitexa\\\\Sealed\\\\' => [\$base . '/src/Fixture'], 'App\\\\Modules\\\\Shop\\\\' => [\$base . '/src/modules/Shop/src']];");
        mkdir($this->root . '/packages/shop/src', 0o755, true);
        file_put_contents($this->root . '/packages/shop/src/Page.php', "<?php\nnamespace App\Modules\Shop;\n#[\Semitexa\Sealed\Mark] final class Page {}\n");
        @mkdir(dirname($this->root . '/src/modules/' . $link));
        $this->seal();
        symlink($this->root . '/' . $target, $this->root . '/src/modules/' . $link);
        try {
            self::assertSame(['Face', 'Other', 'Page', 'Part', 'Plain'], self::sorted($this->start(false)['mark']), 'walked');
            self::assertSame(['Face', 'Other', 'Page', 'Part', 'Plain'], self::sorted($this->start(true)['mark']), 'sealed without it');
        } finally {
            unlink($this->root . '/src/modules/' . $link);
        }
    }

    /** It is a file among others: cut short, or with a part gone, it must not stop the start. */
    #[Test]
    public function a_damaged_map_is_said_and_the_code_is_walked(): void
    {
        $this->seal();
        $file = $this->root . '/' . SealedCodeMap::RELATIVE_FILE;
        $whole = (string) file_get_contents($file);
        foreach ([substr($whole, 0, (int) (strlen($whole) / 2)), str_replace("'kinds' =>", "'kind' =>", $whole)] as $damaged) {
            file_put_contents($file, $damaged);
            $start = $this->start(true);

            self::assertSame(['Face', 'Other', 'Part', 'Plain'], self::sorted($start['mark']));
            self::assertStringContainsString('so the code is walked', implode("\n", $start['warnings']));
        }
    }

    private function source(string $class, string $code): void
    {
        file_put_contents($this->root . "/src/Fixture/{$class}.php", "<?php\nnamespace Semitexa\\Sealed;\n{$code}\n");
    }

    private function seal(): void
    {
        self::assertSame('sealed', $this->php('\Semitexa\Core\Discovery\SealedCodeMap::seal(getcwd()); echo json_encode("sealed");', true));
        self::assertFileExists($this->root . '/' . SealedCodeMap::RELATIVE_FILE);
    }

    /**
     * @param array<string, string> $env
     *
     * @return array{mark: list<string>, kind: list<string>, gone: list<string>, named: list<string>, unloadable: array<string, string>, warnings: list<string>, loadedOrBroken: list<string>}
     */
    private function start(bool $sealed, array $env = []): array
    {
        /** @var array{mark: list<string>, kind: list<string>, gone: list<string>, named: list<string>, unloadable: array<string, string>, warnings: list<string>, loadedOrBroken: list<string>} $answers */
        $answers = $this->php(<<<'PHP'
            $short = static fn (array $classes): array => array_map(static fn (string $class): string => substr((string) strrchr($class, "\\"), 1), $classes);
            $d = new \Semitexa\Core\Discovery\ClassDiscovery();
            $answers = [
                'mark' => $short($d->findClassesWithAttribute('Semitexa\Sealed\Mark')),
                'gone' => $short($d->findClassesWithAttribute('Semitexa\Sealed\Gone')),
                'unloadable' => array_combine($short(array_keys($d->unloadableClasses())), $d->unloadableClasses()),
                'warnings' => array_map(static fn ($warning): string => $warning->message, \Semitexa\Core\Discovery\BootDiagnostics::current()->getWarnings()),
                'loadedOrBroken' => $short(array_values(array_filter(array_keys($d->getClassMap()), static fn (string $class): bool => class_exists($class, false) || isset($d->unloadableClasses()[$class])))),
                'kind' => $short($d->findClassesWithAttributeInstanceof('Semitexa\Sealed\Kind')),
                'named' => $short((new \Semitexa\Core\Discovery\NamedAttributeDiscovery())->findClassesWithAttribute('Semitexa\Sealed\Mark')),
            ];
            echo json_encode($answers);
            PHP, $sealed, $env);

        return $answers;
    }

    /** @param array<string, string> $env */
    private function php(string $code, bool $sealed, array $env = []): mixed
    {
        return json_decode($this->inAProcess($code, $sealed, $env), true, 16, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, string> $env */
    private function inAProcess(string $code, bool $sealed, array $env = []): string
    {
        $loader = (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName();
        self::assertIsString($loader);
        $process = proc_open(
            [PHP_BINARY, '-r', 'require ' . var_export(dirname($loader, 2) . '/autoload.php', true) . '; ' . $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            [SealedCodeMap::ENV => $sealed ? '1' : '0', 'PATH' => (string) getenv('PATH'), ...$env],
        );
        self::assertIsResource($process);
        $said = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $said . $errors);

        return $said;
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return $names;
    }
}
