<?php

declare(strict_types=1);

namespace Semitexa\Core\Http;

/**
 * The one regex a parameterised route path compiles to, shared by the router
 * (does this path match?) and the hydrator (what is each parameter?), so the
 * two cannot disagree.
 *
 * Each placeholder is captured as a NAMED group (p0, p1, ...) mapped back to
 * its name. Positional groups were read by placeholder index, so a requirement
 * holding its own group, `(en|uk)`, shifted every later parameter: on
 * '/{locale}/posts/{id}' the id came out as the locale.
 *
 * @internal
 */
final class RoutePathPattern
{
    private const string DEFAULT_REQUIREMENT = '[^/]+';

    /**
     * @param array<array-key, mixed> $requirements placeholder name => regex
     * @return array{regex: string, groups: array<string, string>} groups: group name => placeholder name
     */
    public static function compile(string $path, array $requirements): array
    {
        $groups = [];
        $tokens = [];
        $tokenised = preg_replace_callback(
            '/\{([^}]+)\}/',
            static function (array $m) use (&$groups, &$tokens, $requirements): string {
                $name = $m[1];
                $group = 'p' . count($groups);
                $groups[$group] = $name;
                $requirement = $requirements[$name] ?? self::DEFAULT_REQUIREMENT;
                $token = '__SEMITEXA_PLACEHOLDER_' . count($tokens) . '__';
                $tokens[$token] = '(?P<' . $group . '>' . (is_string($requirement) ? $requirement : self::DEFAULT_REQUIREMENT) . ')';

                return $token;
            },
            $path,
        );
        if (!is_string($tokenised)) {
            return ['regex' => '#^$#', 'groups' => []];
        }

        return ['regex' => '#^' . strtr(preg_quote($tokenised, '#'), $tokens) . '$#', 'groups' => $groups];
    }

    /**
     * @param array<string, string> $groups as compile() returns them
     * @param array<array-key, mixed> $matches preg_match() matches of compile()'s regex
     * @return array<string, string> placeholder name => raw captured value
     */
    public static function values(array $groups, array $matches): array
    {
        $values = [];
        foreach ($groups as $group => $name) {
            if (isset($matches[$group]) && is_string($matches[$group])) {
                $values[$name] = $matches[$group];
            }
        }

        return $values;
    }
}
