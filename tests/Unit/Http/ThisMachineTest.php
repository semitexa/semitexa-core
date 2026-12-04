<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\ThisMachine;
use Semitexa\Core\Request;

/**
 * Who may reach a developer surface that answers without a sign-in. The
 * peers are the ones measured on the dev stack 2026-11-03: the host (direct
 * and through the local router) arrives from the bridge gateway 172.18.0.1,
 * a request to the laptop's Wi-Fi address keeps that address.
 */
final class ThisMachineTest extends TestCase
{
    private string $routeFile = '';

    private string $sysNet = '';

    private string|false $gateways = false;

    private string|false $surfaces = false;

    private string|false $composeName = false;

    protected function setUp(): void
    {
        // An empty process value, not an unset one: unset, a DEV_LOCAL_GATEWAYS
        // in the project's .env would answer instead and change the cases.
        $this->gateways = getenv('DEV_LOCAL_GATEWAYS');
        putenv('DEV_LOCAL_GATEWAYS=');
        $this->surfaces = getenv('SEMITEXA_DEV_SURFACES');
        putenv('SEMITEXA_DEV_SURFACES=');
        // The localhost label reads it; empty here, so a project .env does not name the cases.
        $this->composeName = getenv('COMPOSE_PROJECT_NAME');
        putenv('COMPOSE_PROJECT_NAME=');
        $this->routeFile = (string) tempnam(sys_get_temp_dir(), 'route');
        file_put_contents($this->routeFile, "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\n"
            . "eth0\t00000000\t010012AC\t0003\t0\t0\t0\t00000000\n"
            . "eth0\t000012AC\t00000000\t0001\t0\t0\t0\t0000FFFF\n");
        ThisMachine::useRouteFile($this->routeFile);
        // In a container on a bridge network, as the image runs (eth0 is one
        // end of a veth pair: ifindex 2, iflink 291); host cases set their own.
        ThisMachine::useContainerMarker($this->routeFile);
        $this->sysNet = $this->routeFile . '.net';
        $this->iface('eth0', 2, 291);
        ThisMachine::useSysNet($this->sysNet);
        // No local router unless a case names one: never this machine's DNS.
        ThisMachine::useResolver(static fn (string $name): array => []);
    }

    private function iface(string $name, int $index, int $link): void
    {
        @mkdir($this->sysNet . '/' . $name, 0777, true);
        file_put_contents($this->sysNet . '/' . $name . '/ifindex', $index . "\n");
        file_put_contents($this->sysNet . '/' . $name . '/iflink', $link . "\n");
        ThisMachine::useSysNet($this->sysNet);
    }

    protected function tearDown(): void
    {
        @unlink($this->routeFile);
        foreach (glob($this->sysNet . '/*/*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($this->sysNet . '/*') ?: [] as $dir) {
            @rmdir($dir);
        }
        @rmdir($this->sysNet);
        ThisMachine::useRouteFile('/proc/net/route');
        ThisMachine::useContainerMarker('/.dockerenv');
        ThisMachine::useSysNet('/sys/class/net');
        ThisMachine::useResolver(null);
        ThisMachine::useClock(null);
        putenv($this->gateways === false ? 'DEV_LOCAL_GATEWAYS' : 'DEV_LOCAL_GATEWAYS=' . $this->gateways);
        putenv($this->surfaces === false ? 'SEMITEXA_DEV_SURFACES' : 'SEMITEXA_DEV_SURFACES=' . $this->surfaces);
        putenv($this->composeName === false ? 'COMPOSE_PROJECT_NAME' : 'COMPOSE_PROJECT_NAME=' . $this->composeName);
    }

    /** @return iterable<string, array{string, array<string, string>, bool}> */
    public static function requests(): iterable
    {
        yield 'curl inside the container' => ['127.0.0.1', ['Host' => 'localhost:9507'], true];
        // verify:accept-test-change tk-dev-surfaces-behind-a-proxy-without-xff: from the gateway a bare localhost is what nginx's default upstream sends; the host's browser uses <project>.localhost
        yield 'a browser on the host, localhost:<port>: a proxy upstream looks the same' => ['172.18.0.1', ['Host' => 'localhost:9507'], false];
        yield 'a browser on the host, <project>.localhost:<port>' => ['172.18.0.1', ['Host' => 'shop.localhost:9507'], true];
        yield 'the local router, a *.test name' => ['172.18.0.1', ['Host' => 'dev.semitexa.test', 'X-Real-Ip' => '172.23.0.1', 'X-Forwarded-For' => '172.23.0.1'], true];
        // verify:accept-test-change tk-dev-surfaces-behind-a-proxy-without-xff: the mapped gateway still counts, under a local domain; a loopback literal from it does not
        yield 'a dual-stack listener maps the gateway' => ['::ffff:172.18.0.1', ['Host' => 'shop.localhost:9507'], true];
        yield 'a dual-stack listener maps the gateway, a loopback literal Host' => ['::ffff:172.18.0.1', ['Host' => '127.0.0.1:9507'], false];
        yield 'IPv6 loopback' => ['::1', ['Host' => '[::1]:9507'], true];
        yield 'a *.localhost name' => ['172.18.0.1', ['Host' => 'app.localhost:9507'], true];
        yield 'no peer: built in-process' => ['', ['Host' => 'localhost'], true];

        yield 'another machine on the Wi-Fi, straight to the port' => ['192.168.100.7', ['Host' => '192.168.100.2:9507'], false];
        yield 'another machine sending a local Host' => ['192.168.100.7', ['Host' => 'dev.semitexa.test'], false];
        yield 'another machine through a router listening on every interface' => ['172.18.0.1', ['Host' => 'dev.semitexa.test', 'X-Real-Ip' => '192.168.100.7', 'X-Forwarded-For' => '192.168.100.7'], false];
        yield 'a client prepending loopback to the chain' => ['172.18.0.1', ['Host' => 'dev.semitexa.test', 'X-Forwarded-For' => '127.0.0.1, 192.168.100.7'], false];
        yield 'a router hop naming a LAN host numbered from 172.16/12' => ['172.18.0.1', ['Host' => 'dev.semitexa.test', 'X-Forwarded-For' => '172.20.1.9'], false];
        yield 'RFC 7239 Forwarded naming another machine' => ['172.18.0.1', ['Host' => 'dev.semitexa.test', 'Forwarded' => 'for=192.168.100.7;proto=http'], false];
        yield 'RFC 7239 Forwarded whose only for is part of another name' => ['172.18.0.1', ['Host' => 'dev.semitexa.test', 'Forwarded' => 'notfor=127.0.0.1'], false];
        yield 'RFC 7239 Forwarded with for after another parameter' => ['172.18.0.1', ['Host' => 'dev.semitexa.test', 'Forwarded' => 'proto=http;for=127.0.0.1'], true];
        yield 'RFC 7239 Forwarded: a second element names another machine' => ['172.18.0.1', ['Host' => 'dev.semitexa.test', 'Forwarded' => 'for=127.0.0.1, for=192.168.100.7'], false];
        yield 'RFC 7239 Forwarded with an obfuscated hop' => ['172.18.0.1', ['Host' => 'dev.semitexa.test', 'Forwarded' => 'for=_hidden'], false];
        yield 'DNS rebinding: a public name pointed at loopback' => ['172.18.0.1', ['Host' => 'rebind.evil.example:9507'], false];
        yield 'the laptop calling its own Wi-Fi address' => ['192.168.100.2', ['Host' => '192.168.100.2:9507'], false];
        yield 'no Host header from loopback (HTTP/1.0, a raw socket)' => ['127.0.0.1', [], true];
        yield 'no Host header from another machine' => ['192.168.100.7', [], false];
        yield 'a container on the bridge that is not the gateway' => ['172.18.0.9', ['Host' => 'localhost'], false];
        // A trial project in dev mode on a public VM (tk-dev-surfaces-closed-on-public-host):
        // Caddy on the host terminates TLS and replaces X-Forwarded-For with the visitor.
        yield 'public VM: a visitor straight to the published port' => ['203.0.113.9', ['Host' => 'trial.example.com:9507'], false];
        yield 'public VM: Caddy on the host, the visitor in X-Forwarded-For' => ['172.18.0.1', ['Host' => 'trial.example.com', 'X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https'], false];
        yield 'public VM: a visitor sending a *.test Host through Caddy' => ['172.18.0.1', ['Host' => 'dev.semitexa.test', 'X-Forwarded-For' => '203.0.113.9'], false];
        yield 'public VM: a proxy appending the visitor to a forged loopback chain' => ['172.18.0.1', ['Host' => 'trial.example.com', 'X-Forwarded-For' => '127.0.0.1, 203.0.113.9'], false];
        yield 'public VM: a proxy that keeps the Host and sends no X-Forwarded-For' => ['172.18.0.1', ['Host' => 'trial.example.com'], false];
        // A dev-mode project behind nginx's defaults on the same host (tk-dev-surfaces-behind-a-proxy-without-xff):
        // the upstream as Host, HTTP/1.0, no X-Forwarded-For, the visitor's own headers passed through.
        yield 'nginx default: proxy_pass http://127.0.0.1:<port>' => ['172.18.0.1', ['Host' => '127.0.0.1:9507', 'Connection' => 'close'], false, 'HTTP/1.0'];
        yield 'nginx default: proxy_pass http://localhost:<port>' => ['172.18.0.1', ['Host' => 'localhost:9507', 'Connection' => 'close'], false, 'HTTP/1.0'];
        yield 'nginx default with proxy_http_version 1.1' => ['172.18.0.1', ['Host' => '127.0.0.1:9507'], false];
        yield 'a proxy upstream named under *.localhost, HTTP/1.0' => ['172.18.0.1', ['Host' => 'app.localhost:9507'], false, 'HTTP/1.0'];
        yield 'no protocol known from the gateway' => ['172.18.0.1', ['Host' => 'shop.localhost:9507'], false, ''];
        yield 'HTTP/2 from the gateway' => ['172.18.0.1', ['Host' => 'shop.localhost:9507'], true, 'HTTP/2'];
        yield 'the local router (nginx, HTTP/1.0 upstream) forwarding the host' => ['172.18.0.1', ['Host' => 'dev.semitexa.test', 'X-Forwarded-For' => '172.23.0.1', 'X-Forwarded-Proto' => 'https'], true, 'HTTP/1.0'];
        yield 'a proxy that says Via' => ['172.18.0.1', ['Host' => 'shop.localhost:9507', 'Via' => '1.1 edge'], false];
        yield 'a proxy naming a public X-Forwarded-Host' => ['172.18.0.1', ['Host' => 'shop.localhost:9507', 'X-Forwarded-Host' => 'trial.example.com'], false];
        yield 'a proxy naming a public X-Forwarded-Server' => ['172.18.0.1', ['Host' => 'shop.localhost:9507', 'X-Forwarded-Server' => 'edge.example.com'], false];
        yield 'an X-Forwarded-Host under *.test' => ['172.18.0.1', ['Host' => 'dev.semitexa.test', 'X-Forwarded-Host' => 'dev.semitexa.test'], true];
        yield 'Cloudflare naming the visitor' => ['172.18.0.1', ['Host' => 'shop.localhost:9507', 'Cf-Connecting-Ip' => '203.0.113.9'], false];
        yield 'a Host with a trailing dot' => ['172.18.0.1', ['Host' => 'shop.localhost.:9507'], false];
        yield 'an upper-case Host' => ['172.18.0.1', ['Host' => 'SHOP.LOCALHOST:9507'], true];
        yield 'the bare zone as a name' => ['172.18.0.1', ['Host' => '.localhost:9507'], false];
    }

    /** @param array<string, string> $headers */
    #[Test]
    #[DataProvider('requests')]
    public function decides_whether_this_machine_sent_the_request(string $peer, array $headers, bool $local, string $protocol = 'HTTP/1.1'): void
    {
        $server = $peer === '' ? [] : ['remote_addr' => $peer];
        if ($protocol !== '') {
            $server['server_protocol'] = $protocol;
        }
        $request = new Request('GET', '/__observatory/graph', $headers, [], [], $server, []);

        self::assertSame($local, ThisMachine::sent($request));
    }

    #[Test]
    public function without_a_route_table_only_loopback_is_this_machine(): void
    {
        ThisMachine::useRouteFile($this->routeFile . '.missing');

        self::assertTrue(ThisMachine::sent(new Request('GET', '/', ['Host' => 'localhost'], [], [], ['remote_addr' => '127.0.0.1'], [])));
        // A Host and protocol the gateway would pass with, so only the missing route table refuses it.
        self::assertFalse(ThisMachine::sent(new Request('GET', '/', ['Host' => 'shop.localhost'], [], [], ['remote_addr' => '172.18.0.1', 'server_protocol' => 'HTTP/1.1'], [])));
    }

    #[Test]
    public function a_router_hop_from_a_custom_bridge_gateway_counts_only_when_configured(): void
    {
        $through = static fn (string $hop): bool => ThisMachine::sent(new Request('GET', '/', ['Host' => 'dev.semitexa.test', 'X-Forwarded-For' => $hop], [], [], ['remote_addr' => '172.18.0.1'], []));
        self::assertFalse($through('172.23.1.1'), 'not the x.y.0.1 pattern, and not configured');

        putenv('DEV_LOCAL_GATEWAYS=10.9.0.254, 172.23.1.1, fd00::1');
        self::assertTrue($through('172.23.1.1'));
        self::assertTrue($through('10.9.0.254'));
        self::assertTrue($through('[fd00:0:0:0:0:0:0:1]'), 'an IPv6 gateway is matched by value, not spelling');
        self::assertFalse($through('172.23.1.9'), 'another address on that bridge is still refused');
    }

    /**
     * tk-dev-surfaces-refuse-the-router-hop: the shared router reaches the app
     * by container name on the project's network, so its peer is its own
     * address there (measured: 172.18.0.7), not the gateway. It forwards the
     * host it saw (the router_default gateway) and the *.test name.
     */
    #[Test]
    public function the_local_routers_hop_is_this_machine_and_another_container_is_not(): void
    {
        $asked = [];
        ThisMachine::useResolver(static function (string $name) use (&$asked): array {
            $asked[] = $name;

            return ['172.18.0.7'];
        });
        $via = static fn (string $peer, array $headers): bool => ThisMachine::sent(new Request('GET', '/__observatory', $headers, [], [], ['remote_addr' => $peer, 'server_protocol' => 'HTTP/1.1'], []));
        $router = ['Host' => 'dev.semitexa.test', 'X-Forwarded-For' => '172.23.0.1', 'X-Forwarded-Host' => 'dev.semitexa.test', 'X-Forwarded-Proto' => 'http'];

        self::assertTrue($via('172.18.0.7', $router), 'the router, forwarding the host');
        self::assertSame(['semitexa-router-proxy'], $asked, 'by its container name');
        self::assertTrue($via('::ffff:172.18.0.7', $router), 'on a dual-stack listener too');
        self::assertFalse($via('172.18.0.5', $router), 'another container on the network keeps its own address');
        self::assertFalse($via('172.18.0.7', ['X-Forwarded-For' => '192.168.1.20'] + $router), 'a visitor from the LAN, forwarded');
        self::assertFalse($via('172.18.0.7', ['X-Forwarded-For' => ''] + $router), 'a hop that forwards no one');
        self::assertFalse($via('172.18.0.7', ['X-Forwarded-For' => '172.23.0.1, 172.23.0.1'] + $router), 'the Caddy router names one hop');
        self::assertFalse($via('172.18.0.7', ['X-Real-Ip' => '172.23.0.1'] + $router), "an older scaffold's nginx router, on every interface");
        self::assertFalse($via('172.18.0.7', ['Host' => 'localhost'] + $router), "the gateway's bar: a proxy upstream's name");
        self::assertFalse($via('172.18.0.7', ['Host' => 'shop.example.com'] + $router), 'a public name');
        self::assertFalse($via('172.18.0.7', ['Via' => '1.1 cdn'] + $router), 'through another proxy');
        self::assertFalse($via('172.18.0.7', ['X-Forwarded-Host' => 'shop.example.com'] + $router), 'a proxy naming a public host');

        putenv('SEMITEXA_DEV_SURFACES=off');
        self::assertFalse($via('172.18.0.7', $router), 'off closes it too');
    }

    #[Test]
    public function the_router_is_trusted_only_inside_a_bridged_container(): void
    {
        ThisMachine::useResolver(static fn (string $name): array => ['172.18.0.7']);
        $router = new Request('GET', '/__observatory', ['Host' => 'dev.semitexa.test', 'X-Forwarded-For' => '172.23.0.1'], [], [], ['remote_addr' => '172.18.0.7', 'server_protocol' => 'HTTP/1.1'], []);
        self::assertTrue(ThisMachine::sent($router));

        // On a host, an address a name resolves to is another machine like any other.
        ThisMachine::useContainerMarker($this->routeFile . '.absent');
        self::assertFalse(ThisMachine::sent($router));
    }

    /**
     * Fable's review: with the router off the network, Docker's DNS asks the
     * host's resolver, and a hostile Wi-Fi answers the name under its search
     * domain with a LAN address that then reaches a port published on 0.0.0.0.
     */
    #[Test]
    public function a_name_answered_off_this_containers_bridge_is_not_the_router(): void
    {
        $peer = static fn (string $address): bool => ThisMachine::sent(new Request('GET', '/__observatory', ['Host' => 'dev.semitexa.test', 'X-Forwarded-For' => '127.0.0.1'], [], [], ['remote_addr' => $address, 'server_protocol' => 'HTTP/1.1'], []));
        foreach (['192.168.1.66', '172.19.0.7', '10.0.0.5'] as $lan) {
            ThisMachine::useResolver(static fn (string $name): array => [$lan]);
            self::assertFalse($peer($lan), $lan . ' is not on 172.18.0.0/16');
        }

        // A bridge route on another interface is not this container's own bridge.
        file_put_contents($this->routeFile, "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\n"
            . "eth0\t00000000\t010012AC\t0003\t0\t0\t0\t00000000\n"
            . "eth1\t000012AC\t00000000\t0001\t0\t0\t0\t0000FFFF\n");
        ThisMachine::useRouteFile($this->routeFile);
        ThisMachine::useResolver(static fn (string $name): array => ['172.18.0.7']);
        self::assertFalse($peer('172.18.0.7'));
    }

    #[Test]
    public function the_routers_address_is_kept_ten_seconds_found_or_not(): void
    {
        $now = 1000.0;
        $calls = 0;
        $answer = [];
        ThisMachine::useClock(static function () use (&$now): float {
            return $now;
        });
        ThisMachine::useResolver(static function (string $name) use (&$calls, &$answer): array {
            $calls++;

            return $answer;
        });
        $router = static fn (): bool => ThisMachine::sent(new Request('GET', '/', ['Host' => 'dev.semitexa.test', 'X-Forwarded-For' => '172.23.0.1'], [], [], ['remote_addr' => '172.18.0.7', 'server_protocol' => 'HTTP/1.1'], []));

        self::assertFalse($router(), 'not found');
        $answer = ['172.18.0.7'];
        $now += 9.9;
        self::assertFalse($router(), 'the miss is kept');
        self::assertSame(1, $calls);
        $now += 0.2;
        self::assertTrue($router(), 'asked again after 10 s');
        self::assertSame(2, $calls);
        $answer = [];
        $now += 9.9;
        self::assertTrue($router(), 'the answer is kept');
        self::assertSame(2, $calls);
    }

    #[Test]
    public function outside_the_server_the_router_hop_is_refused_without_waiting(): void
    {
        // Restored DNS, no coroutine (a test, a CLI render): PHP's lookup blocked 5 s on an unknown name.
        ThisMachine::useResolver(null);
        $started = microtime(true);
        self::assertFalse(ThisMachine::sent(new Request('GET', '/', ['Host' => 'dev.semitexa.test', 'X-Forwarded-For' => '172.23.0.1'], [], [], ['remote_addr' => '172.18.0.7', 'server_protocol' => 'HTTP/1.1'], [])));
        self::assertLessThan(0.5, microtime(true) - $started);
    }

    #[Test]
    public function a_default_gateway_that_is_a_lan_router_is_another_machine(): void
    {
        // Run on a host, not in the image: the default route leads to the router.
        file_put_contents($this->routeFile, "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\n"
            . "wlan0\t00000000\t0101A8C0\t0003\t0\t0\t0\t00000000\n");
        ThisMachine::useRouteFile($this->routeFile);
        $fromRouter = new Request('GET', '/', ['Host' => 'shop.localhost:9507'], [], [], ['remote_addr' => '192.168.1.1', 'server_protocol' => 'HTTP/1.1'], []);

        self::assertFalse(ThisMachine::sent($fromRouter), 'the router is not this machine');

        putenv('DEV_LOCAL_GATEWAYS=192.168.1.1');
        self::assertTrue(ThisMachine::sent($fromRouter), 'unless the operator names it as a local gateway');
    }

    #[Test]
    public function on_a_host_a_router_numbered_like_a_docker_bridge_is_another_machine(): void
    {
        // A LAN on 172.20.0.0/16: its router is 172.20.0.1, the x.y.0.1 a bridge would have.
        file_put_contents($this->routeFile, "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\n"
            . "eth0\t00000000\t010014AC\t0003\t0\t0\t0\t00000000\n");
        ThisMachine::useRouteFile($this->routeFile);
        $fromRouter = new Request('GET', '/', ['Host' => 'shop.localhost:9507'], [], [], ['remote_addr' => '172.20.0.1', 'server_protocol' => 'HTTP/1.1'], []);

        ThisMachine::useContainerMarker($this->routeFile . '.absent');
        self::assertFalse(ThisMachine::sent($fromRouter), 'on a host the default gateway is a router');

        ThisMachine::useContainerMarker($this->routeFile);
        self::assertTrue(ThisMachine::sent($fromRouter), 'in a container the same address is the bridge to the host');
    }

    #[Test]
    public function a_container_on_the_host_network_does_not_trust_a_bridge_numbered_router(): void
    {
        // --network host (here with --bridge=none: no docker0 or br-* route at
        // all): /.dockerenv exists, but the default route leaves through the
        // host's own NIC, whose iflink is its ifindex.
        file_put_contents($this->routeFile, "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\n"
            . "enp3s0\t00000000\t010014AC\t0003\t0\t0\t0\t00000000\n");
        ThisMachine::useRouteFile($this->routeFile);
        $this->iface('enp3s0', 2, 2);
        $fromRouter = new Request('GET', '/', ['Host' => 'shop.localhost:9507'], [], [], ['remote_addr' => '172.20.0.1', 'server_protocol' => 'HTTP/1.1'], []);

        self::assertFalse(ThisMachine::sent($fromRouter), 'the host network: 172.20.0.1 is the LAN router');

        putenv('DEV_LOCAL_GATEWAYS=172.20.0.1');
        self::assertTrue(ThisMachine::sent($fromRouter), 'unless the operator names it');
    }

    #[Test]
    public function a_proxy_on_a_host_forwarding_a_bridge_numbered_router_names_another_machine(): void
    {
        ThisMachine::useContainerMarker($this->routeFile . '.absent');
        $forwarded = new Request('GET', '/', ['Host' => 'localhost:9507', 'X-Forwarded-For' => '172.20.0.1'], [], [], ['remote_addr' => '127.0.0.1'], []);

        self::assertFalse(ThisMachine::sent($forwarded), 'on a host the forwarded hop is a LAN router');

        ThisMachine::useContainerMarker($this->routeFile);
        self::assertTrue(ThisMachine::sent($forwarded), 'in a bridged container the same hop is the bridge');
    }

    #[Test]
    public function dev_surfaces_off_makes_no_request_this_machine(): void
    {
        $inside = new Request('GET', '/', ['Host' => 'localhost:9507'], [], [], ['remote_addr' => '127.0.0.1', 'server_protocol' => 'HTTP/1.1'], []);
        self::assertTrue(ThisMachine::sent($inside), 'on: curl inside the container is this machine');

        putenv('SEMITEXA_DEV_SURFACES=off');
        self::assertFalse(ThisMachine::sent($inside), 'off: not even loopback');
        self::assertFalse(ThisMachine::sent(new Request('GET', '/', ['Host' => 'shop.localhost:9507'], [], [], ['remote_addr' => '172.18.0.1', 'server_protocol' => 'HTTP/1.1'], [])));
    }

    /** @return iterable<string, array{string, array<string, string>, ?string, 3?: string}> */
    public static function localhostUrls(): iterable
    {
        yield 'a browser on the host, localhost:<port>' => ['172.18.0.1', ['Host' => 'localhost:9507'], 'http://app.localhost:9507/__observatory/graph?x=1'];
        yield 'a browser on the host, 127.0.0.1:<port>' => ['172.18.0.1', ['Host' => '127.0.0.1:9507'], 'http://app.localhost:9507/__observatory/graph?x=1'];
        yield 'a browser on the host, [::1]:<port>' => ['::ffff:172.18.0.1', ['Host' => '[::1]:9507'], 'http://app.localhost:9507/__observatory/graph?x=1'];
        yield 'nginx default upstream (HTTP/1.0): no redirect for a stranger' => ['172.18.0.1', ['Host' => '127.0.0.1:9507'], null, 'HTTP/1.0'];
        yield 'a proxy forwarding a visitor' => ['172.18.0.1', ['Host' => 'localhost:9507', 'X-Forwarded-For' => '203.0.113.9'], null];
        yield 'another machine' => ['192.168.100.7', ['Host' => 'localhost:9507'], null];
        yield 'already let in under its name' => ['172.18.0.1', ['Host' => 'shop.localhost:9507'], null];
        yield 'already let in: curl inside the container' => ['127.0.0.1', ['Host' => 'localhost:9507'], null];
        yield 'a public Host' => ['172.18.0.1', ['Host' => 'trial.example.com'], null];
    }

    /** @param array<string, string> $headers */
    #[Test]
    #[DataProvider('localhostUrls')]
    public function a_bare_localhost_refused_from_the_gateway_is_pointed_at_a_localhost_name(string $peer, array $headers, ?string $expected, string $protocol = 'HTTP/1.1'): void
    {
        $request = new Request('GET', '/__observatory/graph?x=1', $headers, ['x' => '1'], [], ['remote_addr' => $peer, 'server_protocol' => $protocol], []);

        self::assertSame($expected, ThisMachine::localhostUrl($request));
    }

    #[Test]
    public function the_query_comes_along_when_the_uri_does_not_carry_it(): void
    {
        // As Swoole builds a request: the path in the uri, the query parsed apart.
        $request = new Request('GET', '/__observatory/graph', ['Host' => 'localhost:9507'], ['node' => 'App\\Shop', 'depth' => '2'], [], ['remote_addr' => '172.18.0.1', 'server_protocol' => 'HTTP/1.1'], []);

        self::assertSame('http://app.localhost:9507/__observatory/graph?node=App%5CShop&depth=2', ThisMachine::localhostUrl($request));
    }

    #[Test]
    public function the_localhost_label_is_the_compose_project_name(): void
    {
        putenv('COMPOSE_PROJECT_NAME=My_Shop');
        $request = new Request('GET', '/__ui/workbench', ['Host' => 'localhost:9507'], [], [], ['remote_addr' => '172.18.0.1', 'server_protocol' => 'HTTP/1.1'], []);

        self::assertSame('http://my-shop.localhost:9507/__ui/workbench', ThisMachine::localhostUrl($request));
    }

    #[Test]
    public function no_request_is_this_machine(): void
    {
        self::assertTrue(ThisMachine::sent(null));
    }
}
