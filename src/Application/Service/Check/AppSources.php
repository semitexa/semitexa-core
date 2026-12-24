<?php

declare(strict_types=1);

namespace Semitexa\Core\Application\Service\Check;

/**
 * The project's own PHP (src/), read without running it: does each file parse, and which classes
 * does it declare. Nothing here needs the container, so it works on an app that cannot start.
 */
final class AppSources
{
    /** @var list<AppProblem> */
    private array $problems = [];

    /** @var array<string, list<class-string>> relative file => the classes it declares, tests left out */
    private array $classes = [];

    /** @var array<string, string> where a file of a linked module really is => its place in the app, relative */
    private array $linked = [];

    private int $files = 0;

    public function __construct(private readonly string $root)
    {
        $src = $root . '/src';
        if (!is_dir($src)) {
            return;
        }
        $this->walk($src, []);
    }

    /**
     * Into linked directories too: a module under src/modules may be a link, and Composer's loader follows it.
     *
     * @param list<string> $above the real paths of the directories this one is in, so a link to one of them ends
     */
    private function walk(string $directory, array $above): void
    {
        $real = realpath($directory);
        if ($real === false || in_array($real, $above, true)) {
            return;
        }
        $names = @scandir($directory);
        if ($names === false) {
            $this->problems[] = new AppProblem('syntax', 'The directory could not be read.', $this->relative($directory));

            return;
        }
        foreach (array_diff($names, ['.', '..']) as $name) {
            $path = $directory . '/' . $name;
            if (is_dir($path)) {
                $this->walk($path, [...$above, $real]);
            } elseif (str_ends_with($name, '.php') && is_file($path)) {
                $this->read($path);
            }
        }
    }

    private function relative(string $path): string
    {
        return ltrim(substr($path, strlen($this->root)), '/');
    }

    /** @return list<AppProblem> */
    public function problems(): array
    {
        return $this->problems;
    }

    /** @return array<string, list<class-string>> */
    public function classes(): array
    {
        return $this->classes;
    }

    /** @return array<string, string> */
    public function linked(): array
    {
        return $this->linked;
    }

    public function files(): int
    {
        return $this->files;
    }

    private function read(string $path): void
    {
        $this->files++;
        $file = $this->relative($path);
        $real = realpath($path);
        if ($real !== false && $real !== $path) {
            $this->linked[$real] ??= $file;
        }
        $code = @file_get_contents($path);
        if ($code === false) {
            $this->problems[] = new AppProblem('syntax', 'The file could not be read.', $file);

            return;
        }
        try {
            $tokens = \PhpToken::tokenize($code, TOKEN_PARSE);
        } catch (\CompileError $error) { // a ParseError is one; so is a bad numeric or heredoc literal
            $this->problems[] = new AppProblem('syntax', $error->getMessage(), $file, $error->getLine());

            return;
        }
        // A module's tests load with the test runner's own mappings, not the app's.
        if (preg_match('~(^|/)tests/~', $file) === 1) {
            return;
        }
        $declared = self::declared(array_values($tokens));
        if ($declared !== []) {
            $this->classes[$file] = $declared;
        }
    }

    /**
     * @param list<\PhpToken> $tokens
     *
     * @return list<class-string>
     */
    private static function declared(array $tokens): array
    {
        $tokens = array_values(array_filter($tokens, static fn (\PhpToken $token): bool => !$token->isIgnorable()));
        $namespace = '';
        $declared = [];
        foreach ($tokens as $i => $token) {
            $next = $tokens[$i + 1] ?? null;
            if ($token->is(T_NAMESPACE)) {
                $namespace = $next !== null && $next->is([T_STRING, T_NAME_QUALIFIED]) ? $next->text . '\\' : '';
            } elseif ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && $next !== null && $next->is(T_STRING)
                && !($tokens[$i - 1] ?? $token)->is([T_NEW, T_DOUBLE_COLON])) {
                /** @var class-string $class */
                $class = $namespace . $next->text;
                $declared[] = $class;
            }
        }

        return $declared;
    }
}
