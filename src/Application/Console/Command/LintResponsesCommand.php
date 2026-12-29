<?php

declare(strict_types=1);

namespace Semitexa\Core\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Contract\ResourceInterface;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\HttpResponse;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Verify no HttpResponse construction or static factory usage in application code.
 */
#[AsCommand(name: 'lint:responses', description: 'Verify no HttpResponse construction in application code')]
final class LintResponsesCommand extends SentenceLintCommand
{
    /** Why this check exists, and what taught us; ai:verify prints it when the lint fails. */
    public const RATIONALE = 'Why: a response built in application code skips the renderer, so content negotiation, the CSP nonce and the deferred-region manifest never reach that route. Policy since 2026-04-30; no incident on record.';

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->styleFor($input, $output);
        $io->title('Lint: HttpResponse Construction');

        $errors = [];
        $filesChecked = 0;

        $root = $this->getProjectRoot();

        // Scan application directories for HttpResponse usage
        $scanDirs = [
            $root . '/src/modules',
        ];

        // Also scan packages except semitexa-core's Http/ and Pipeline/
        $packagesDir = $root . '/packages';
        if (is_dir($packagesDir)) {
            $packageIterator = new \DirectoryIterator($packagesDir);
            foreach ($packageIterator as $pkg) {
                if ($pkg->isDot() || !$pkg->isDir()) {
                    continue;
                }
                $srcDir = $pkg->getPathname() . '/src';
                if (is_dir($srcDir)) {
                    $scanDirs[] = $srcDir;
                }
            }
        }

        foreach ($scanDirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo) {
                    continue;
                }
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $path = $file->getPathname();
                if (self::standsOutsideTheHandlers($path)) {
                    continue;
                }

                $content = @file_get_contents($path);
                if ($content === false) {
                    // A file the lint cannot open is not a file it can clear:
                    // fail rather than count it as checked.
                    $relativePath = str_replace($root . '/', '', $path);
                    $errors[] = "{$relativePath}: Could not be read, so it could not be checked.";
                    continue;
                }
                $filesChecked++;

                // An exception mapper is sanctioned wherever it lives — the
                // interface CONTRACT returns HttpResponse, and a consumer
                // project may legitimately override the binding from a module
                // (child-module priority). The path allowlist above only knows
                // the framework's own mappers, so recognise the rest by what
                // the class DECLARES rather than where it sits — matched on
                // tokenizer-stripped source, so the interface name inside a
                // comment or a string cannot smuggle a file past the lint.
                // File-level scope is deliberate: PSR-4 autoloading already
                // holds this codebase to one class per file. (#100)
                if (preg_match('/\bimplements[^{;]*\bExceptionResponseMapperInterface\b/s', self::codeOnly($content))) {
                    continue;
                }

                // Check for HttpResponse:: static calls
                if (preg_match('/HttpResponse::(json|html|text|notFound|redirect)\s*\(/', $content)) {
                    $relativePath = str_replace($root . '/', '', $path);
                    $errors[] = "{$relativePath}: Contains HttpResponse:: static factory call. Handlers must return ResourceInterface DTOs.";
                }

                // Check for new HttpResponse(
                if (preg_match('/new\s+HttpResponse\s*\(/', $content)
                    && !self::isOfTheKernel($path)) {
                    $relativePath = str_replace($root . '/', '', $path);
                    $errors[] = "{$relativePath}: Contains 'new HttpResponse('. Only kernel code may construct HttpResponse objects.";
                }
            }
        }

        $this->writeJson($input, $output, $errors, $filesChecked);
        if ($errors === []) {
            $io->success(sprintf('No forbidden HttpResponse construction found in %d files.', $filesChecked));
            return self::SUCCESS;
        }

        foreach ($errors as $error) {
            $io->error($error);
        }
        $io->error(sprintf('%d violation(s) found.', count($errors)));
        return self::FAILURE;
    }

    /**
     * Whether a file answers for the framework itself, or is a test. The rule is "user payload handlers must return
     * ResourceInterface DTOs"; it is not a ban on the framework producing an HttpResponse from pipeline phases, lifecycle
     * phases, exception mappers or pre-handler tenancy guards. These run *outside* the user-handler pipeline. A test that
     * asserts envelope behaviour has to construct an HttpResponse to assert against.
     *
     * The PHPStan rule on the same subject ({@see \Semitexa\Core\PHPStan\Rules\DirectResponseConstructionRule}) asks here too.
     */
    public static function standsOutsideTheHandlers(string $path): bool
    {
        return self::isIn('src/modules/[^/]+|' . self::PACKAGE, 'tests/', $path)
            || self::isIn(self::CORE, 'src/(?:Http/|Application\.php$)' . self::ITS_OWN, $path)
            // any package's Pipeline/ directory — pre-handler middleware; its Lifecycle/ — kernel lifecycle phases
            || self::isIn(self::PACKAGE, 'src/(?:Pipeline|Lifecycle)/' . self::ITS_OWN, $path)
            // tenancy error responders + pre-handler guards (not TypedHandler implementations)
            || self::isIn('semitexa-tenancy|semitexa/tenancy', 'src/Application/Service/(?:DefaultTenantErrorResponder|TenantRequiredGuard)\.php$', $path);
    }

    /** Whether a file is core's own source. */
    public static function isOfTheKernel(string $path): bool
    {
        return self::isIn(self::CORE, 'src/(?!modules/)' . self::ITS_OWN, $path);
    }

    private const string CORE = 'semitexa-core|semitexa/core';

    /** A package of the workspace, one cloned by itself, one that Composer installed. */
    private const string PACKAGE = 'packages/[^/]+|semitexa-[a-z-]+|vendor/semitexa/[^/]+';

    /** Below a package's `src/`: no other `src/`, which would be of a project that stands inside. */
    private const string ITS_OWN = '(?!.*/src/)';

    /** Whether the file is $where in such a $folder. A project may name its modules as packages are named: in its `src/modules/` they are its own. */
    private static function isIn(string $folder, string $where, string $path): bool
    {
        // Separators normalized before matching, as ClassDiscovery does: getPathname() yields backslashes on Windows and
        // the exclusion would silently stop applying there.
        return preg_match('#(?<!/src/modules)/(?:' . $folder . ')/' . $where . '#', str_replace('\\', '/', $path)) === 1;
    }

    /**
     * The file's source with comments and string literals blanked out, so
     * declaration-level regexes cannot be satisfied by prose or data.
     */
    private static function codeOnly(string $content): string
    {
        $out = '';
        foreach (token_get_all($content) as $token) {
            if (!is_array($token)) {
                $out .= $token;
                continue;
            }
            [$id, $text] = $token;
            if ($id === T_COMMENT || $id === T_DOC_COMMENT || $id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
                continue;
            }
            $out .= $text;
        }

        return $out;
    }
}
