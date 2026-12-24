<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Discovery;

use PHPUnit\Framework\Attributes\DataProvider;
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
        self::assertStringContainsString('other PHP or packages', implode("\n", $start['warnings']), 'a slow start says why');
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
        self::assertStringContainsString('semitexa_package_map.php: the packages alone', $said);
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

    /**
     * A host builds one image and mounts each customer's app into it: the app is read, the packages are not.
     *
     * @param array<string, string> $classMap what Composer lists by name after `dump-autoload --optimize`
     */
    #[Test]
    #[TestWith([[]])]
    #[TestWith([['Semitexa\\Sealed\\Plain' => 'packages/sealed/src/Plain.php', 'App\\Kernel' => 'src/Kernel.php', 'Semitexa\\Sealed\\Bare' => 'packages/sealed/src/Bare.php', 'App\\Gone' => 'src/Gone.php']])]
    public function code_of_the_project_mounted_after_the_build_is_read_alone(array $classMap): void
    {
        $this->mapped(['App\\Registry\\Contracts\\' => 'src/registry', 'App\\' => 'src']);
        file_put_contents($this->root . '/vendor/composer/autoload_classmap.php', '<?php $base = dirname(__DIR__, 2); return array_map(static fn (string $file): string => $base . "/" . $file, ' . var_export($classMap, true) . ');');
        $this->seal();
        $this->project('Kernel.php', 'App', '#[\Semitexa\Sealed\Mark] final class Kernel {}');
        $this->project('registry/Table.php', 'App\Registry\Contracts', '#[\Semitexa\Sealed\Mark] final class Table {}');
        $this->project('modules/Shop/src/Page.php', 'App\Modules\Shop', '#[\Semitexa\Sealed\Mark] final class Page {}');
        $this->project('modules/Shop/src/Shelf.php', 'App\Modules\Shop', 'final class Shelf {}');
        $this->project('modules/Shop/src/Torn.php', 'App\Modules\Shop', '#[\Semitexa\Sealed\Mark] final class Torn extends Missing {}');

        $walked = $this->start(false);
        self::assertSame(['Face', 'Kernel', 'Other', 'Page', 'Part', 'Plain', 'Table'], self::sorted($walked['mark']));
        $mounted = $this->start(true);

        self::assertSame(array_diff_key($walked, ['loadedOrBroken' => 1]), array_diff_key($mounted, ['loadedOrBroken' => 1]), 'the same answers in the same order, and the same warnings');
        self::assertSame(['Broken', 'Kernel', 'Page', 'Shelf', 'Table', 'Torn'], self::sorted($mounted['loadedOrBroken']), 'no class of a package was loaded');
        $this->source('Later', '#[Mark] final class Later {}');
        self::assertSame($mounted, $this->start(true), 'nor any directory of one read');
    }

    /** By the time a walk comes to the app, the packages are loaded: PHP has their every class, under a name in any case. */
    #[Test]
    public function a_mounted_class_finds_what_a_walk_has_loaded_of_the_packages(): void
    {
        $this->source('Tools', "final class Tools {}\nclass Tool {}");
        $this->seal();
        $this->project('Uses.php', 'App', '#[\Semitexa\Sealed\mark] final class Uses extends \Semitexa\Sealed\Tool {}');
        $this->project('Task.php', 'App', '#[\semitexa\sealed\MARK] final class Task {}');

        $walked = $this->start(false);
        self::assertSame(['Face', 'Other', 'Part', 'Plain', 'Task', 'Uses'], self::sorted($walked['kind']));
        self::assertSame(['Broken'], array_keys($walked['unloadable']));
        self::assertSame(array_diff_key($walked, ['loadedOrBroken' => 1]), array_diff_key($this->start(true), ['loadedOrBroken' => 1]));
    }

    #[Test]
    public function code_of_the_project_changed_or_removed_after_the_build_is_read_again(): void
    {
        $this->project('modules/Shop/src/Page.php', 'App\Modules\Shop', '#[\Semitexa\Sealed\Mark] final class Page {}');
        $this->project('modules/Shop/src/Torn.php', 'App\Modules\Shop', '#[\Semitexa\Sealed\Mark] final class Torn extends Missing {}');
        $this->seal();
        $sealed = $this->start(true);
        self::assertSame(['Face', 'Other', 'Page', 'Part', 'Plain'], self::sorted($sealed['mark']));
        self::assertSame(['Broken', 'Torn'], self::sorted($sealed['loadedOrBroken']), 'the map knows what it was made with');

        $this->project('modules/Shop/src/Page.php', 'App\Modules\Shop', '#[\Semitexa\Sealed\Mark] final class Shelf {}');
        self::assertSame(['Face', 'Other', 'Part', 'Plain', 'Shelf'], self::sorted($this->start(true)['mark']), 'the same file with another class');

        unlink($this->root . '/src/modules/Shop/src/Page.php');
        unlink($this->root . '/src/modules/Shop/src/Torn.php');
        $walked = $this->start(false);
        self::assertSame(['Face', 'Other', 'Part', 'Plain'], self::sorted($walked['mark']));
        self::assertSame(array_diff_key($walked, ['loadedOrBroken' => 1]), array_diff_key($this->start(true), ['loadedOrBroken' => 1]), 'nothing of it is left');
    }

    /**
     * What is true of a package can depend on the project through the name of a class. Whatever is mounted, the answers are those of a walk.
     *
     * @param array{non-empty-string, string, string}|null $before what is in src/ at the build: path, namespace, code
     * @param array{non-empty-string, string, string}|null $after  what is mounted there instead
     * @param list<string>                       $marked
     * @param list<string>                       $ofKind
     * @param string|null                        $says   why everything was walked; null where the map of the packages holds
     */
    #[Test]
    #[DataProvider('codeThatChangesAPackage')]
    public function code_of_the_project_that_changes_what_is_true_of_a_package_is_noticed(string $package, ?array $before, ?array $after, array $marked, array $ofKind, ?string $says): void
    {
        $this->mapped(['App\\' => 'src', '' => 'src/global'], 'src/front');
        $this->source('Carrier', $package);
        unlink($this->root . '/packages/sealed/src/Broken.php'); // what never loads is another test's
        if ($before !== null) {
            $this->project(...$before);
        }
        $this->seal();
        self::assertSame([], array_filter($this->start(true)['warnings'], static fn (string $warning): bool => str_contains($warning, 'is walked')), 'read as it was made');
        if ($before !== null) {
            unlink($this->root . '/src/' . $before[0]);
        }
        if ($after !== null) {
            $this->project(...$after);
        }

        $walked = $this->start(false);
        self::assertSame([$marked, $ofKind], [self::sorted($walked['mark']), self::sorted($walked['kind'])]);
        $mounted = $this->start(true);
        $but = ['warnings' => 1] + ($says === null ? ['loadedOrBroken' => 1] : []);
        self::assertSame(array_diff_key($walked, $but), array_diff_key($mounted, $but));
        self::assertSame($says === null ? [] : [$says], array_map(
            fn (string $warning): string => str_replace([$this->root . '/', 'SEMITEXA_SEALED_CODE=1 and '], '', explode(', so the code is walked', $warning)[0]),
            array_values(array_diff($mounted['warnings'], $walked['warnings'])),
        ));
    }

    /** @return iterable<string, array{string, array{non-empty-string, string, string}|null, array{non-empty-string, string, string}|null, list<string>, list<string>, string|null}> */
    public static function codeThatChangesAPackage(): iterable
    {
        $all = ['Carrier', 'Face', 'Other', 'Part', 'Plain'];
        $others = ['Face', 'Other', 'Part', 'Plain'];
        $marked = '#[Mark] final class Carrier {}';
        $used = 'there is no vendor/composer/semitexa_package_map.php';
        $declares = static fn (string $file, string $class): string => "src/{$file} declares {$class}, which the packages have or ask for";
        $kind = "#[\\Attribute]\nfinal class Job extends \\Semitexa\\Sealed\\Kind {}";

        $front = ['front/Plain.php', 'Semitexa\\Sealed', 'final class Plain {}'];
        yield 'a class in front of the one of a package' => [$marked, null, $front, ['Carrier', 'Face', 'Other', 'Part'], ['Carrier', 'Face', 'Other', 'Part'], $declares('front/Plain.php', 'Semitexa\\Sealed\\Plain')];
        yield 'the class of a package in sight again' => [$marked, $front, null, $all, $all, $used];
        yield 'a class of a package in another case' => [$marked, null, ['front/x.php', 'Semitexa\\Sealed', 'final class plain {}'], ['Carrier', 'Face', 'Other', 'Part'], ['Carrier', 'Face', 'Other', 'Part'], $declares('front/x.php', 'Semitexa\\Sealed\\plain')];

        $job = ['Job.php', 'App', $kind];
        yield 'an attribute a package carries' => ['#[\\App\\Job] final class Carrier {}', null, $job, $others, $all, $declares('Job.php', 'App\\Job')];
        yield 'an attribute in a file of another name' => ['#[\\App\\Job] final class Carrier {}', null, ['Jobs.php', 'App', "final class Jobs {}\n{$kind}"], $others, $all, $declares('Jobs.php', 'App\\Job')];
        yield 'an attribute below a comment that ends in the word' => ['#[\\App\\Job] final class Carrier {}', null, ['Job.php', 'App', "#[\\Attribute]\n// the job class\nclass Job extends \\Semitexa\\Sealed\\Kind {}"], $others, $all, $declares('Job.php', 'App\\Job')];
        yield 'an attribute under a second name' => ['#[\\App\\Job] final class Carrier {}', null, ['Task.php', 'App', "#[\\Attribute]\nfinal class Task extends \\Semitexa\\Sealed\\Kind {}\nclass_alias(Task::class, 'App\\Job');"], $others, $all, 'src/Task.php may declare any class (class_alias)'];
        yield 'another attribute of that name' => ['#[\\App\\Job] final class Carrier {}', ['Job.php', 'App', "#[\\Attribute]\nfinal class Job {}"], $job, $others, $all, $used];
        yield 'an attribute in another case' => ['#[\\app\\job] final class Carrier {}', null, $job, $others, $all, $declares('Job.php', 'App\\Job')];
        yield 'an attribute in another case, gone' => ['#[\\app\\job] final class Carrier {}', $job, null, $others, $others, null];

        yield 'no parent for a class of a package' => ['#[Mark] final class Carrier extends \\App\\Base {}', ['Base.php', 'App', "final class Helper {}\nclass Base {}"], null, $others, $others, $used];
        yield 'no parent, and it did not load' => ['#[Mark] final class Carrier extends \\App\\Base {}', ['Base.php', 'App', 'class Base extends Missing {}'], null, $others, $others, $used];
        yield 'no parent, and it was in a file of another name' => ['#[Mark] final class Carrier extends \\App\\Base {}', ['Bases.php', 'App', "final class Bases {}\nclass Base {}"], null, $others, $others, null];

        $asks = 'if (class_exists(\\App\\Feature::class)) { final class Carrier {} } else { #[Mark] final class Carrier {} }';
        $feature = ['Feature.php', 'App', 'final class Feature {}'];
        yield 'a class a package asks for' => [$asks, null, $feature, $others, $others, $declares('Feature.php', 'App\\Feature')];
        yield 'a class a package asked for' => [$asks, $feature, null, $all, $all, $used];
        yield 'a class a package asks for, in a comment' => [$asks, null, ['Notes.php', 'App', "// the class Feature is not here\nfinal class Notes {}"], $all, $all, $declares('Notes.php', 'App\\Feature')];
        yield 'a class of no namespace, below a comment that has the word' => ['if (class_exists(\\Feature::class)) { final class Carrier {} } else { #[Mark] final class Carrier {} }', null, ['global/Feature.php', '', "// no namespace here\nfinal class Feature {}"], $others, $others, $declares('global/Feature.php', 'Feature')];
        yield 'nothing a package knows of' => [$asks, null, ['Page.php', 'App', 'final class Page {}'], $all, $all, null];
    }

    /**
     * Composer loads its `files` before anyone can listen: what they declare is there, and what they ask for is not said again.
     *
     * @param array{non-empty-string, string, string} $before
     * @param array{non-empty-string, string, string} $after
     * @param list<string>                            $marked
     */
    #[Test]
    #[TestWith(['src/helpers.php', ['helpers.php', 'App', 'final class Feature {}'], ['helpers.php', 'App', 'function helper(): void {}'], ['Face', 'Other', 'Part', 'Plain'], 'semitexa_package_map.php, so the code is walked'])]
    #[TestWith(['packages/sealed/src/Carrier.php', ['Page.php', 'App', 'final class Page {}'], ['Feature.php', 'App', 'final class Feature {}'], ['Carrier', 'Face', 'Other', 'Part', 'Plain'], 'src/Feature.php declares App\\Feature, which the packages have or ask for'])]
    public function a_file_composer_loads_at_once_counts_as_well(string $file, array $before, array $after, array $marked, string $says): void
    {
        $this->mapped(['App\\' => 'src']);
        $this->source('Carrier', 'if (class_exists(\App\Feature::class)) { #[Mark] final class Carrier {} } else { final class Carrier {} }');
        file_put_contents($this->root . '/vendor/autoload.php', str_replace('return $loader;', 'require_once ' . var_export($this->root . '/' . $file, true) . '; return $loader;', (string) file_get_contents($this->root . '/vendor/autoload.php')));
        $this->project(...$before);
        $this->seal();
        $this->project(...$after);

        self::assertSame($marked, self::sorted($this->start(false)['mark']));
        $mounted = $this->start(true);
        self::assertSame($marked, self::sorted($mounted['mark']));
        self::assertStringContainsString($says, implode("\n", $mounted['warnings']));
    }

    /**
     * What a package makes of the project without asking for a class cannot be heard. With the project there is, it
     * shows: a walk comes to the longer namespace first, so this module is loaded before the packages.
     */
    #[Test]
    #[TestWith(['class_exists(\App\Modules\Warehouse\Feature::class, false)'])]
    #[TestWith(['function_exists(\'App\Modules\Warehouse\helper\')'])]
    public function packages_that_are_not_the_same_alone_get_no_map(string $asks): void
    {
        $this->mapped(['App\Modules\Warehouse\\' => 'src/modules/Warehouse/src']);
        $this->source('Carrier', "if ({$asks}) { final class Carrier {} } else { #[Mark] final class Carrier {} }");
        $this->project('modules/Warehouse/src/Feature.php', 'App\Modules\Warehouse', "final class Feature {}\nfunction helper(): void {}");
        self::assertSame('Semitexa\Sealed\Carrier is not the same without src/, and src/ declares nothing the packages ask for.', $this->seal());
        $this->project('modules/Warehouse/src/Page.php', 'App\Modules\Warehouse', '#[\Semitexa\Sealed\Mark] final class Page {}');

        self::assertSame(['Face', 'Other', 'Page', 'Part', 'Plain'], self::sorted($this->start(false)['mark']));
        self::assertSame(['Face', 'Other', 'Page', 'Part', 'Plain'], self::sorted($this->start(true)['mark']));
    }

    /** A walk does not find what is in a file or a directory it cannot read. Composer takes a class by its name from a directory that cannot be listed. */
    #[Test]
    public function what_cannot_be_read_may_declare_anything(): void
    {
        $this->mapped(['App\\' => 'src']);
        $this->source('Carrier', 'if (class_exists(\App\Hidden\Feature::class)) { #[Mark] final class Carrier {} } else { final class Carrier {} }');
        $this->seal();
        self::assertFileExists($this->root . '/vendor/composer/semitexa_package_map.php');
        foreach (['Page.php' => ['App', 0o644], 'Hidden/Feature.php' => ['App\Hidden', 0o755]] as $name => [$namespace, $mode]) {
            $this->project($name, $namespace, '#[\Semitexa\Sealed\Mark] final class ' . basename($name, '.php') . ' {}');
            $closed = $this->root . '/src/' . strtok($name, '/');
            chmod($closed, $mode & 0o311);
            try {
                $start = $this->start(true);
                self::assertSame(self::sorted($this->start(false)['mark']), self::sorted($start['mark']), $name);
                self::assertSame(is_readable($closed) ? 0 : 1, substr_count(implode("\n", $start['warnings']), "{$closed} cannot be read, so the code is walked"));
                $this->seal();
                self::assertSame(is_readable($closed) || is_file($closed), is_file($this->root . '/vendor/composer/semitexa_package_map.php'), $name);
            } finally {
                chmod($closed, $mode);
                unlink($this->root . '/src/' . $name);
            }
        }
    }

    /** Composer's class map has classes of .inc files too, and its loader goes through links, which a walk does not. */
    #[Test]
    public function every_file_composer_can_take_a_class_from_is_looked_at(): void
    {
        $this->mapped(['App\\' => 'src']);
        file_put_contents($this->root . '/vendor/composer/autoload_classmap.php', '<?php return ["App\\\\Old" => dirname(__DIR__, 2) . "/src/Old.inc"];');
        $this->source('Carrier', 'if (class_exists(\App\Shared\Feature::class)) { #[Mark] final class Carrier {} } else { final class Carrier {} }');
        $this->project('Old.inc', 'App', '#[\Semitexa\Sealed\Mark] final class Old {}');
        mkdir($this->root . '/shared');
        file_put_contents($this->root . '/shared/Feature.php', "<?php\nnamespace App\\Shared;\nfinal class Feature {}\n");
        $this->seal();
        self::assertSame(['Face', 'Old', 'Other', 'Part', 'Plain'], self::sorted($this->start(true)['mark']));

        $this->project('Old.inc', 'App', 'final class Old {}');
        self::assertSame(['Face', 'Other', 'Part', 'Plain'], self::sorted($this->start(false)['mark']));
        self::assertSame(['Face', 'Other', 'Part', 'Plain'], self::sorted($this->start(true)['mark']), 'the file has another ending');

        symlink($this->root . '/shared', $this->root . '/src/Shared');
        symlink($this->root . '/src', $this->root . '/shared/round');
        try {
            self::assertSame(['Carrier', 'Face', 'Other', 'Part', 'Plain'], self::sorted($this->start(false)['mark']));
            $linked = $this->start(true);
            self::assertSame(['Carrier', 'Face', 'Other', 'Part', 'Plain'], self::sorted($linked['mark']), 'the file is behind a link');
            self::assertStringContainsString('src/Shared/Feature.php declares App\Shared\Feature', implode("\n", $linked['warnings']));
            $this->seal();
            unlink($this->root . '/shared/Feature.php');
            self::assertSame(['Face', 'Other', 'Part', 'Plain'], self::sorted($this->start(false)['mark']));
            self::assertSame(['Face', 'Other', 'Part', 'Plain'], self::sorted($this->start(true)['mark']), 'it was there when the packages were read');
        } finally {
            unlink($this->root . '/shared/round');
            unlink($this->root . '/src/Shared');
        }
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
     * @param string                ...$front directories of the project mapped to the package's namespace before its own
     */
    private function mapped(array $project, string ...$front): void
    {
        $mapped = array_map(static fn (string $directory): array => [$directory], $project) + ['Semitexa\\Sealed\\' => [...$front, 'packages/sealed/src']];
        file_put_contents($this->root . '/vendor/composer/autoload_psr4.php', '<?php $base = dirname(__DIR__, 2); return array_map(static fn (array $directories): array => array_map(static fn (string $directory): string => $base . "/" . $directory, $directories), '
            . var_export($mapped, true) . ');');
    }

    /** @return string|null why there is no map of the packages alone */
    private function seal(): ?string
    {
        $why = $this->php('\Semitexa\Core\Discovery\SealedCodeMap::seal(getcwd()); echo json_encode(\Semitexa\Core\Discovery\SealedCodeMap::sealPackages(getcwd()));', true);
        self::assertFileExists($this->root . '/' . SealedCodeMap::RELATIVE_FILE);
        if ($why !== null) {
            self::assertIsString($why);
            self::assertMatchesRegularExpression('~^' . preg_quote($this->root, '~') . '/src/[\w/]+(\.php is loaded with the packages| cannot be read)\.$|^Semitexa.Sealed.\w+ is not the same without src/~', $why);
        }
        self::assertSame($why === null, is_file($this->root . '/' . SealedCodeMap::PACKAGES_FILE));

        return $why;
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
