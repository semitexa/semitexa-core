<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Queue;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Queue\WorkWaits;
use Semitexa\Core\Support\EnvFileCache;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Core\Tests\Support\StaticState;

final class WorkWaitsTest extends TestCase
{
    private string $tmp = '';
    private string $cwd = '';
    private string|false $setting = false;
    /** @var list<array{class: class-string, values: array<string, mixed>}> */
    private array $statics = [];

    protected function setUp(): void
    {
        $this->statics = [StaticState::snapshot(EnvFileCache::class), StaticState::snapshot(ProjectRoot::class)];
        // What the process does not set is looked up in the project's env files.
        (new \ReflectionProperty(EnvFileCache::class, 'values'))->setValue(null, []);
        $this->setting = getenv('WORKER_ON_DEMAND');
        $this->cwd = (string) getcwd();
        $this->tmp = sys_get_temp_dir() . '/semitexa-work-waits-' . bin2hex(random_bytes(6));
        mkdir($this->tmp . '/src/modules', 0o777, true);
        file_put_contents($this->tmp . '/composer.json', '{}');
        chdir($this->tmp);
        ProjectRoot::reset();
    }

    protected function tearDown(): void
    {
        putenv($this->setting === false ? 'WORKER_ON_DEMAND' : "WORKER_ON_DEMAND={$this->setting}");
        chdir($this->cwd);
        array_map(StaticState::restore(...), $this->statics);
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    /** The worker's shell looks for this name (docker-compose.worker.yml of the scaffold). */
    #[Test]
    public function a_file_named_after_the_command_says_that_it_has_work(): void
    {
        putenv('WORKER_ON_DEMAND=60');

        WorkWaits::for('media:work');
        WorkWaits::for('media:work');

        self::assertSame(['media-work'], array_values(array_diff((array) scandir($this->tmp . '/var/run/work'), ['.', '..'])));
    }

    #[Test]
    public function where_a_worker_waits_anyway_nothing_is_written(): void
    {
        foreach (['WORKER_ON_DEMAND', 'WORKER_ON_DEMAND=', 'WORKER_ON_DEMAND=0', 'WORKER_ON_DEMAND=no'] as $setting) {
            putenv($setting);
            WorkWaits::for('media:work');
        }

        self::assertDirectoryDoesNotExist($this->tmp . '/var');
    }

    /** A read-only project directory costs the promptness, not the request. */
    #[Test]
    public function where_nothing_can_be_written_nothing_fails(): void
    {
        putenv('WORKER_ON_DEMAND=60');
        mkdir($this->tmp . '/var/run', 0o777, true);
        file_put_contents($this->tmp . '/var/run/work', 'a file in its place');

        WorkWaits::for('media:work');

        self::assertSame('a file in its place', file_get_contents($this->tmp . '/var/run/work'));
    }
}
