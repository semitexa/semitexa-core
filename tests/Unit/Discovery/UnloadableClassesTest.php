<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Discovery;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Discovery\BootDiagnostics;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Support\ProjectRoot;

/**
 * An attribute scan says which classes it could not inspect
 * (tk-discovery-reports-dropped-classes). A class whose file failed to load
 * was left out of findClassesWithAttribute() with at most a boot diagnostic,
 * which no console command reads: orm:sync finished green while a
 * #[FromTable] resource was missing from the schema. Two of the drops
 * recorded nothing at all: a class map entry whose file is gone, and one
 * whose file declares another class.
 */
final class UnloadableClassesTest extends TestCase
{
    private string $dir;

    private ?BootDiagnostics $diagnostics = null;

    protected function setUp(): void
    {
        // The scan writes boot diagnostics, a process-wide collector: this test
        // writes to its own and puts the previous one back.
        $current = new ReflectionProperty(BootDiagnostics::class, 'current');
        $this->diagnostics = $current->getValue();
        $current->setValue(null, null);
        ClassDiscovery::resetSharedCache();
        $this->dir = sys_get_temp_dir() . '/semitexa-unloadable-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(BootDiagnostics::class, 'current'))->setValue(null, $this->diagnostics);
        ClassDiscovery::resetSharedCache();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[Test]
    public function every_class_a_scan_could_not_inspect_is_named_with_why(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $broken = "Unloadable{$suffix}\\Broken";
        $elsewhere = "Unloadable{$suffix}\\Elsewhere";
        $gone = "Unloadable{$suffix}\\Gone";
        file_put_contents($this->dir . '/Broken.php', "<?php\nnamespace Unloadable{$suffix};\nfinal class Broken extends Missing{$suffix} {}\n");
        file_put_contents($this->dir . '/Elsewhere.php', "<?php\nnamespace Unloadable{$suffix};\nfinal class SomethingElse {}\n");
        self::seedSharedClassMap([
            $broken => $this->dir . '/Broken.php',
            $elsewhere => $this->dir . '/Elsewhere.php',
            $gone => $this->dir . '/Gone.php',
        ]);

        $discovery = new ClassDiscovery();
        self::assertSame([], $discovery->findClassesWithAttribute(AsService::class), 'none of them could be inspected');

        $dropped = $discovery->unloadableClasses();
        self::assertSame([$broken, $elsewhere, $gone], array_keys($dropped));
        self::assertStringStartsWith('load error: ', $dropped[$broken]);
        self::assertStringContainsString("Missing{$suffix}", $dropped[$broken]);
        self::assertSame($this->dir . '/Elsewhere.php does not declare it', $dropped[$elsewhere]);
        self::assertSame($this->dir . '/Gone.php does not exist', $dropped[$gone]);

        self::assertCount(3, BootDiagnostics::current()->getWarnings(), 'every drop is a boot diagnostic too, the two silent ones included');

        // An instance served from the shared answer still hears what it left out.
        self::assertSame($dropped, (new ClassDiscovery())->unloadableClasses());
    }

    /**
     * semitexa/testing is installed beside the application, PHPUnit only with the dev packages. On a server its classes
     * that extend one of PHPUnit cannot be loaded, and app:check called that a problem of the application. A class of the
     * application may be called much the same and stays one.
     */
    #[Test]
    public function what_semitexa_testing_has_for_phpunit_is_no_class_of_the_application(): void
    {
        $cwd = (string) getcwd();
        $own = bin2hex(random_bytes(4));
        // The scan hands its map to the autoloader of this process, and a real name is in it: both go back as they were.
        $root = new ReflectionProperty(ProjectRoot::class, 'root');
        $projectRoot = $root->getValue();
        $loaders = [];
        foreach (spl_autoload_functions() as $autoload) {
            if (is_array($autoload) && $autoload[0] instanceof ClassLoader) {
                $loaders[] = [$autoload[0], $autoload[0]->getClassMap()];
            }
        }
        mkdir($this->dir . '/src/modules', 0777, true);
        mkdir($this->dir . '/vendor/composer', 0777, true);
        file_put_contents($this->dir . '/composer.json', '{}');
        file_put_contents($this->dir . '/a.php', '<?php');
        $dropped = ['Semitexa\\Testing\\TestCase', "Semitexa\\Testing\\PhpUnit{$own}"];
        $kept = ["Semitexa\\Testing\\TestCase{$own}", "Semitexa\\Testing\\TestCase\\Answer{$own}", "App\\Semitexa\\Testing\\TestCase", "App\\Testing\\TestCase{$own}"];
        file_put_contents($this->dir . '/vendor/composer/autoload_classmap.php', '<?php return ' . var_export(array_fill_keys([...$dropped, ...$kept], $this->dir . '/a.php'), true) . ';');
        try {
            chdir($this->dir);
            ProjectRoot::reset();
            $seen = array_keys((new ClassDiscovery())->getClassMap());
        } finally {
            chdir($cwd);
            $root->setValue(null, $projectRoot);
            foreach ($loaders as [$loader, $classMap]) {
                (new ReflectionProperty($loader, 'classMap'))->setValue($loader, $classMap);
            }
        }

        self::assertSame($kept, $seen);
    }

    /** @param array<string, string> $classMap */
    private static function seedSharedClassMap(array $classMap): void
    {
        $property = new ReflectionProperty(ClassDiscovery::class, 'sharedClassMaps');
        $property->setValue(null, [ProjectRoot::get() => $classMap]);
    }
}
