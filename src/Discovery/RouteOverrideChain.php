<?php

declare(strict_types=1);

namespace Semitexa\Core\Discovery;

use Semitexa\Core\Attribute\RouteExposure;
use Semitexa\Core\Exception\ConfigurationException;

/**
 * Which payload owns a route when several declare it.
 *
 * Discovery buckets every routable payload by the route it competes for
 * ({@see bucketKey()}) and then elects one winner per bucket by the override
 * chain ({@see select()}). Both steps are pure: no state, no container, so
 * they cannot leak between boots or coroutines.
 *
 * @phpstan-type RouteCandidate array{
 *   class: string,
 *   file: string,
 *   priority: int,
 *   overrides: ?string,
 *   resolved: array<string, mixed>,
 *   module: string,
 *   tenantScopes: list<string>
 * }
 */
final class RouteOverrideChain
{
    /**
     * The route a candidate competes for: path + normalized methods, except a
     * HUG route, whose path is always empty — it is addressed by name, so two
     * differently named HUG payloads are two routes, not an override pair.
     *
     * @param array<string, mixed> $resolved
     */
    public static function bucketKey(array $resolved): string
    {
        $methods = array_values(array_filter(
            is_array($resolved['methods'] ?? null) ? $resolved['methods'] : ['GET'],
            static fn (mixed $method): bool => is_string($method) && $method !== '',
        ));
        if ($methods === []) {
            $methods = ['GET'];
        }
        $methods = array_map('strtoupper', $methods);
        sort($methods);
        $methodKey = implode(',', $methods);

        if (($resolved['exposure'] ?? RouteExposure::Public) === RouteExposure::Hug) {
            return "hug\0" . (is_string($resolved['name'] ?? null) ? $resolved['name'] : '') . "\0" . $methodKey;
        }

        return (is_string($resolved['path'] ?? null) ? $resolved['path'] : '') . "\0" . $methodKey;
    }

    /**
     * Select the single Request for a route using override chain rules.
     * Only the current chain head can be overridden; otherwise throws.
     *
     * Two candidates that declare no override of each other are refused when
     * they come from the same source level (two packages, two project files):
     * nothing says which one was meant. A higher level (project, module) still
     * replaces a lower one, as before, and the replaced one is reported in
     * $shadowed so the boot can say so.
     *
     * @param list<RouteCandidate> $candidates
     * @param list<array{winner: RouteCandidate, shadowed: RouteCandidate}> $shadowed
     * @param-out list<array{winner: RouteCandidate, shadowed: RouteCandidate}> $shadowed
     * @return RouteCandidate|null
     */
    public static function select(array $candidates, array &$shadowed = []): ?array
    {
        if ($candidates === []) {
            return null;
        }
        usort($candidates, static fn (array $a, array $b): int => $a['priority'] <=> $b['priority']);

        $head = null;
        // The current head's chain: the head and every payload it overrides,
        // directly or through the payloads it overrides. An implicit
        // replacement takes the route from all of them.
        $chain = [];
        foreach ($candidates as $c) {
            $overrides = $c['overrides'];
            if ($overrides === null || $overrides === '') {
                if ($head !== null) {
                    if ($c['priority'] === $head['priority']) {
                        throw new ConfigurationException(
                            "Two payloads declare the same route and neither overrides the other: {$head['class']} ({$head['file']}) and {$c['class']} ({$c['file']}). " .
                            "Only one would ever be reached. Give one of them overrides: {$head['class']}::class, or change its path or methods."
                        );
                    }
                    foreach ($chain as $member) {
                        $shadowed[] = ['winner' => $c, 'shadowed' => $member];
                    }
                }
                $head = $c;
                $chain = [$c];
                continue;
            }
            if ($head === null) {
                throw new ConfigurationException(
                    "Request {$c['class']} declares overrides of {$overrides}, but there is no request for this route to override. " .
                    "Remove the overrides attribute (registry is the single source of truth; registry payloads extend module base)."
                );
            }
            $headClass = $head['class'];
            if ($overrides !== $headClass) {
                throw new ConfigurationException(
                    "Request override chain violation: {$c['class']} tries to override {$overrides}, but the current head for this route is {$headClass}. " .
                    "You can only override the current head. Use overrides: {$headClass}::class to extend the chain."
                );
            }
            $head = $c;
            $chain[] = $c;
        }
        return $head;
    }

    /**
     * One winner per bucket, then the cross-bucket check. Refusals throw;
     * shadowed payloads and same-shape paths come back as reports.
     *
     * @param array<string, list<RouteCandidate>> $byRoute bucket key => candidates
     * @return array{winners: list<RouteCandidate>, shadowedBy: array<string, string>, reports: list<string>}
     */
    public static function elect(array $byRoute): array
    {
        $winners = [];
        $shadowedBy = [];
        $reports = [];
        foreach ($byRoute as $key => $candidates) {
            $shadowed = [];
            $selected = self::select($candidates, $shadowed);
            if ($selected === null) {
                continue;
            }
            foreach ($shadowed as $pair) {
                // The route's final owner, not the candidate that first replaced
                // this one: it may have lost the route in turn.
                $shadowedBy[$pair['shadowed']['class']] = $selected['class'];
                $reports[] = "{$pair['winner']['class']} ({$pair['winner']['file']}) replaces {$pair['shadowed']['class']} ({$pair['shadowed']['file']}) on the same route without declaring overrides: {$pair['shadowed']['class']} is never reached.";
            }
            $winners[$key] = $selected;
        }

        $conflicts = self::crossBucketConflicts($winners);
        if ($conflicts['refuse'] !== []) {
            throw new ConfigurationException(implode("\n", $conflicts['refuse']));
        }

        return ['winners' => array_values($winners), 'shadowedBy' => $shadowedBy, 'reports' => [...$reports, ...$conflicts['report']]];
    }

    /** Why a payload with a handler got no route: another one took it. */
    public static function shadowedHandlerMessage(string $class, string $winner): string
    {
        return "{$class} has a handler but never gets a request: {$winner} declares the same route from a higher source level and wins it. "
            . "Bind that handler to {$winner} instead, or make {$winner} extend {$class} (and declare overrides: {$class}::class), "
            . "or give one of them another path or methods.";
    }

    /**
     * Winners of DIFFERENT buckets that still compete for one request: the same
     * path in the same tenant scope with method sets that intersect (GET and
     * GET,POST) for a tenant that can reach both. The router reaches only the
     * first registered, so the other is refused here. Paths of the same shape with different parameter names
     * (/x/{id} and /x/{slug}) are returned as reports, not refused: a
     * requirement can still tell them apart.
     *
     * @param array<string, RouteCandidate> $winners bucket key (route key NUL scope signature) => winner
     * @return array{refuse: list<string>, report: list<string>}
     */
    public static function crossBucketConflicts(array $winners): array
    {
        $routes = [];
        foreach ($winners as $key => $winner) {
            if (str_starts_with($key, "hug\0")) {
                continue;
            }
            $path = is_string($winner['resolved']['path'] ?? null) ? $winner['resolved']['path'] : '';
            $methods = self::methods($winner['resolved']);
            $routes[] = ['path' => $path, 'shape' => (string) preg_replace('/\{[^}]+\}/', '{}', $path), 'methods' => $methods, 'winner' => $winner];
        }

        $refuse = [];
        $report = [];
        $count = count($routes);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $a = $routes[$i];
                $b = $routes[$j];
                $common = array_values(array_intersect($a['methods'], $b['methods']));
                if ($common === [] || $a['shape'] !== $b['shape'] || !self::scopesOverlap($a['winner']['tenantScopes'], $b['winner']['tenantScopes'])) {
                    continue;
                }
                $pair = "{$a['winner']['class']} ({$a['winner']['file']}) and {$b['winner']['class']} ({$b['winner']['file']})";
                if ($a['path'] === $b['path']) {
                    $refuse[] = "{$a['path']} answers " . implode(',', $common) . " in two payloads, {$pair}: only the first registered is ever reached. Give them disjoint methods, or merge them into one payload.";
                } else {
                    $report[] = "{$a['path']} and {$b['path']} have the same shape and both answer " . implode(',', $common) . ": {$pair}. Unless a requirement tells them apart, only the first registered is reached.";
                }
            }
        }

        return ['refuse' => $refuse, 'report' => $report];
    }

    /**
     * Whether one tenant can reach both routes. Two shared routes compete; two
     * scoped ones compete when some tenant is in both sets (a,b and b,c share
     * b). A scoped route beside a shared one does not: the router prefers the
     * scoped one for its tenants and falls back to the shared one for the rest.
     *
     * @param list<string> $a
     * @param list<string> $b
     */
    private static function scopesOverlap(array $a, array $b): bool
    {
        if ($a === [] || $b === []) {
            return $a === $b;
        }

        return array_intersect($a, $b) !== [];
    }

    /**
     * @param array<string, mixed> $resolved
     * @return list<string>
     */
    private static function methods(array $resolved): array
    {
        $methods = array_values(array_filter(
            is_array($resolved['methods'] ?? null) ? $resolved['methods'] : ['GET'],
            static fn (mixed $method): bool => is_string($method) && $method !== '',
        ));

        return $methods === [] ? ['GET'] : array_map('strtoupper', $methods);
    }
}
