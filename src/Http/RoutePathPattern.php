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
        $prefix = self::groupPrefix($requirements);
        $parts = preg_split('/\{([^}]+)\}/', $path, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return ['regex' => '#^$#', 'groups' => []];
        }

        // Literal text and placeholders alternate: quote the one, capture the
        // other, so nothing in the literal path can become a group.
        $regex = '';
        $groups = [];
        foreach ($parts as $index => $part) {
            if ($index % 2 === 0) {
                $regex .= preg_quote($part, '#');
                continue;
            }
            $group = $prefix . count($groups);
            $groups[$group] = $part;
            $requirement = $requirements[$part] ?? self::DEFAULT_REQUIREMENT;
            $regex .= '(?P<' . $group . '>' . (is_string($requirement) ? $requirement : self::DEFAULT_REQUIREMENT) . ')';
        }

        return ['regex' => '#^' . $regex . '$#', 'groups' => $groups];
    }

    /**
     * A group name prefix whose names (prefix + digits) no requirement declares
     * itself, so `(?P<p1>en|uk)` never collides with a generated group. Only
     * declared names are compared, so the prefix stays short: PCRE refuses a
     * group name above 32 characters.
     *
     * @param array<array-key, mixed> $requirements
     */
    private static function groupPrefix(array $requirements): string
    {
        $declared = [];
        foreach ($requirements as $requirement) {
            if (is_string($requirement) && preg_match_all('/\(\?(?:P?<|\')([A-Za-z_]\w*)[>\']/', $requirement, $m) > 0) {
                array_push($declared, ...$m[1]);
            }
        }

        $prefix = 'p';
        for ($n = 0; preg_grep('/^' . $prefix . '\d+$/', $declared) !== []; $n++) {
            $prefix = 'p' . $n . '_';
        }

        return $prefix;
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
