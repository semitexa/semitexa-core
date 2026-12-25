<?php

declare(strict_types=1);

namespace Semitexa\Core\Http;

use Semitexa\Core\Environment;
use Semitexa\Core\Request;

/**
 * Whether a request was sent from the machine the app runs on, under a name
 * only that machine resolves: the bar for a developer surface that answers
 * without a sign-in (the Observatory, the Explorer sandbox, the UI Workbench).
 *
 * APP_ENV=dev used to be enough, and the dev stack publishes the app port on
 * every interface: measured 2026-11-03, anyone on the same Wi-Fi read the
 * Observatory graph (300 KB of routes, handlers and files) and ran requests
 * through the Explorer sandbox at http://<laptop-ip>:<port>/. A page on any
 * site could do the same through DNS rebinding — its own name pointed at
 * 127.0.0.1 — since CrossSiteRead sees a same-origin request then.
 *
 * Two conditions, both required:
 *
 * - **The peer is this machine.** Loopback, or the container's default
 *   gateway: inside the image a request from the host (a browser on
 *   localhost:<port>, the shared local router) arrives from the bridge
 *   gateway, while one from another machine keeps its own address. Forwarded
 *   headers, when present, must name loopback or a Docker bridge
 *   gateway: the local router forwards the address it saw, and a browser on
 *   the host reaches it through its network's gateway (measured: 172.23.0.1).
 *   Only a gateway, x.y.0.1 in Docker's 172.16.0.0/12 pool: any other address
 *   there could be a machine on a LAN numbered from the same range. A network
 *   with its own subnet or gateway (docker network create --gateway) names
 *   its gateway exactly in DEV_LOCAL_GATEWAYS, comma-separated; its other
 *   addresses stay refused.
 * - **The Host is a local name**: localhost, *.localhost, a loopback literal or
 *   a *.test name (the local router's zone, resolved only here). A rebinding
 *   attacker controls only names that resolve publicly. No Host at all is
 *   left to the peer: rebinding needs a browser, which always sends one.
 *
 * From the gateway the bar is higher (tk-dev-surfaces-behind-a-proxy-without-xff).
 * A proxy on the same host with nginx's defaults (proxy_pass
 * http://127.0.0.1:<port>) arrives from the gateway too, names the upstream
 * as Host (127.0.0.1:<port>, or localhost:<port>), speaks HTTP/1.0 and sends
 * no X-Forwarded-For: on a public server in dev mode every visitor was this
 * machine. So a gateway peer needs:
 *
 * - a Host under *.localhost or *.test. Never a bare localhost or a loopback
 *   literal, which is what a proxy's upstream is called; a browser resolves
 *   *.localhost to loopback itself, and the CLI prints <project>.localhost.
 * - HTTP/1.1 or later when nothing says a proxy forwarded it: no browser
 *   speaks 1.0, nginx's default upstream does. The local router forwards
 *   (X-Forwarded-For), and its hop is checked above.
 * - no Via, and an X-Forwarded-Host or X-Forwarded-Server only under
 *   *.localhost or *.test: a proxy naming a public host is not the router.
 *
 * Not closed: a proxy that passes the visitor's Host through and forwards no
 * address (proxy_set_header Host $host alone, HAProxy without forwardfor). The
 * visitor then sends Host: x.localhost. Only a secret tells that apart.
 *
 * The shared local router (semitexa-router-proxy) reaches the app by its
 * container name on the project's network, so its peer address is its own
 * there, not the gateway (tk-dev-surfaces-refuse-the-router-hop): *.test
 * opened no Observatory. Inside a bridged container, a peer that is the
 * address the router's name resolves to on this network counts as this
 * machine, with the gateway's bar and one more: it must forward an
 * X-Forwarded-For of one hop, loopback or a gateway (the router binds
 * 127.0.0.1 only, so what it saw is the host), and no X-Real-Ip. Another
 * container on that network keeps its own address and is refused.
 *
 * The answer is trusted only on this container's own bridge (Fable's review):
 * the subnet of the default interface, never its gateway. When the router is
 * not on the network, Docker's DNS hands the name to the host's resolver,
 * whose DHCP search domain a hostile Wi-Fi answers with a LAN address; a LAN
 * peer never carries an address of the bridge. No X-Real-Ip: the nginx an
 * older scaffold started sets it and binds every interface, and where Docker
 * does not keep the source (the userland proxy on IPv6, rootless) it saw the
 * gateway for a LAN client; the Caddy router sets none. The name is looked up
 * in a Swoole coroutine with a 0.5 s limit and kept 10 s per worker (PHP's own
 * lookup blocked 5 s on an unknown name); outside the server it is not looked up.
 *
 * SEMITEXA_DEV_SURFACES=off makes no request this machine: for a server that
 * runs dev mode on purpose (a trial VM). A token still opens the Observatory.
 *
 * A request built in-process (a test, a CLI render) has no peer and counts as
 * local: Swoole sets remote_addr on every connection it accepts.
 */
final class ThisMachine
{
    /** Headers a proxy names the visitor's address in. */
    private const FORWARDING_HEADERS = ['X-Forwarded-For', 'X-Real-Ip', 'Forwarded', 'True-Client-Ip', 'Cf-Connecting-Ip'];

    /** Headers a proxy adds that name a host, not an address: under a local domain or refused. */
    private const FORWARDED_NAME_HEADERS = ['X-Forwarded-Host', 'X-Forwarded-Server'];

    /** Read once per worker: a running container keeps its network. */
    private static ?string $gateway = null;

    private static string $routeFile = '/proc/net/route';

    /** Docker creates it in every container; on a host it is absent. */
    private static string $containerMarker = '/.dockerenv';

    /** Read once per worker, like the gateway. */
    private static ?bool $bridged = null;

    private static string $sysNet = '/sys/class/net';

    /** The shared local router's container name (installer, docker-compose.router.yml). */
    private const ROUTER_NAME = 'semitexa-router-proxy';

    /** How long a worker keeps the router's addresses, found or not. */
    private const ROUTER_TTL = 10.0;

    /** @var list<string>|null */
    private static ?array $routerAddresses = null;

    private static float $routerResolvedAt = 0.0;

    /** @var (\Closure(string): list<string>)|null */
    private static ?\Closure $resolver = null;

    /** @var (\Closure(): float)|null */
    private static ?\Closure $clock = null;

    public static function sent(?Request $request): bool
    {
        if ($request === null) {
            return true;
        }

        if (strtolower(trim((string) Environment::getEnvValue('SEMITEXA_DEV_SURFACES', ''))) === 'off') {
            return false;
        }
        $peer = trim($request->getServer('remote_addr'));
        $router = !self::isLocalPeer($peer) && self::isLocalRouter($peer);
        if ((!self::isLocalPeer($peer) && !$router) || !self::forwardedFromHere($request)) {
            return false;
        }
        // The Caddy router names one hop, the host it saw, and sets no X-Real-Ip.
        if ($router && (preg_match('/^[^,]+$/', trim((string) $request->getHeader('X-Forwarded-For'))) !== 1
            || trim((string) $request->getHeader('X-Real-Ip')) !== '')) {
            return false;
        }
        $host = (string) $request->getHeader('Host');
        if ($peer === '' || self::isLoopback(self::unmapped($peer))) {
            return self::isLocalName($host);
        }

        return self::isLocalDomain($host)
            && self::forwardedNamesLocal($request)
            && self::speaksBrowserHttp($request);
    }

    /**
     * Whether a proxy passed a request on, by the names of its headers: whatever they hold, and whatever they
     * name. A proxy may tell the host it was asked for, or itself, and not the visitor. For a gate that lets in
     * any peer on this machine, whatever Host it names, as /metrics does.
     *
     * @param array<array-key, mixed> $headers
     */
    public static function isPassedOn(array $headers): bool
    {
        return preg_grep('/\A(?:' . implode('|', self::FORWARDING_HEADERS) . '|X-Forwarded-.*|Via)\z/i', array_keys($headers)) !== [];
    }

    /**
     * Where a request refused only for its Host would be let in: the same URL
     * under http://<project>.localhost:<port>, or null. For a developer who
     * opened http://localhost:<port>/__observatory from the host, which the
     * gateway rule refuses because a proxy's upstream is called that too. A
     * request that would still be refused under that name (nginx's default
     * upstream speaks HTTP/1.0, another machine's peer, a forwarded visitor)
     * gets null, so a stranger is not sent anywhere.
     *
     * The label is COMPOSE_PROJECT_NAME as one DNS label, or `app`: any
     * *.localhost name reaches the same port.
     */
    public static function localhostUrl(Request $request): ?string
    {
        $host = strtolower(trim((string) $request->getHeader('Host')));
        $name = self::withoutPort($host);
        if ($name !== 'localhost' && !self::isLoopback(self::unmapped($name))) {
            return null;
        }
        if (self::sent($request)) {
            return null;
        }
        // A port only where one can be told apart: name:port or [v6]:port.
        $port = (substr_count($host, ':') === 1 || str_starts_with($host, '[')) && preg_match('/:(\d{1,5})$/', $host, $m) === 1 ? ':' . $m[1] : '';
        $label = trim((string) preg_replace('/[^a-z0-9-]+/', '-', strtolower((string) Environment::getEnvValue('COMPOSE_PROJECT_NAME', ''))), '-');
        $label = rtrim(substr($label, 0, 63), '-');
        $local = ($label !== '' ? $label : 'app') . '.localhost' . $port;

        $headers = array_filter($request->headers, static fn ($key): bool => strtolower((string) $key) !== 'host', ARRAY_FILTER_USE_KEY);
        $renamed = new Request($request->method, $request->uri, ['Host' => $local] + $headers, $request->query, $request->post, $request->server, $request->cookies, $request->content, $request->files);
        if (!self::sent($renamed)) {
            return null;
        }
        // The path the client asked for (before a locale prefix was stripped),
        // and the query from wherever it is held: Swoole keeps it out of the
        // uri, in query_string (review, core#288).
        $query = $request->getQueryString();

        return 'http://' . $local . $request->getServedPath() . ($query !== '' ? '?' . $query : '');
    }

    /** *.localhost or *.test: a name, never a bare localhost or a loopback literal. */
    private static function isLocalDomain(string $host): bool
    {
        $name = self::withoutPort(strtolower(trim($host)));

        return (str_ends_with($name, '.localhost') && strlen($name) > 10)
            || (str_ends_with($name, '.test') && strlen($name) > 5);
    }

    /** No Via; X-Forwarded-Host and X-Forwarded-Server, when sent, name a local domain only. */
    private static function forwardedNamesLocal(Request $request): bool
    {
        $via = $request->getHeader('Via');
        if (is_string($via) && trim($via) !== '') {
            return false;
        }
        foreach (self::FORWARDED_NAME_HEADERS as $header) {
            $value = $request->getHeader($header);
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            foreach (explode(',', $value) as $name) {
                if (!self::isLocalDomain($name)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * HTTP/1.1 or later, unless a forwarding header says a proxy sent it (the
     * local router, whose hop forwardedFromHere checked). Unknown counts as 1.0.
     */
    private static function speaksBrowserHttp(Request $request): bool
    {
        foreach (self::FORWARDING_HEADERS as $header) {
            $value = $request->getHeader($header);
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }

        return preg_match('#^HTTP/(1\.1|[2-9])#i', trim($request->getServer('server_protocol'))) === 1;
    }

    private static function isLocalPeer(string $peer): bool
    {
        if ($peer === '') {
            return true;
        }
        $peer = self::unmapped($peer);

        // The default gateway is the host only inside a container (a Docker
        // bridge), or where DEV_LOCAL_GATEWAYS names it; run on a host itself
        // it is the LAN router, another machine, even one numbered x.y.0.1
        // in 172.16.0.0/12 like a bridge (172.20.0.1).
        return self::isLoopback($peer) || ($peer === self::gateway() && $peer !== ''
            && ((self::bridged() && self::isDockerGateway($peer)) || self::isConfiguredGateway($peer)));
    }

    /** The peer is the shared local router on this container's network. */
    private static function isLocalRouter(string $peer): bool
    {
        $peer = self::unmapped($peer);
        if (filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || !self::bridged() || !self::onOwnBridge($peer)) {
            return false;
        }

        return in_array($peer, self::routerAddresses(), true);
    }

    /** In the default interface's directly connected IPv4 subnet, and not its gateway. */
    private static function onOwnBridge(string $address): bool
    {
        $iface = self::defaultInterface();
        $long = ip2long($address);
        if ($iface === '' || $long === false || $address === self::gateway()) {
            return false;
        }
        $lines = is_readable(self::$routeFile) ? (file(self::$routeFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        foreach (array_slice($lines, 1) as $line) {
            $fields = preg_split('/\s+/', trim($line)) ?: [];
            if (($fields[0] ?? '') !== $iface || ($fields[1] ?? '00000000') === '00000000' || ($fields[2] ?? '') !== '00000000'
                || preg_match('/^[0-9A-Fa-f]{8}$/', $fields[1]) !== 1 || preg_match('/^[0-9A-Fa-f]{8}$/', $fields[7] ?? '') !== 1) {
                continue;
            }
            $destination = self::routeAddress($fields[1]);
            $mask = self::routeAddress($fields[7]);
            if ($mask !== 0 && ($long & $mask) === $destination) {
                return true;
            }
        }

        return false;
    }

    /** /proc/net/route's little-endian hex as an IPv4 number: 000012AC is 172.18.0.0. */
    private static function routeAddress(string $hex): int
    {
        return (int) hexdec(implode('', array_reverse(str_split($hex, 2))));
    }

    /** @return list<string> */
    private static function routerAddresses(): array
    {
        $now = self::$clock !== null ? (self::$clock)() : microtime(true);
        if (self::$routerAddresses !== null && $now - self::$routerResolvedAt < self::ROUTER_TTL) {
            return self::$routerAddresses;
        }
        self::$routerResolvedAt = $now;
        if (self::$resolver !== null) {
            return self::$routerAddresses = (self::$resolver)(self::ROUTER_NAME);
        }
        // Only in a coroutine, by Swoole's resolver with a limit. PHP's blocks
        // the process, 5 s for a name nobody answers (measured in the image);
        // outside the server (a CLI render, a test) no dev surface is served.
        if (!class_exists(\Swoole\Coroutine::class, false) || \Swoole\Coroutine::getCid() <= 0) {
            return self::$routerAddresses = [];
        }
        $address = \Swoole\Coroutine\System::gethostbyname(self::ROUTER_NAME, AF_INET, 0.5);

        return self::$routerAddresses = is_string($address) && $address !== '' ? [$address] : [];
    }

    /** Every address a forwarding header names is loopback or a Docker bridge gateway. */
    private static function forwardedFromHere(Request $request): bool
    {
        foreach (self::FORWARDING_HEADERS as $header) {
            $value = $request->getHeader($header);
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            if ($header === 'Forwarded') {
                // `for` as a parameter of its own: `notfor=127.0.0.1` names no hop.
                preg_match_all('/(?:^|[;,])\s*for\s*=\s*"?\[?([^\]";,\s]+)/i', $value, $matches);
                $hops = $matches[1];
                if ($hops === []) {
                    return false;
                }
            } else {
                $hops = explode(',', $value);
            }
            foreach ($hops as $hop) {
                $address = self::unmapped(self::withoutPort(trim($hop)));
                // The same rule as the peer: a proxy on a host forwarding a LAN
                // router numbered x.y.0.1 names another machine.
                if (!self::isLoopback($address) && !(self::bridged() && self::isDockerGateway($address)) && !self::isConfiguredGateway($address)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function isLocalName(string $host): bool
    {
        $host = strtolower(trim($host));
        if ($host === '') {
            // Rebinding needs a browser, and a browser always names the host;
            // a client without one (HTTP/1.0, a raw socket) is left to the peer.
            return true;
        }
        $name = self::withoutPort($host);
        if ($name === 'localhost' || str_ends_with($name, '.localhost') || str_ends_with($name, '.test')) {
            return true;
        }

        return self::isLoopback(self::unmapped($name));
    }

    private static function isLoopback(string $address): bool
    {
        if ($address === '::1') {
            return true;
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($address, '127.');
    }

    /** x.y.0.1 in 172.16.0.0/12: the gateway Docker gives each network it numbers from its default pool. */
    private static function isDockerGateway(string $address): bool
    {
        $long = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? ip2long($address) : false;

        return $long !== false && ($long & 0xFFF00000) === 0xAC100000 && ($long & 0xFFFF) === 1;
    }

    /** An address DEV_LOCAL_GATEWAYS names, compared by value (fd00::1 is fd00:0:0:0:0:0:0:1). */
    private static function isConfiguredGateway(string $address): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return false;
        }
        foreach (explode(',', (string) Environment::getEnvValue('DEV_LOCAL_GATEWAYS', '')) as $gateway) {
            if (@inet_pton(self::unmapped(trim($gateway))) === $packed) {
                return true;
            }
        }

        return false;
    }

    /** `::ffff:a.b.c.d` (an IPv4 client on a dual-stack listener) is a.b.c.d. */
    private static function unmapped(string $address): string
    {
        $address = strtolower($address);
        if (str_starts_with($address, '::ffff:') && filter_var(substr($address, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return substr($address, 7);
        }

        return $address;
    }

    /** `host:port`, `[::1]:443` and `[::1]` lose the port and the brackets. */
    private static function withoutPort(string $hostOrAddress): string
    {
        if (str_starts_with($hostOrAddress, '[')) {
            $end = strpos($hostOrAddress, ']');

            return $end === false ? $hostOrAddress : substr($hostOrAddress, 1, $end - 1);
        }

        return substr_count($hostOrAddress, ':') === 1 ? explode(':', $hostOrAddress, 2)[0] : $hostOrAddress;
    }

    /** The default route's gateway, '' when there is none to read (not Linux, no network). */
    private static function gateway(): string
    {
        if (self::$gateway !== null) {
            return self::$gateway;
        }
        self::$gateway = '';
        $lines = is_readable(self::$routeFile) ? (file(self::$routeFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        foreach (array_slice($lines, 1) as $line) {
            $fields = preg_split('/\s+/', trim($line)) ?: [];
            if (($fields[1] ?? '') === '00000000' && isset($fields[2]) && preg_match('/^[0-9A-Fa-f]{8}$/', $fields[2]) === 1) {
                // Little-endian hex: 010012AC is 172.18.0.1.
                self::$gateway = implode('.', array_reverse(array_map('hexdec', str_split($fields[2], 2))));
                break;
            }
        }

        return self::$gateway;
    }

    /**
     * In a container on a Docker bridge network, where an x.y.0.1 gateway is
     * the bridge to the host. Proven, not assumed: there the default route
     * leaves through one end of a veth pair, whose iflink names its peer
     * (measured in the image: eth0 ifindex 2, iflink 291). A container on the
     * host's network (--network host, with or without --bridge=none) has
     * /.dockerenv too, but routes through the host's own interface, whose
     * iflink is its ifindex.
     */
    private static function bridged(): bool
    {
        if (self::$bridged !== null) {
            return self::$bridged;
        }
        $iface = self::defaultInterface();
        if (!is_file(self::$containerMarker) || preg_match('/^[A-Za-z0-9_.@-]+$/', $iface) !== 1) {
            return self::$bridged = false;
        }
        $index = @file_get_contents(self::$sysNet . '/' . $iface . '/ifindex');
        $link = @file_get_contents(self::$sysNet . '/' . $iface . '/iflink');

        return self::$bridged = is_string($index) && is_string($link)
            && trim($index) !== '' && trim($link) !== '' && trim($index) !== trim($link);
    }

    /** The interface the default route leaves through, '' when there is none. */
    private static function defaultInterface(): string
    {
        $lines = is_readable(self::$routeFile) ? (file(self::$routeFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        foreach (array_slice($lines, 1) as $line) {
            $fields = preg_split('/\s+/', trim($line)) ?: [];
            if (($fields[1] ?? '') === '00000000') {
                return $fields[0];
            }
        }

        return '';
    }

    /** @internal for tests: read interfaces from another directory. */
    public static function useSysNet(string $path): void
    {
        self::$sysNet = $path;
        self::$bridged = null;
    }

    /** @internal for tests: decide "in a container" by another file. */
    public static function useContainerMarker(string $path): void
    {
        self::$containerMarker = $path;
        self::$bridged = null;
    }

    /**
     * @internal for tests: look the router's name up with this instead of DNS; null restores DNS.
     *
     * @param (\Closure(string): list<string>)|null $resolver
     */
    public static function useResolver(?\Closure $resolver): void
    {
        self::$resolver = $resolver;
        self::$routerAddresses = null;
    }

    /**
     * @internal for tests: tell the time for the router cache with this; null restores the clock.
     *
     * @param (\Closure(): float)|null $clock
     */
    public static function useClock(?\Closure $clock): void
    {
        self::$clock = $clock;
    }

    /** @internal for tests: read the route table from another file. */
    public static function useRouteFile(string $path): void
    {
        self::$routeFile = $path;
        self::$gateway = null;
        self::$bridged = null;
    }
}
