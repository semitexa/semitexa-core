<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Discovery;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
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
        self::assertSame(['Other', 'Plain'], self::sorted($walked['mark']));
        self::assertSame(['Other', 'Plain'], self::sorted($walked['kind']));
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
        self::assertSame(['Other', 'Plain'], self::sorted($this->start(true)['mark']), 'a sealed one is not');
    }

    /** An attribute of an optional part this install lacks: a walk names it and goes on, and so must the image's build. */
    #[Test]
    public function an_attribute_that_does_not_load_does_not_stop_the_seal(): void
    {
        $this->source('Opt', "#[\\Attribute]\nfinal class Opt extends \\Absent\\Constraint {}");
        $this->source('Optional', '#[Opt] #[Mark] final class Optional {}');
        $walked = $this->start(false);
        self::assertSame(['Optional', 'Other', 'Plain'], self::sorted($walked['mark']));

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
        self::assertStringContainsString('other code, PHP or packages', implode("\n", $start['warnings']), 'a slow start says why');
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

            self::assertSame(['Other', 'Plain'], self::sorted($start['mark']));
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

    /** @return array{mark: list<string>, kind: list<string>, gone: list<string>, named: list<string>, unloadable: array<string, string>, warnings: list<string>, loadedOrBroken: list<string>} */
    private function start(bool $sealed): array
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
            PHP, $sealed);

        return $answers;
    }

    private function php(string $code, bool $sealed): mixed
    {
        $loader = (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName();
        self::assertIsString($loader);
        $process = proc_open(
            [PHP_BINARY, '-r', 'require ' . var_export(dirname($loader, 2) . '/autoload.php', true) . '; ' . $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            [SealedCodeMap::ENV => $sealed ? '1' : '0', 'PATH' => (string) getenv('PATH')],
        );
        self::assertIsResource($process);
        $said = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $said . $errors);

        return json_decode($said, true, 16, JSON_THROW_ON_ERROR);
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
