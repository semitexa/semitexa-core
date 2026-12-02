<?php

declare(strict_types=1);

namespace Semitexa\Core\Server;

use Semitexa\Core\Attribute\AsDoctorCheck;
use Semitexa\Core\Contract\DoctorCheckInterface;
use Semitexa\Core\Support\DoctorResult;
use Semitexa\Core\Support\ProjectRoot;

/**
 * Whether this runtime runs the PHP release the project's Dockerfile pins
 * (tk-images-never-take-security-releases).
 *
 * The scaffold used to build from `php:8.4-cli-alpine`, which names no patch:
 * a build reused whatever the cache held, and a PHP security release never
 * reached a running project. The scaffold pins the patch now, but nothing
 * rebuilds on its own: `bin/semitexa update` replaces the Dockerfile and keeps
 * the old image, and only `server:start` / `server:restart` build. This check
 * says when the running PHP is behind the pin, and when the Dockerfile still
 * names no patch. It never builds anything.
 */
#[AsDoctorCheck(name: 'server.image-php-version', package: 'semitexa/core')]
final class ImagePhpVersionDoctorCheck implements DoctorCheckInterface
{
    public const REBUILD = 'Rebuild the image: bin/semitexa server:restart (bin/semitexa update does not rebuild).';

    public function run(): DoctorResult
    {
        return self::forFile(ProjectRoot::get() . '/Dockerfile', PHP_VERSION);
    }

    /**
     * @param (\Closure(string): (string|false))|null $read how the file is read; a test makes it fail
     */
    public static function forFile(string $dockerfile, string $runningPhp, ?\Closure $read = null): DoctorResult
    {
        if (!is_file($dockerfile)) {
            return self::verdict(null, $runningPhp);
        }
        $contents = $read !== null ? $read($dockerfile) : @file_get_contents($dockerfile);
        if ($contents === false) {
            // A check that cannot read the file must not read as "no Dockerfile" (CodeRabbit, core#284).
            return DoctorResult::fail("The Dockerfile at {$dockerfile} exists but cannot be read, so the running PHP was not compared with its pin.", 'Make it readable by the user the server runs as.');
        }

        return self::verdict($contents, $runningPhp);
    }

    public static function verdict(?string $dockerfile, string $runningPhp): DoctorResult
    {
        if ($dockerfile === null) {
            return DoctorResult::skip('No Dockerfile at the project root: this runtime is not built from one here.');
        }
        // The first stage built from the official php image; a flag such as --platform may come first.
        if (preg_match('/^\s*FROM\s+(?:--\S+\s+)*php:(\S+)/mi', $dockerfile, $m) !== 1) {
            return DoctorResult::skip('The Dockerfile does not build from the official php image: nothing to compare.');
        }
        $tag = $m[1];
        // A digest may follow the tag (php:8.4.28@sha256:…, CodeRabbit, core#284).
        if (preg_match('/^(\d+\.\d+\.\d+)(?:[-@]|$)/', $tag, $pinned) !== 1) {
            return DoctorResult::warn(
                "The Dockerfile builds from php:{$tag}, which names no patch release: a build reuses whatever the cache holds, and PHP security releases never arrive.",
                'Pin a patch release as the scaffold does (php:<major>.<minor>.<patch>-cli-alpine): bin/semitexa update brings its Dockerfile (Dockerfile.new when yours was edited), then ' . lcfirst(self::REBUILD),
            );
        }
        if ($pinned[1] !== $runningPhp) {
            return DoctorResult::warn(
                "This runtime is PHP {$runningPhp}, but the Dockerfile pins {$pinned[1]}: the image was built from another release.",
                self::REBUILD,
            );
        }

        return DoctorResult::pass("This runtime is PHP {$runningPhp}, the release the Dockerfile pins.");
    }
}
