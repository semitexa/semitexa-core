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
     * @param list<array{winner: RouteCandidate, shadowed: RouteCandidate, head: string}> $shadowed head: the one the winner would have to override
     * @param-out list<array{winner: RouteCandidate, shadowed: RouteCandidate, head: string}> $shadowed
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
                        $shadowed[] = ['winner' => $c, 'shadowed' => $member, 'head' => $head['class']];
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
     * $takenOver are the payloads of packages whose route an app has with one of
     * its own, declared or not: what the package bound to them may rest. An
     * update that brings a route must not stop an app that answers there already,
     * with the same methods or with more ({@see coveredByTheApp()}). Two packages
     * that compete are refused all the same, whoever answers.
     *
     * @param array<string, list<RouteCandidate>> $byRoute bucket key => candidates
     * @return array{winners: list<RouteCandidate>, shadowedBy: array<string, string>, takenOver: list<string>, reports: list<string>}
     */
    public static function elect(array $byRoute): array
    {
        $winners = [];
        $ofPackages = []; // as they would be without the app
        $shadowedBy = [];
        $takenOver = [];
        $reports = [];
        $coveredBy = self::coveredByTheApp($byRoute);
        foreach ($byRoute as $key => $candidates) {
            $ofPackage = self::select(array_values(array_filter($candidates, static fn (array $c): bool => $c['priority'] <= SourceOrigin::PRIORITY_PACKAGE)));
            if ($ofPackage !== null) {
                $ofPackages[$key] = $ofPackage;
            }
            if (isset($coveredBy[$key])) {
                continue;
            }
            $covered = array_merge(...array_values(array_intersect_key($byRoute, array_flip(array_keys($coveredBy, $key, true)))));
            $meant = false;
            foreach ($candidates as $i => $candidate) {
                // The chain below knows one bucket: said of a payload beside it, overrides only means that this was meant.
                if (in_array($candidate['overrides'], array_column($covered, 'class'), true)) {
                    $candidates[$i]['overrides'] = null;
                    $meant = true;
                }
            }
            $shadowed = [];
            $selected = self::select($candidates, $shadowed);
            if ($selected === null) {
                continue;
            }
            foreach ($shadowed as $pair) {
                // The route's final owner, not the candidate that first replaced
                // this one: it may have lost the route in turn.
                $shadowedBy[$pair['shadowed']['class']] = $selected['class'];
                $reports[] = "{$pair['winner']['class']} ({$pair['winner']['file']}) replaces {$pair['shadowed']['class']} ({$pair['shadowed']['file']}) on the same route without declaring overrides: {$pair['shadowed']['class']} is never reached. If that is meant, say overrides: {$pair['head']}::class on {$pair['winner']['class']}.";
            }
            // A payload overrides one other: of the app's own chain, the word is for the one that overrides none yet.
            $chain = array_column($candidates, null, 'class');
            $free = $selected;
            while (isset($chain[$free['overrides'] ?? ''])) {
                $free = $chain[$free['overrides']];
            }
            foreach ($meant ? [] : $covered as $lost) {
                $reports[] = "{$selected['class']} ({$selected['file']}) answers in place of {$lost['class']} ({$lost['file']}) on the same path, for every method and tenant that one has: {$lost['class']} is never reached. If that is meant, say overrides: {$lost['class']}::class on {$free['class']}.";
            }
            foreach ([...$candidates, ...$covered] as $candidate) {
                if ($selected['priority'] > SourceOrigin::PRIORITY_PACKAGE && $candidate['priority'] <= SourceOrigin::PRIORITY_PACKAGE) {
                    $takenOver[] = $candidate['class'];
                    $shadowedBy[$candidate['class']] = $selected['class'];
                }
            }
            $winners[$key] = $selected;
        }

        $conflicts = self::crossBucketConflicts($winners);
        $refuse = array_unique([...$conflicts['refuse'], ...self::crossBucketConflicts($ofPackages)['refuse']]);
        if ($refuse !== []) {
            throw new ConfigurationException(implode("\n", $refuse));
        }

        return ['winners' => array_values($winners), 'shadowedBy' => $shadowedBy, 'takenOver' => $takenOver, 'reports' => [...$reports, ...$conflicts['report']]];
    }

    /**
     * The routes of packages an app answers whole, with a payload of more
     * methods or tenants: POST of a package at a path where the app has GET and
     * POST. Of a route it answers in part nothing says who should have the
     * rest: {@see crossBucketConflicts()} judges that as any two routes. Which
     * values a {parameter} takes is the app's own to say, as it is on a route
     * with the same methods.
     *
     * @param array<string, list<RouteCandidate>> $byRoute bucket key => candidates
     * @return array<string, string> bucket key of a package's route => bucket key of the app's
     */
    private static function coveredByTheApp(array $byRoute): array
    {
        $own = $theirs = [];
        foreach ($byRoute as $key => $candidates) {
            $path = $candidates[0]['resolved']['path'] ?? null;
            if (!is_string($path) || str_starts_with($key, "hug\0")) {
                continue;
            }
            $ofTheApp = array_filter($candidates, static fn (array $c): bool => $c['priority'] > SourceOrigin::PRIORITY_PACKAGE);
            if ($ofTheApp !== []) {
                $own[$path][$key] = $candidates[0];
            } else {
                $theirs[$path][$key] = $candidates[0];
            }
        }
        $coveredBy = [];
        foreach ($theirs as $path => $routes) {
            foreach ($routes as $key => $their) {
                foreach ($own[$path] ?? [] as $by => $app) {
                    if (array_diff(self::methods($their['resolved']), self::methods($app['resolved'])) === []
                        && array_diff($their['tenantScopes'], $app['tenantScopes']) === []
                        && self::scopesOverlap($their['tenantScopes'], $app['tenantScopes'])) {
                        $coveredBy[$key] = $by;
                    }
                }
            }
        }

        return $coveredBy;
    }

    /**
     * Why a payload with a handler got no route: another one took it.
     *
     * @param list<string> $handlers the app's own, which it can bind to another payload
     */
    public static function shadowedHandlerMessage(string $class, string $winner, array $handlers = []): string
    {
        return "{$class} has a handler" . ($handlers === [] ? '' : ' (' . implode(', ', $handlers) . ')') . " but never gets a request: {$winner} declares the same route from a higher source level and wins it. "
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
