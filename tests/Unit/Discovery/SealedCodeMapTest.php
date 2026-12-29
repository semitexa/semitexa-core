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
        mkdir($this->root . '/packages/sealed/src', 0o755, true);
        mkdir($this->root . '/vendor/composer', 0o755, true);
        file_put_contents($this->root . '/composer.json', '{}');
        file_put_contents($this->root . '/vendor/composer/installed.php', '<?php return [];');
        file_put_contents($this->root . '/vendor/composer/autoload_classmap.php', '<?php return [];');
        $loader = (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName();
        self::assertIsString($loader);
        file_put_contents($this->root . '/vendor/autoload.php', '<?php $loader = require ' . var_export(dirname($loader, 2) . '/autoload.php', true) . ';
            foreach (require __DIR__ . "/composer/autoload_psr4.php" as $namespace => $directories) { $loader->setPsr4($namespace, $directories); }
            $loader->addClassMap(require __DIR__ . "/composer/autoload_classmap.php");
            foreach (is_file(__DIR__ . "/composer/autoload_files.php") ? require __DIR__ . "/composer/autoload_files.php" : [] as $file) { require_once $file; }
            return $loader;');
        $this->mapped(['App\\' => 'src']);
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
        self::assertStringContainsString('other code in src/, PHP or packages', implode("\n", $start['warnings']), 'a slow start says why');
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
        unlink($this->root . '/packages/sealed/src/Service.php');

        $said = $this->inAProcess(sprintf(
            '$GLOBALS["_composer_autoload_path"] = %s; $argv = $_SERVER["argv"] = ["semitexa", "code:seal"]; $argc = 2; require %s;',
            var_export($this->root . '/vendor/autoload.php', true),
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

    /** None is Composer's to find. A walk loads them from their files, so their listeners and handlers are there. */
    #[Test]
    public function a_class_composer_cannot_find_loads_from_its_file(): void
    {
        mkdir($this->root . '/src/modules/Shop/src/Model', 0o755, true);
        file_put_contents($this->root . '/src/modules/Shop/src/Tables.php', "<?php\nnamespace App\Modules\Shop;\n#[\Semitexa\Sealed\Mark] final class Tables {}\nfinal class Rows {}\n");
        file_put_contents($this->root . '/src/modules/Shop/src/Model/Moved.php', "<?php\nnamespace App\Modules\Shop\Odd;\n#[\Semitexa\Sealed\Mark] final class Moved {}\n");
        $ask = <<<'PHP'
            $discovery = new \Semitexa\Core\Discovery\NamedAttributeDiscovery();
            $found = array_values(array_filter($discovery->findClassesWithAttribute('Semitexa\Sealed\Mark'), static fn (string $class): bool => str_starts_with($class, 'App')));
            sort($found);
            $asked = ['App\Modules\Shop\Rows', ...$found, 'semitexa\sealed\plain'];
            echo json_encode([$found, array_map(static fn (string $class): string => class_exists($class) ? (new \ReflectionClass($class))->getShortName() : 'not found', $asked)]);
            PHP;
        $expected = [['App\Modules\Shop\Odd\Moved', 'App\Modules\Shop\Tables'], ['Rows', 'Moved', 'Tables', 'Plain']];

        self::assertSame($expected, $this->php($ask, false), 'walked');
        $this->seal();
        self::assertSame($expected, $this->php($ask, true), 'sealed');
    }

    /** A host builds one image and mounts each customer's app into it: a map that does not know the app must not hide it. */
    #[Test]
    #[TestWith(['modules/Shop/src/', 'App\Modules\Shop'])]
    #[TestWith(['', 'App'])]
    public function code_of_the_project_added_changed_or_removed_after_the_build_is_read(string $directory, string $namespace): void
    {
        $this->seal();
        $this->project($directory . 'Page.php', $namespace, '#[\Semitexa\Sealed\Mark] final class Page {}');
        $this->project($directory . 'Torn.php', $namespace, '#[\Semitexa\Sealed\Mark] final class Torn extends Missing {}');
        $added = $this->start(true);
        self::assertSame(['Face', 'Other', 'Page', 'Part', 'Plain'], self::sorted($added['mark']));
        self::assertStringContainsString('other code in src/, PHP or packages', implode("\n", $added['warnings']));

        $this->seal();
        $sealed = $this->start(true);
        self::assertSame(['Face', 'Other', 'Page', 'Part', 'Plain'], self::sorted($sealed['mark']));
        self::assertSame(['Broken', 'Torn'], self::sorted($sealed['loadedOrBroken']), 'the map knows what it was made with');

        $this->project($directory . 'Page.php', $namespace, '#[\Semitexa\Sealed\Mark] final class Shelf {}');
        self::assertSame(['Face', 'Other', 'Part', 'Plain', 'Shelf'], self::sorted($this->start(true)['mark']), 'the same file with another class');

        unlink($this->root . '/src/' . $directory . 'Page.php');
        unlink($this->root . '/src/' . $directory . 'Torn.php');
        $walked = $this->start(false);
        self::assertSame(['Face', 'Other', 'Part', 'Plain'], self::sorted($walked['mark']));
        self::assertSame(array_diff_key($walked, ['warnings' => 1]), array_diff_key($this->start(true), ['warnings' => 1]), 'nothing of it is left');
    }

    /** A directory that may be listed and not entered: what its names are of is not known. */
    #[Test]
    public function a_directory_that_cannot_be_entered_is_not_sealed(): void
    {
        $this->project('Listed/Feature.php', 'App\Listed', 'final class Feature {}');
        $listed = $this->root . '/src/Listed';
        chmod($listed, 0o444);
        try {
            self::assertSame(is_executable($listed) ? 'sealed' : "{$listed} cannot be read", $this->sealing());
        } finally {
            chmod($listed, 0o755);
        }
    }

    /** Composer takes a class by its name from a directory that a walk cannot list. */
    #[Test]
    public function a_directory_that_cannot_be_read_may_hold_any_class(): void
    {
        $this->source('Carrier', 'if (class_exists(\App\Hidden\Feature::class)) { #[Mark] final class Carrier {} } else { final class Carrier {} }');
        $this->seal();
        $this->project('Hidden/Feature.php', 'App\Hidden', 'final class Feature {}');
        $hidden = $this->root . '/src/Hidden';
        chmod($hidden, 0o311);
        try {
            self::assertSame(['Carrier', 'Face', 'Other', 'Part', 'Plain'], self::sorted($this->start(false)['mark']));
            $start = $this->start(true);
            self::assertSame(['Carrier', 'Face', 'Other', 'Part', 'Plain'], self::sorted($start['mark']));
            // Nothing is hidden from root, for whom the file is one more.
            self::assertStringContainsString(is_readable($hidden) ? 'other code in src/' : "so the code is walked: {$hidden} cannot be read", implode("\n", $start['warnings']));
            self::assertSame(is_readable($hidden) ? 'sealed' : "{$hidden} cannot be read", $this->sealing(), 'and there is no sealing it');
        } finally {
            chmod($hidden, 0o755);
        }
    }

    /** A file nobody could read at the build and at the start is not known to be the same. */
    #[Test]
    public function a_file_that_cannot_be_read_is_not_sealed(): void
    {
        $this->seal();
        $this->project('Locked.inc', 'App', 'final class Locked {}');
        $locked = $this->root . '/src/Locked.inc';
        chmod($locked, 0);
        try {
            $open = is_readable($locked); // to root it is
            self::assertStringContainsString($open ? 'other code in src/' : "so the code is walked: {$locked} cannot be read", implode("\n", $this->start(true)['warnings']));
            self::assertSame($open ? 'sealed' : "{$locked} cannot be read", $this->sealing());
        } finally {
            chmod($locked, 0o644);
        }
    }

    /** Composer's class map has classes of three kinds of files, some files are loaded at once whatever their name, and a module says where its classes are. */
    #[Test]
    public function every_file_composer_can_take_a_class_from_is_looked_at(): void
    {
        file_put_contents($this->root . '/vendor/composer/autoload_classmap.php', '<?php $src = dirname(__DIR__, 2) . "/src"; return ["App\\\\Old" => $src . "/Old.inc", "App\\\\Hack" => $src . "/Hack.hh"];');
        file_put_contents($this->root . '/vendor/composer/autoload_files.php', '<?php return ["one" => dirname(__DIR__, 2) . "/src/boot.phtml"];');
        $this->source('Booted', 'if (class_exists(\App\Boot::class, false)) { #[Mark] final class Booted {} } else { final class Booted {} }');
        $this->project('Old.inc', 'App', 'final class Old {}');
        $this->project('Hack.hh', 'App', 'final class Hack {}');
        $this->project('boot.phtml', 'App', '');
        $this->seal();
        $marked = ['Face', 'Other', 'Part', 'Plain'];
        self::assertSame($marked, self::sorted($this->start(true)['mark']));

        foreach ([
            'Old' => ['Old.inc', '#[\Semitexa\Sealed\Mark] final class Old {}'],
            'Hack' => ['Hack.hh', '#[\Semitexa\Sealed\Mark] final class Hack {}'],
            'Booted' => ['boot.phtml', 'final class Boot {}'],
        ] as $found => [$file, $code]) {
            $this->project($file, 'App', $code);
            $marked[] = $found;
            self::assertSame(self::sorted($marked), self::sorted($this->start(false)['mark']));
            self::assertSame(self::sorted($marked), self::sorted($this->start(true)['mark']), $file);
            $this->seal();
        }

        self::assertSame('read', $this->php('echo json_encode(\Semitexa\Core\Discovery\SealedCodeMap::current() === null ? "walked" : "read");', true), 'the map just sealed fits');
        file_put_contents($this->root . '/src/modules/composer.json', '{}');
        self::assertStringContainsString('other code in src/', implode("\n", $this->start(true)['warnings']));
    }

    /** Composer goes through a link to a directory, which a walk does not. */
    #[Test]
    public function a_link_leads_to_code_as_well(): void
    {
        $this->source('Carrier', 'if (class_exists(\App\Shared\Feature::class)) { #[Mark] final class Carrier {} } else { final class Carrier {} }');
        mkdir($this->root . '/shared');
        file_put_contents($this->root . '/shared/Feature.php', "<?php\nnamespace App\\Shared;\nfinal class Feature {}\n");
        symlink($this->root . '/src', $this->root . '/shared/round');
        symlink($this->root . '/shared', $this->root . '/src/Elsewhere');
        try {
            $this->seal();
            self::assertSame(['Face', 'Other', 'Part', 'Plain'], self::sorted($this->start(true)['mark']));

            symlink($this->root . '/shared', $this->root . '/src/Shared');
            self::assertSame(['Carrier', 'Face', 'Other', 'Part', 'Plain'], self::sorted($this->start(false)['mark']));
            self::assertSame(['Carrier', 'Face', 'Other', 'Part', 'Plain'], self::sorted($this->start(true)['mark']), 'one more link to the same files');

            $this->seal();
            file_put_contents($this->root . '/shared/Feature.php', "<?php\n");
            self::assertSame(['Face', 'Other', 'Part', 'Plain'], self::sorted($this->start(false)['mark']));
            self::assertSame(['Face', 'Other', 'Part', 'Plain'], self::sorted($this->start(true)['mark']), 'another file behind the link');
        } finally {
            array_map(unlink(...), array_filter([$this->root . '/shared/round', $this->root . '/src/Elsewhere', $this->root . '/src/Shared'], is_link(...)));
        }
    }

    /** The same file elsewhere: the map must not send PHP to where the link led when the image was built. */
    #[Test]
    public function a_class_beside_another_loads_through_the_link_to_their_file(): void
    {
        $code = "<?php\nnamespace App;\n#[\Semitexa\Sealed\Mark] final class Tables {}\nfinal class Rows {}\n";
        foreach (['one', 'two'] as $at) {
            mkdir($this->root . '/' . $at);
            file_put_contents($this->root . '/' . $at . '/Tables.php', $code);
        }
        $link = $this->root . '/src/Tables.php';
        symlink($this->root . '/one/Tables.php', $link);
        try {
            $this->seal();
            unlink($link);
            symlink($this->root . '/two/Tables.php', $link);
            unlink($this->root . '/one/Tables.php');

            self::assertSame(['read', $this->root . '/two/Tables.php'], $this->php(<<<'PHP'
                $map = \Semitexa\Core\Discovery\SealedCodeMap::current();
                echo json_encode([$map === null ? 'walked' : 'read', class_exists('App\Rows') ? (new \ReflectionClass('App\Rows'))->getFileName() : 'not found']);
                PHP, true));
        } finally {
            unlink($link);
        }
    }

    /** A pipe answers nobody who reads it: with a source file's name it must hold up neither the seal nor a start. */
    #[Test]
    public function what_is_no_regular_file_is_not_read(): void
    {
        self::assertTrue(posix_mkfifo($this->root . '/src/Pipe.php', 0o644));

        self::assertSame('read', $this->php(<<<'PHP'
            pcntl_alarm(30);
            \Semitexa\Core\Discovery\SealedCodeMap::seal(getcwd());
            \Semitexa\Core\Discovery\SealedCodeMap::forget();
            echo json_encode(\Semitexa\Core\Discovery\SealedCodeMap::current() === null ? 'walked' : 'read');
            PHP, true));
    }

    /** Composer names a directory in a module, and the host puts a link there or above it. */
    #[Test]
    #[TestWith(['Shop', 'packages/shop', 'Shop/src'])]
    #[TestWith(['Shop/src', 'packages/shop/src', 'Shop/src'])]
    #[TestWith(['Shop/src/Extra', 'packages/shop/src', 'Shop/src/Extra'])]
    public function a_module_linked_in_after_the_build_is_found(string $link, string $target, string $mapped): void
    {
        $this->mapped(['App\\Modules\\Shop\\' => 'src/modules/' . $mapped]);
        mkdir($this->root . '/packages/shop/src', 0o755, true);
        file_put_contents($this->root . '/packages/shop/src/Page.php', "<?php\nnamespace App\Modules\Shop;\n#[\Semitexa\Sealed\Mark] final class Page {}\n");
        @mkdir(dirname($this->root . '/src/modules/' . $link), 0o755, true);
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
        file_put_contents($this->root . "/packages/sealed/src/{$class}.php", "<?php\nnamespace Semitexa\\Sealed;\n{$code}\n");
    }

    /** @param non-empty-string $path in src/ */
    private function project(string $path, string $namespace, string $code): void
    {
        $file = $this->root . '/src/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o755, true);
        }
        file_put_contents($file, "<?php\n" . ($namespace === '' ? '' : "namespace {$namespace};\n") . "{$code}\n");
    }

    /**
     * The package, and the project's own code, spelled as Composer spells them: a walk takes a path by how it begins.
     *
     * @param array<string, string> $project namespace => directory
     */
    private function mapped(array $project): void
    {
        file_put_contents($this->root . '/vendor/composer/autoload_psr4.php', '<?php return array_map(static fn (string $directory): array => [dirname(__DIR__, 2) . "/" . $directory], '
            . var_export($project + ['Semitexa\\Sealed\\' => 'packages/sealed/src'], true) . ');');
    }

    // verify:accept-test-change the second map, of the packages alone, left the code by the stop rule of core#348, and its cases with it
    private function seal(): void
    {
        self::assertSame('sealed', $this->php('\Semitexa\Core\Discovery\SealedCodeMap::seal(getcwd()); echo json_encode("sealed");', true));
        self::assertFileExists($this->root . '/' . SealedCodeMap::RELATIVE_FILE);
    }

    /** What sealing says, "sealed" or why not. */
    private function sealing(): mixed
    {
        return $this->php('try { \Semitexa\Core\Discovery\SealedCodeMap::seal(getcwd()); $said = "sealed"; } catch (\RuntimeException $refused) { $said = $refused->getMessage(); } echo json_encode($said);', true);
    }

    /**
     * @param array<string, string> $env
     *
     * @return array{mark: list<string>, kind: list<string>, gone: list<string>, named: list<string>, unloadable: array<string, string>, warnings: list<string>, loadedOrBroken: list<string>, map: array<string, string>}
     */
    private function start(bool $sealed, array $env = []): array
    {
        /** @var array{mark: list<string>, kind: list<string>, gone: list<string>, named: list<string>, unloadable: array<string, string>, warnings: list<string>, loadedOrBroken: list<string>, map: array<string, string>} $answers */
        $answers = $this->php(<<<'PHP'
            $short = static fn (array $classes): array => array_map(static fn (string $class): string => substr((string) strrchr($class, "\\"), 1), $classes);
            $d = new \Semitexa\Core\Discovery\ClassDiscovery();
            $answers = [
                'map' => $d->getClassMap(),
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
        $process = proc_open(
            [PHP_BINARY, '-r', 'require ' . var_export($this->root . '/vendor/autoload.php', true) . '; ' . $code],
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
