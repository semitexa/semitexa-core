<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Discovery;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Discovery\BootDiagnostics;
use Semitexa\Core\Discovery\BootWarning;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Discovery\SealedCodeMap;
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

    /** Whether a sealed map loads classes in this process: discovery made anew forgets it, its loader too. */
    private bool $sealed = false;

    /** @var list<array{\Composer\Autoload\ClassLoader, array<string, mixed>}> discovery adds the project's prefixes to Composer's loader */
    private array $loaders = [];

    protected function setUp(): void
    {
        $this->sealed = in_array([SealedCodeMap::class, 'load'], spl_autoload_functions(), true);
        $this->state = [StaticState::snapshot(ClassDiscovery::class), StaticState::snapshot(ProjectRoot::class), StaticState::snapshot(SealedCodeMap::class), StaticState::snapshot(BootDiagnostics::class)];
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
        if ($this->sealed) {
            // A private method: registered from inside its class, as the map itself does it.
            (\Closure::bind(static fn (): bool => spl_autoload_register([SealedCodeMap::class, 'load']), null, SealedCodeMap::class))();
        }
        foreach ($this->loaders as [$loader, $state]) {
            foreach ($state as $of => $value) {
                (new \ReflectionProperty($loader, $of))->setValue($loader, $value);
            }
        }
        exec('rm -rf ' . escapeshellarg(dirname($this->elsewhere)));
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
            'App\\Stranger\\Too\\' => 'src/../../elsewhere/other',
        ]));
    }

    /** A link does not make a test's fixture a part of the application, nor the whole project a part of one module. */
    #[Test]
    public function neither_tests_nor_the_project_itself_come_in_through_a_link(): void
    {
        $this->command('Own', $this->root . '/src/own');
        $this->command('Fixture', $this->elsewhere . '/tests/Fixtures');
        $this->command('InPackage', $this->root . '/packages/one/tests/Fixtures');
        $this->command('Deep', $this->elsewhere . '/src');
        $this->command('Library', $this->root . '/vendor/other/library');
        symlink($this->elsewhere . '/src', $this->root . '/src/modules/' . $this->module);
        symlink($this->elsewhere . '/tests/Fixtures', $this->root . '/src/modules/Fixtures');
        symlink($this->root . '/packages/one/tests/Fixtures', $this->root . '/src/shown');
        // One file of theirs, where nothing about its path says so.
        symlink($this->root . '/packages/one/tests/Fixtures/InPackage.php', $this->elsewhere . '/src/InPackage.php');
        symlink($this->elsewhere . '/tests/Fixtures/Fixture.php', $this->elsewhere . '/src/Fixture.php');
        // And the other way round: among the tests, leading out of them.
        $this->command('Lent', $this->elsewhere . '/lent');
        mkdir($this->root . '/src/own/tests');
        symlink($this->elsewhere . '/lent/Lent.php', $this->root . '/src/own/tests/Lent.php');
        symlink($this->elsewhere . '/tests', $this->root . '/src/modules/Tests');
        symlink($this->elsewhere . '/lent/Lent.php', $this->elsewhere . '/tests/Lent.php');
        symlink($this->elsewhere . '/lent/Lent.php', $this->elsewhere . '/tests/Fixtures/Lent.php');
        symlink($this->root, $this->root . '/src/modules/Up');
        symlink(dirname($this->root), $this->root . '/src/modules/Higher');
        BootDiagnostics::begin();

        self::assertEqualsCanonicalizing(["App\\Modules\\{$this->module}\\Own", "App\\Modules\\{$this->module}\\Deep"], $this->found([
            'App\\Modules\\' => 'src',
            'App\\Fixtures\\' => 'src/modules/Fixtures',
            'App\\Shown\\' => 'src/shown', // the project's by where it is, and a test's by that too
            'App\\Up\\' => 'src/modules/Up',
            'App\\Higher\\' => 'src/modules/Higher',
        ]));
        self::assertSame([
            "The module {$this->root}/src/modules/Fixtures leads to {$this->elsewhere}/tests/Fixtures, a directory of tests, so its classes are not found.",
            "The module {$this->root}/src/modules/Tests leads to {$this->elsewhere}/tests, a directory of tests, so its classes are not found.",
        ], array_values(array_unique(array_map(static fn (BootWarning $said): string => $said->message, BootDiagnostics::current()->getWarnings()))));
    }

    /** Review, core#361: Composer's own class map names a file by the link to it, and follows a link to a directory. */
    #[Test]
    public function a_fixture_composer_lists_by_a_link_is_a_test_s_file_and_a_linked_package_is_not(): void
    {
        $this->command('Own', $this->root . '/src/own');
        $this->command('InPackage', $this->root . '/packages/one/tests/Fixtures');
        $this->command('Fixture', $this->elsewhere . '/tests/Fixtures');
        $this->command('Library', $this->elsewhere . '/tests/library/src'); // a path repository, kept beside the project
        $this->command('LibraryFixture', $this->elsewhere . '/tests/library/tests');
        mkdir($this->root . '/vendor/other');
        symlink($this->elsewhere . '/tests/library', $this->root . '/vendor/other/library');
        symlink($this->root . '/packages/one/tests/Fixtures', $this->root . '/src/shown');
        symlink($this->elsewhere . '/tests/Fixtures/Fixture.php', $this->root . '/src/own/Fixture.php');
        $listed = ['Own' => 'src/own/Own.php', 'InPackage' => 'src/shown/InPackage.php', 'Fixture' => 'src/own/Fixture.php', 'Library' => 'vendor/other/library/src/Library.php', 'LibraryFixture' => 'vendor/other/library/tests/LibraryFixture.php'];
        $map = [];
        foreach ($listed as $name => $file) {
            $map["App\\Modules\\{$this->module}\\{$name}"] = "{$this->root}/{$file}";
        }
        file_put_contents($this->root . '/vendor/composer/autoload_classmap.php', '<?php return ' . var_export($map, true) . ';');

        self::assertEqualsCanonicalizing(["App\\Modules\\{$this->module}\\Own", "App\\Modules\\{$this->module}\\Library"], $this->found([]));
    }

    /** The directory of the modules may be a link itself, and the project is then not above what is walked. */
    #[Test]
    public function modules_kept_elsewhere_are_found_and_a_link_among_them_to_the_project_is_not_taken(): void
    {
        $kept = dirname($this->root) . '/kept';
        mkdir($kept);
        rmdir($this->root . '/src/modules');
        symlink($kept, $this->root . '/src/modules');
        symlink($this->elsewhere, $kept . '/' . $this->module);
        symlink($this->root, $kept . '/Up');
        $this->command('Deep', $this->elsewhere . '/src');
        $this->command('Library', $this->root . '/vendor/other/library');

        self::assertSame(["App\\Modules\\{$this->module}\\Deep"], $this->found(['App\\Modules\\' => 'src/modules']));
    }

    /** Where the project stands says nothing of its files, whether it is reached there or through a link. */
    #[Test]
    #[TestWith(['tests/project', 'tests/project'])]
    #[TestWith(['tests/project', 'link'])]
    #[TestWith(['kept', 'tests/link'])]
    public function a_project_that_stands_under_a_directory_of_tests_has_its_classes(string $stands, string $reached): void
    {
        $base = dirname($this->root);
        mkdir($base . '/tests');
        rename($this->root, $stands = "{$base}/{$stands}");
        $this->root = "{$base}/{$reached}";
        $stands === $this->root || symlink($stands, $this->root);
        $this->command('Own', $stands . '/src/own');
        $this->command('Fixture', $stands . '/src/own/tests');
        $this->command('Listed', $stands . '/src/listed'); // Composer's own class map is asked by the same rule
        $this->command('ListedFixture', $stands . '/packages/one/tests');
        file_put_contents($this->root . '/vendor/composer/autoload_classmap.php', '<?php return ' . var_export(["App\\Modules\\{$this->module}\\Listed" => $this->root . '/src/listed/Listed.php', "App\\Modules\\{$this->module}\\ListedFixture" => $this->root . '/packages/one/tests/ListedFixture.php'], true) . ';');

        self::assertEqualsCanonicalizing(["App\\Modules\\{$this->module}\\Own", "App\\Modules\\{$this->module}\\Listed"], $this->found(['App\\Modules\\' => 'src/own']));
    }

    /** Only a module is followed: a link deeper in, or beside the modules, leads nowhere, as it always did. */
    #[Test]
    public function no_other_link_is_entered(): void
    {
        $modules = $this->root . '/src/modules';
        $beside = dirname($this->root) . '/beside';
        foreach ([$modules . '/Own/deep', $beside, $this->root . '/src/shared', $this->root . '/src/modules-more'] as $directory) {
            mkdir($directory, 0o755, true);
        }
        foreach ([$modules . '/Own/deep/own.php', $this->elsewhere . '/src/far.php', $beside . '/beside.php', $this->root . '/outside.php', $this->root . '/src/shared/shared.php', $this->root . '/src/modules-more/more.php'] as $file) {
            touch($file);
        }
        foreach ([
            $modules . '/Linked' => $this->elsewhere,
            $modules . '/Neighbour' => $modules . '/Own/deep',
            $modules . '/Shared' => $this->root . '/src/shared',
            $modules . '/More' => $this->root . '/src/modules-more',
            $modules . '/Src' => $this->root . '/src',
            $modules . '/Nowhere' => $this->root . '/nowhere',
            $modules . '/Own/up' => $this->root,
            $modules . '/Own/beside' => $beside,
            $this->elsewhere . '/project' => $this->root,
            $this->elsewhere . '/src/back' => $this->elsewhere,
            $this->root . '/src/modules-more/Beside' => $beside,
        ] as $link => $to) {
            symlink($to, $link);
        }
        $this->at($this->root);
        BootDiagnostics::begin();
        $met = static function (string $directory): array {
            $files = array_map(static fn (\SplFileInfo $file): string => $file->getPathname(), iterator_to_array(SourceFiles::in($directory), false));
            sort($files);

            return $files;
        };

        self::assertSame([$modules . '/Linked/src/far.php', $modules . '/More/more.php', $modules . '/Own/deep/own.php', $modules . '/Shared/shared.php'], $met($modules));
        self::assertSame([$this->root . '/src/modules-more/more.php', $modules . '/Linked/src/far.php', $modules . '/Own/deep/own.php', $this->root . '/src/shared/shared.php'], $met($this->root . '/src'));
        self::assertSame([$modules . '/Linked/src/far.php'], $met($modules . '/Linked/src'), 'named by Composer: the project behind it does not come in');
        self::assertSame([$this->root . '/src/modules-more/more.php'], $met($this->root . '/src/modules-more'));
        self::assertSame([], BootDiagnostics::current()->getWarnings());
    }

    /**
     * Two links may lead to one class. The path it is known by must not depend on which the file system lists first.
     *
     * @param list<string> $order the links as they are made
     */
    #[Test]
    #[TestWith([['A', 'B', 'C']])]
    #[TestWith([['C', 'B', 'A']])]
    #[TestWith([['B', 'C', 'A']])]
    public function a_class_two_links_lead_to_is_always_known_by_the_same(array $order): void
    {
        $modules = $this->root . '/src/modules';
        $this->command('Probe', $this->elsewhere . '/src');
        $this->command('Beside', $this->elsewhere);
        foreach ($order as $name) {
            symlink($this->elsewhere . ($name === 'A' ? '/src' : ''), "{$modules}/{$name}");
        }
        $this->found(['App\\Modules\\' => 'src/modules']);
        $map = (new ClassDiscovery())->getClassMap();

        self::assertSame([$modules . '/A/Probe.php', $modules . '/B/Beside.php'], [$map["App\\Modules\\{$this->module}\\Probe"] ?? null, $map["App\\Modules\\{$this->module}\\Beside"] ?? null]);
    }

    /** Review, core#361: an application without a module's classes would start, and a sealed map made then would keep it so. */
    #[Test]
    #[TestWith(['A', 'src/modules/A was taken away while it was read'])] // the one that is walked
    #[TestWith(['B', 'src/modules/B)'])] // one whose turn is still to come
    public function a_link_taken_away_during_the_walk_is_an_error(string $gone, string $said): void
    {
        $modules = $this->root . '/src/modules';
        foreach (['A', 'B'] as $name) {
            mkdir($this->elsewhere . '/' . $name);
            touch("{$this->elsewhere}/{$name}/{$name}.php");
            symlink("{$this->elsewhere}/{$name}", "{$modules}/{$name}");
        }
        $this->at($this->root);

        $met = [];
        try {
            foreach (SourceFiles::in($modules) as $file) {
                $met[] = $file->getFilename();
                is_link("{$modules}/{$gone}") && unlink("{$modules}/{$gone}");
            }
            self::fail('the walk ended as if all of it had been read');
        } catch (\UnexpectedValueException $refused) {
            self::assertStringContainsString($said, $refused->getMessage());
        }
        self::assertSame(['A.php'], $met);
    }

    /** However Composer spells the way to it, and behind a link as well. */
    #[Test]
    #[TestWith(['src/closed'])]
    #[TestWith(['var/../src/closed'])]
    #[TestWith(['src/modules/Linked/closed'])]
    public function a_directory_that_cannot_be_read_is_an_error(string $named): void
    {
        mkdir($this->root . '/var');
        symlink($this->elsewhere, $this->root . '/src/modules/Linked');
        touch($this->root . '/src/closed'); // no directory at all: one without rights is read by root
        touch($this->elsewhere . '/closed');
        $this->at($this->root);

        $this->expectException(\UnexpectedValueException::class);
        iterator_to_array(SourceFiles::in($this->root . '/' . $named), false);
    }

    /** One that may be listed and not entered: every name in it is known and none for a file, so it looked empty. */
    #[Test]
    #[TestWith(['src/modules'])]
    #[TestWith(['src/modules/Linked'])]
    public function a_directory_that_cannot_be_entered_is_an_error(string $named): void
    {
        $this->command('Listed', $this->elsewhere . '/listed');
        symlink($this->elsewhere . '/listed', $this->root . '/src/modules/Linked');
        $this->at($this->root);
        chmod($this->elsewhere . '/listed', 0o444);
        $met = [];
        try {
            foreach (SourceFiles::in($this->root . '/' . $named) as $file) {
                $met[] = $file->getFilename();
            }
            self::assertSame([posix_geteuid(), ['Listed.php']], [0, $met], 'only root enters it all the same');
        } catch (\UnexpectedValueException $refused) {
            self::assertStringEndsWith('/src/modules/Linked cannot be entered.', $refused->getMessage());
            self::assertSame([], $met);
        } finally {
            chmod($this->elsewhere . '/listed', 0o755);
        }
    }

    /**
     * tk-discovery-passes-by-a-closed-directory: the application starts without what it could not read, as it did, and
     * the boot diagnostics name it, at every start: the index of files must not take it for one that declares nothing.
     * Once in a start, though src/open is walked twice, as a directory of Composer's own and in src.
     */
    #[Test]
    public function what_cannot_be_read_is_passed_by_and_named(): void
    {
        symlink($this->elsewhere, $this->root . '/src/modules/Linked');
        symlink('nowhere', $this->root . '/src/broken.php');
        $this->command('Open', $this->root . '/src/open');
        $this->command('Locked', $this->root . '/src/open');
        $this->command('Closed', $this->root . '/src/closed/deep');
        $this->command('Listed', $this->root . '/src/listed');
        $this->command('ListedToo', $this->root . '/src/listed');
        $this->command('Far', $this->elsewhere . '/far');
        $this->command('Shut', $this->root . '/src/open/shut');
        $rights = [$this->root . '/src/open/Locked.php' => 0, $this->root . '/src/open/shut' => 0, $this->root . '/src/closed' => 0, $this->root . '/src/listed' => 0o444, $this->root . '/src/modules/Linked/far' => 0];
        array_walk($rights, static fn (int $of, string $path): bool => chmod($path, $of));
        try {
            $byRoot = is_readable($this->root . '/src/closed'); // who may read all of it
            $all = array_map(fn (string $name): string => "App\\Modules\\{$this->module}\\{$name}", ['Open', 'Locked', 'Closed', 'Listed', 'ListedToo', 'Far', 'Shut']);
            foreach (['the first start', 'the next one'] as $start) {
                BootDiagnostics::begin();
                $found = $this->found(['App\\Modules\\' => 'src', 'App\\Open\\' => 'src/open']);
                $said = array_map(static fn (BootWarning $warning): string => "[{$warning->component}] {$warning->message}", BootDiagnostics::current()->getWarnings());

                self::assertEqualsCanonicalizing($byRoot ? $all : [$all[0]], $found, $start);
                self::assertEqualsCanonicalizing($byRoot ? [] : [
                    "[ClassDiscovery] {$this->root}/src/open/Locked.php cannot be read, so a class in it is not found.",
                    "[ClassDiscovery] {$this->root}/src/open/shut cannot be read, so the classes in it are not found.",
                    "[ClassDiscovery] {$this->root}/src/closed cannot be read, so the classes in it are not found.",
                    "[ClassDiscovery] {$this->root}/src/listed cannot be read, so the classes in it are not found.",
                    "[ClassDiscovery] {$this->root}/src/modules/Linked/far cannot be read, so the classes in it are not found.",
                ], $said, $start);
            }
        } finally {
            array_walk($rights, static fn (int $of, string $path): bool => chmod($path, 0o755));
        }
    }

    /** What is deleted while the walk is on its way has no classes to miss: an update of the code beside a start. */
    #[Test]
    public function what_was_deleted_since_it_was_listed_is_no_warning(): void
    {
        foreach (range(1, 9) as $number) {
            $this->command("One{$number}", "{$this->root}/src/own/{$number}");
        }
        $this->at($this->root);
        BootDiagnostics::begin();

        $met = [];
        foreach (SourceFiles::in($this->root . '/src/own') as $file) {
            $met[] = $file->getFilename();
            foreach (glob($this->root . '/src/own/*') ?: [] as $directory) {
                if ($directory !== $file->getPath()) {
                    exec('rm -rf ' . escapeshellarg($directory));
                }
            }
        }

        self::assertCount(1, $met);
        self::assertSame([], BootDiagnostics::current()->getWarnings());
    }

    private function at(string $root): void
    {
        (new \ReflectionProperty(ProjectRoot::class, 'root'))->setValue(null, $root);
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
        $this->at($this->root);

        return (new ClassDiscovery())->findClassesWithAttribute(AsCommand::class);
    }
}
