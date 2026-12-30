<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Discovery;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ComposerLoader;
use Semitexa\Core\Server\SwooleBootstrap;
use Semitexa\Core\Tests\Support\StaticState;

/**
 * A worker reads Composer's maps again only when they are not the ones its loader has: a copy of its
 * own is 3 MB of memory. A dump after the start is still taken, or a worker made after it would miss classes.
 */
final class ComposerLoaderTest extends TestCase
{
    private string $root;

    private ClassLoader $loader;

    /** @var array{class: class-string, values: array<string, mixed>} */
    private array $before;

    protected function setUp(): void
    {
        $this->before = StaticState::snapshot(ComposerLoader::class);
        $this->root = sys_get_temp_dir() . '/composer-loader-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/vendor/composer', 0o777, true);
        $this->dump(['App\\First' => '/first.php']);
        $this->loader = new ClassLoader($this->root . '/vendor');
        $this->loader->register(true);
    }

    protected function tearDown(): void
    {
        $this->loader->unregister();
        StaticState::restore($this->before);
        foreach (['autoload_classmap.php', 'autoload_psr4.php'] as $file) {
            @unlink($this->root . '/vendor/composer/' . $file);
        }
        rmdir($this->root . '/vendor/composer');
        rmdir($this->root . '/vendor');
        rmdir($this->root);
    }

    #[Test]
    public function maps_older_than_the_process_are_not_read_again(): void
    {
        ComposerLoader::catchUp($this->root, startedAt: time() + 60);

        self::assertSame([], $this->loader->getClassMap(), 'the loader has them from the start');
        self::assertSame([], $this->loader->getPrefixesPsr4());
    }

    #[Test]
    public function a_dump_after_the_start_is_taken(): void
    {
        ComposerLoader::catchUp($this->root, startedAt: time() + 60);
        $this->dump(['App\\First' => '/first.php', 'App\\Second' => '/second.php'], ['App\\' => ['/src']]);

        ComposerLoader::catchUp($this->root, startedAt: time() + 60);

        self::assertSame('/second.php', $this->loader->getClassMap()['App\\Second'] ?? null);
        self::assertSame(['App\\' => ['/src']], $this->loader->getPrefixesPsr4());
    }

    /** The loader may have read the file before this very change of it. */
    #[Test]
    public function maps_written_since_the_process_started_are_read(): void
    {
        ComposerLoader::catchUp($this->root, startedAt: time() - 60);

        self::assertSame(['App\\First' => '/first.php'], $this->loader->getClassMap());
    }

    #[Test]
    public function maps_of_another_project_are_read_however_old(): void
    {
        $this->loader->unregister();
        $this->loader = new ClassLoader($this->root . '/other');
        $this->loader->register(true);

        ComposerLoader::catchUp($this->root, startedAt: time() + 60);

        self::assertSame(['App\\First' => '/first.php'], $this->loader->getClassMap());
    }

    /** The master says what its loader began with before anything takes time, and each worker asks before it uses a class. */
    #[Test]
    public function the_server_asks_in_the_master_and_in_every_worker(): void
    {
        $server = (string) file_get_contents((string) (new \ReflectionClass(SwooleBootstrap::class))->getFileName());
        $said = 'ComposerLoader::catchUp(';
        $run = self::at($server, 'public static function run(): void');
        $worker = self::at($server, 'SwooleEvent::WorkerStart->value', $run);
        $inMaster = self::at($server, $said, $run);
        $inWorker = self::at($server, $said, $worker);

        self::assertSame(2, substr_count($server, $said));
        self::assertLessThan(self::at($server, 'ContainerBuildProbe::', $run), $inMaster);
        self::assertLessThan(self::at($server, 'Environment::syncEnvFromFiles()', $worker), $inWorker);
    }

    #[Test]
    public function a_half_written_map_stops_nothing(): void
    {
        file_put_contents($this->root . '/vendor/composer/autoload_classmap.php', '<?php return array(');

        ComposerLoader::catchUp($this->root, startedAt: 1);
        self::assertSame([], $this->loader->getClassMap());

        $this->dump(['App\\First' => '/first.php']);
        ComposerLoader::catchUp($this->root, startedAt: 1);
        self::assertSame(['App\\First' => '/first.php'], $this->loader->getClassMap(), 'the next worker reads the whole one');
    }

    /** Where $marker begins; a marker that is gone fails the test and is not taken for the first byte. */
    private static function at(string $source, string $marker, int $from = 0): int
    {
        $at = strpos($source, $marker, $from);
        self::assertIsInt($at, $marker);

        return $at;
    }

    /**
     * @param array<string, string> $classMap
     * @param array<string, list<string>> $psr4
     */
    private function dump(array $classMap, array $psr4 = []): void
    {
        file_put_contents($this->root . '/vendor/composer/autoload_classmap.php', '<?php return ' . var_export($classMap, true) . ';');
        file_put_contents($this->root . '/vendor/composer/autoload_psr4.php', '<?php return ' . var_export($psr4, true) . ';');
    }
}
