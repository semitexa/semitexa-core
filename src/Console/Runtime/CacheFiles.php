<?php

declare(strict_types=1);

namespace Semitexa\Core\Console\Runtime;

use Semitexa\Core\Attribute\CliOnly;

/**
 * What `cache:clear` and `server:reload` remove from under var/cache.
 *
 * A site whose code is mounted for reading only (docker-compose.site.yml) keeps its cache in
 * var/cache/site, which it sees as its var/cache: PHP files it writes there are run by no
 * command. So there are two places, and both are cleared.
 *
 * What lies there may have been put by a page with a hole in it: a link is removed, never
 * followed, or a command would delete what the page itself cannot reach.
 */
#[CliOnly]
final class CacheFiles
{
    private const PLACES = ['var/cache', 'var/cache/site'];

    /**
     * @param list<string> $names directories, whose content goes, and files, under var/cache
     * @param (callable(string): bool)|null $maySearch whether this process may look inside a directory
     * @return array{cleared: list<string>, failed: list<string>} paths from the project's root
     */
    public static function clear(string $root, array $names, ?callable $maySearch = null): array
    {
        $maySearch ??= is_executable(...);
        $cleared = [];
        $failed = [];
        foreach (self::PLACES as $place) {
            // A link for the site's place would lead every name below it elsewhere. One for
            // var/cache itself is how the project was laid out, by whoever may write in var.
            if ($place !== self::PLACES[0] && is_link($root . '/' . $place)) {
                if (@unlink($root . '/' . $place)) {
                    $cleared[] = $place;
                } else {
                    $failed[] = $place;
                }
                continue;
            }
            // A place this user cannot search hides what is in it: is_dir() is false for
            // everything below, so its directories were skipped as absent ("Nothing to clear")
            // and the fallback into the container never ran (review semitexa-core#257).
            $hidden = is_dir($root . '/' . $place) && !$maySearch($root . '/' . $place);
            foreach ($names as $name) {
                $path = $root . '/' . $place . '/' . $name;
                if (!$hidden && !is_link($path) && !file_exists($path)) {
                    continue;
                }
                $gone = !$hidden && (is_link($path) || !is_dir($path) ? @unlink($path) : self::emptied($path));
                if ($gone) {
                    $cleared[] = $place . '/' . $name;
                } else {
                    $failed[] = $place . '/' . $name;
                }
            }
        }

        return ['cleared' => $cleared, 'failed' => $failed];
    }

    /** The directory itself stays: a container may have it mounted. */
    private static function emptied(string $directory): bool
    {
        $items = is_readable($directory) ? @scandir($directory) : false;
        if ($items === false) {
            return false;
        }

        $ok = true;
        foreach (array_diff($items, ['.', '..']) as $item) {
            $path = $directory . '/' . $item;
            $gone = is_dir($path) && !is_link($path) ? self::emptied($path) && @rmdir($path) : @unlink($path);
            $ok = $gone && $ok;
        }

        return $ok;
    }
}
