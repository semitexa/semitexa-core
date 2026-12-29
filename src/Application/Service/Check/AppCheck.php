<?php

declare(strict_types=1);

namespace Semitexa\Core\Application\Service\Check;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Boot\LocalModuleAutoloadRegistrar;
use Semitexa\Core\Console\Application;
use Semitexa\Core\Container\Exception\InjectionException;
use Semitexa\Core\Discovery\BootDiagnostics;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Support\Str;
use Semitexa\Core\Tool\AppCatalog;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * What {@see \Semitexa\Core\Application\Console\Command\AppCheckCommand} runs, in the order a
 * problem hides the next one: the files parse, their classes load, the container builds, what the
 * code says of its apps and their windows holds, then the lints that ask the container. It asks no
 * database, no Redis and no network, and runs no console listener.
 * Loading a class runs what its file does outside the class, and building the container runs the
 * constructors of its services, as every start does: this is no sandbox for code nobody trusts.
 */
final class AppCheck
{
    /**
     * Each answers `--json` with an `ok` and a list of errors. One an install does not have (the
     * package it belongs to is absent) is reported as skipped.
     */
    public const array LINTS = [
        'lint:handlers', 'lint:di', 'lint:scoping', 'lint:responses', 'lint:resources', 'lint:access',
        'lint:templates', 'lint:components',
    ];

    /** @var list<AppProblem> */
    private array $problems = [];

    /** @var array<string, string> check => 'ok' | 'failed' | why it did not run */
    private array $checks = [];

    /** @var array<string, string> PHP names a file of a linked module where it really is; this is its place in the app */
    private array $linked = [];

    private int $files = 0;

    private int $classes = 0;

    /** What is being done right now: a fatal error ends the process, and the report must say in what. */
    private string $running = 'syntax';

    /** The file whose classes are being loaded, relative to the root. */
    private ?string $loading = null;

    public function __construct(private readonly string $root) {}

    public function run(): void
    {
        try {
            $this->check();
        } catch (\Throwable $failure) {
            // Whatever the app's code threw where nothing above expected it: the report says so.
            $this->finish($this->running, [$this->from($this->running, $failure)]);
        } finally {
            $this->running = ''; // not reached by an exit in the app's code: that is how one is told apart
        }
    }

    public function isRunning(): bool
    {
        return $this->running !== '';
    }

    private function check(): void
    {
        $sources = new AppSources($this->root);
        $this->files = $sources->files();
        $this->linked = $sources->linked();
        $this->finish('syntax', $sources->problems());

        $this->running = 'classes';
        $this->finish('classes', $this->loadAll($sources->classes()));

        if ($this->problems !== []) {
            // The container reads every class: it would stop at the first of the problems above and say it again.
            $this->notRun('container', 'fix the problems above first');

            return;
        }

        $this->running = 'container';
        try {
            $application = new Application(listeners: false);
        } catch (\Throwable $failure) {
            $this->finish('container', [$this->from('container', $failure)]);
            $this->notRun('container', 'the container did not build');

            return;
        }
        $this->finish('container', $this->bootProblems());

        $this->running = 'apps';
        $this->finish('apps', $this->appProblems(new AppCatalog()));

        foreach (self::LINTS as $lint) {
            $this->running = $lint;
            if (!$application->has($lint)) {
                $class = $this->declaring($lint);
                if ($class === null) {
                    $this->checks[$lint] = 'skipped: not installed';
                } else {
                    $this->finish($lint, [$this->located($lint, "{$class} is installed and could not be registered, so it checked nothing." . $this->said($class))]);
                }
                continue;
            }
            $this->finish($lint, $this->lint($application, $lint));
        }
    }

    /** The process is ending in the middle of a check, on an error PHP lets nobody catch. */
    public function endedBy(string $message, string $file, int $line): void
    {
        $this->end(new AppProblem($this->running, $message, $this->relative($file), $line), 'a fatal error ended the check');
    }

    /** The process is ending in the middle of a check and no error says why: the app's code called exit. */
    public function endedByExit(): void
    {
        $this->end(new AppProblem(
            $this->running,
            $this->loading !== null
                ? 'Loading this file, or one it needs, ends the process with exit or die.'
                : 'Code of the app ended the process with exit or die: a constructor, or a file that was loaded.',
            $this->loading,
        ), 'an exit ended the check');
    }

    private function end(AppProblem $problem, string $why): void
    {
        $this->finish($this->running, [$problem]);
        $this->running = '';
        $this->notRun('container', $why);
    }

    /** @return list<AppProblem> */
    public function problems(): array
    {
        return $this->problems;
    }

    /** @return array{artifact: string, ok: bool, files: int, classes: int, checks: array<string, string>, problems: list<array{check: string, file: string|null, line: int|null, message: string}>} */
    public function report(): array
    {
        return [
            'artifact' => 'semitexa-core.app-check/v1',
            'ok' => $this->problems === [],
            'files' => $this->files,
            'classes' => $this->classes,
            'checks' => $this->checks,
            'problems' => array_map(static fn (AppProblem $problem): array => $problem->toArray(), $this->problems),
        ];
    }

    /**
     * @param array<string, list<class-string>> $classes
     *
     * @return list<AppProblem>
     */
    private function loadAll(array $classes): array
    {
        LocalModuleAutoloadRegistrar::register($this->root);
        $problems = [];
        foreach ($classes as $file => $declared) {
            $this->classes += count($declared);
            $this->loading = $file;
            try {
                // Asked twice: a small type beside a class comes with that class's file, whichever is first in it.
                $missing = array_filter($declared, static fn (string $class): bool => !self::exists($class));
                $missing = array_filter($missing, static fn (string $class): bool => !self::exists($class));
            } catch (\Throwable $failure) {
                $problems[] = $this->from('classes', $failure, $file);
                continue;
            }
            foreach ($missing as $class) {
                $problems[] = new AppProblem('classes', sprintf(
                    'Class %s is not found by its name: its namespace and file name must follow its path.',
                    $class,
                ), $file, $this->lineOf($file, $class));
            }
            foreach (array_diff(array_slice($declared, 1), $missing) as $class) {
                if (self::isDeclaredToTheFramework($class)) {
                    $problems[] = new AppProblem('classes', sprintf(
                        'The framework reads the first type of a file only, and that is %s: the attributes of %s do nothing. Give it a file of its own.',
                        $declared[0],
                        $class,
                    ), $file, $this->lineOf($file, $class));
                }
            }
        }
        $this->loading = null;

        return $problems;
    }

    /** @return list<AppProblem> */
    private function bootProblems(): array
    {
        $problems = [];
        foreach (BootDiagnostics::current()->getWarnings() as $warning) {
            $message = "[{$warning->component}] {$warning->message}";
            $at = $warning->cause === null ? null : $this->from('container', $warning->cause);
            // Where the cause points into the app, or else the class the warning names.
            $problem = $at?->file !== null && str_starts_with($at->file, 'src/')
                ? new AppProblem('container', $message, $at->file, $at->line)
                : $this->located('container', $message);
            // A package's own skip (an optional part this install lacks) is not the app's problem.
            if ($problem->file !== null && str_starts_with($problem->file, 'src/')) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /** @return list<AppProblem> an #[AsApp], a #[PartOfApp] or an #[AppWindow] that does not hold */
    private function appProblems(AppCatalog $apps): array
    {
        $problems = [];
        // Two apps may share an entry path, with a #[PartOfApp] on every route there.
        foreach ($apps->problems(sharedEntries: false) as $class => $why) {
            $problem = $this->located('apps', $why, $class);
            // A package may be part of an app this install lacks: that is not the app's problem.
            if ($problem->file !== null && str_starts_with($problem->file, 'src/')) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /** @return class-string|null the class that declares the command $name, registered or not */
    private function declaring(string $name): ?string
    {
        /** @var class-string $class */
        foreach ((new ClassDiscovery())->findClassesWithAttribute(AsCommand::class) as $class) {
            foreach ((new \ReflectionClass($class))->getAttributes(AsCommand::class) as $attribute) {
                $given = [];
                try {
                    $given = $attribute->getArguments();
                    $declared = $attribute->newInstance()->name;
                } catch (\Throwable) {
                    // Here the name as written is enough; where PHP cannot read any of it, the attribute in the file still says it.
                    $file = (string) (new \ReflectionClass($class))->getFileName();
                    $declared = $given['name'] ?? $given[0]
                        ?? (preg_match('/AsCommand\s*\((?:\s*|[^\]]*?\bname\s*:\s*)[\'"]' . preg_quote($name, '/') . '[\'"]/', (string) @file_get_contents($file)) === 1 ? $name : null);
                }
                if ($declared === $name) {
                    return $class;
                }
            }
        }

        return null;
    }

    private function said(string $class): string
    {
        foreach (BootDiagnostics::current()->getWarnings() as $warning) {
            if (str_contains($warning->message, $class)) {
                return ' ' . $warning->message;
            }
        }

        return '';
    }

    /** @return list<AppProblem> */
    private function lint(Application $application, string $name): array
    {
        $output = new BufferedOutput();
        try {
            $exit = $application->find($name)->run(new ArrayInput(['--json' => true]), $output);
        } catch (\Throwable $failure) {
            return [$this->from($name, $failure)];
        }
        $said = $output->fetch();
        $report = json_decode($said, true);
        if (!is_array($report)) {
            return [new AppProblem($name, 'The check answered with no report: ' . Str::excerpt(trim($said), 300))];
        }
        $problems = [];
        foreach ((array) ($report['errors'] ?? $report['violations'] ?? []) as $error) {
            $problems[] = $this->finding($name, $error);
        }
        if ($exit !== 0 && $problems === []) {
            $problems[] = new AppProblem($name, "The check failed (exit {$exit}) and named nothing.");
        }

        return $problems;
    }

    private function finding(string $lint, mixed $error): AppProblem
    {
        if (is_string($error)) {
            return $this->located($lint, $error);
        }
        $error = is_array($error) ? $error : [];
        $text = static fn (string $key): ?string => is_string($error[$key] ?? null) && $error[$key] !== '' ? $error[$key] : null;
        $message = $text('message') ?? $text('error') ?? (string) json_encode($error, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $file = $text('file') ?? $text('path');
        if ($file === null) {
            return $this->located($lint, $message, $text('class') ?? $text('payload') ?? $text('component'));
        }

        return new AppProblem($lint, $message, $this->relative($file), is_int($error['line'] ?? null) ? $error['line'] : null);
    }

    /** The lints begin a sentence with the class (or its method, or a file) it is about. */
    private function located(string $check, string $message, ?string $subject = null): AppProblem
    {
        $subject ??= $message;
        if (preg_match('~(?<![\w\\\\])((?:[A-Za-z_]\w*\\\\)+[A-Za-z_]\w*)(?:::\$?(\w+))?~', $subject, $match) === 1 && self::loads($match[1])) {
            /** @var class-string $class */
            $class = $match[1];
            $reflection = new \ReflectionClass($class);
            $member = $match[2] ?? '';
            $line = $member !== '' && $reflection->hasMethod($member) ? $reflection->getMethod($member)->getStartLine() : $reflection->getStartLine();
            $file = $reflection->getFileName();

            return new AppProblem($check, $message, $file === false ? null : $this->relative($file), $line === false ? null : $line);
        }
        if (preg_match('~^([\w./-]+\.(?:php|twig))(?::(\d+))?~', $subject, $match) === 1) {
            return new AppProblem($check, $message, $match[1], isset($match[2]) ? (int) $match[2] : null);
        }

        return new AppProblem($check, $message);
    }

    private function from(string $check, \Throwable $failure, ?string $file = null): AppProblem
    {
        if ($failure instanceof InjectionException) {
            return $this->located($check, $failure->getMessage(), $failure->targetClass);
        }
        $at = $this->relative($failure->getFile());
        if (str_starts_with($at, 'src/')) {
            return new AppProblem($check, $failure->getMessage(), $at, $failure->getLine());
        }

        // Thrown by the framework about the app: the file it was asked about, or the class it names.
        return $file !== null ? new AppProblem($check, $failure->getMessage(), $file) : $this->located($check, $failure->getMessage());
    }

    /** @param list<AppProblem> $problems */
    private function finish(string $check, array $problems): void
    {
        $this->checks[$check] = $problems === [] ? 'ok' : 'failed';
        array_push($this->problems, ...$problems);
    }

    private function notRun(string $from, string $why): void
    {
        foreach (['classes', $from, 'apps', ...self::LINTS] as $check) {
            $this->checks[$check] ??= 'skipped: ' . $why;
        }
    }

    private function lineOf(string $file, string $class): ?int
    {
        $short = substr($class, (int) strrpos('\\' . $class, '\\'));
        foreach (file($this->root . '/' . $file) ?: [] as $i => $line) {
            if (preg_match('~\b(?:class|interface|trait|enum)\s+' . preg_quote($short, '~') . '\b~', $line) === 1) {
                return $i + 1;
            }
        }

        return null;
    }

    private function relative(string $path): string
    {
        return $this->linked[$path] ?? (str_starts_with($path, $this->root . '/') ? substr($path, strlen($this->root) + 1) : $path);
    }

    /** @param class-string $class */
    private static function isDeclaredToTheFramework(string $class): bool
    {
        foreach ((new \ReflectionClass($class))->getAttributes() as $attribute) {
            if (str_starts_with($attribute->getName(), 'Semitexa\\')) {
                return true;
            }
        }

        return false;
    }

    private static function exists(string $class): bool
    {
        return class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class);
    }

    /** A message may name a package's class for an optional part this install lacks: that one has no place to point at. */
    private static function loads(string $class): bool
    {
        try {
            return self::exists($class);
        } catch (\Throwable) {
            return false;
        }
    }
}
