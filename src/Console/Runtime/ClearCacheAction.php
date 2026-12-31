<?php

declare(strict_types=1);

namespace Semitexa\Core\Console\Runtime;

use Semitexa\Core\Attribute\CliOnly;
use Semitexa\Core\Support\ProjectRoot;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

#[CliOnly]
final class ClearCacheAction
{
    public function __construct(private readonly SymfonyStyle $io) {}

    public function execute(): bool
    {
        $this->io->text('<info>[prepare]</info> Clearing application cache...');

        $root = ProjectRoot::get();
        ['cleared' => $cleared, 'failed' => $failed] = CacheFiles::clear($root, ['twig']);

        // If host permissions failed, try via Docker
        if ($failed !== [] && $this->canRunViaDocker($root)) {
            $this->io->text('<info>[prepare]</info> Cache owned by Docker, clearing inside container...');
            $process = new Process(
                ['docker', 'compose', 'exec', '-T', 'app', 'php', 'bin/semitexa', 'cache:clear'],
                $root,
            );
            $process->setTimeout(30);
            $process->run();
            if ($process->isSuccessful()) {
                $this->io->text('<info>[prepare]</info> Cache cleared (via Docker).');
                return true;
            }
            $this->io->warning('Failed to clear cache via Docker. Stale templates may remain.');
            return true; // non-fatal — don't block start/restart
        }

        if ($cleared !== []) {
            $this->io->text('<info>[prepare]</info> Cache cleared: ' . implode(', ', $cleared));
        } elseif ($failed === []) {
            $this->io->text('<info>[prepare]</info> No cache to clear.');
        }

        if ($failed !== []) {
            $this->io->warning('Could not clear cache dirs: ' . implode(', ', $failed) . '. Run: docker compose exec app bin/semitexa cache:clear');
        }

        return true; // cache clear is best-effort, never blocks lifecycle
    }

    private function canRunViaDocker(string $root): bool
    {
        if (!is_file($root . '/docker-compose.yml')) {
            return false;
        }
        $process = new Process(['docker', 'compose', 'exec', '-T', 'app', 'true'], $root);
        $process->setTimeout(5);
        $process->run();
        return $process->isSuccessful();
    }
}
