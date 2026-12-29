<?php

declare(strict_types=1);

/**
 * A forward proxy, and the only way to a name in .test: it takes each for 127.0.0.1. Writes the head of every request into
 * the file it is given. Asked for a path instead of an address it says "directly", so it is a site as well. Whoever begins
 * as SOCKS5 does is answered so (RFC 1928, 1929), and then as by the site it wants.
 */
$server = stream_socket_server('tcp://127.0.0.1:0') ?: exit(1);
echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";

for (;;) {
    $client = @stream_socket_accept($server, 60);
    if ($client === false) {
        exit; // whoever started it is gone
    }
    $head = (string) fread($client, 1);
    if ($head === "\x05") {
        $exact = static fn (int $length): string => (string) stream_get_contents($client, $length);
        $part = static fn (): string => $exact(ord($exact(1)));
        $hasPassword = str_contains($part(), "\x02");
        fwrite($client, $hasPassword ? "\x05\x02" : "\x05\x00");
        if ($hasPassword) {
            $exact(1);
            $head = $part() . ':' . $part() . '@';
            fwrite($client, "\x01\x00");
        }
        $host = $exact(4)[3] === "\x03" ? $part() : (string) inet_ntop($exact(4));
        $port = (ord($exact(1)) << 8) + ord($exact(1));
        $head = 'SOCKS5 ' . trim($head, "\x05") . $host . ':' . $port . "\r\n";
        fwrite($client, "\x05\x00\x00\x01" . str_repeat("\0", 6));
    }
    while (($line = fgets($client)) !== false && trim($line) !== '') {
        $head .= $line;
    }
    file_put_contents($argv[1], $head . "\n", FILE_APPEND);
    [$method, $target] = explode(' ', $head . '  ');
    $isSocks = $method === 'SOCKS5';

    $site = $method === 'CONNECT' && !str_contains($target, '.invalid') ? @stream_socket_client('tcp://127.0.0.1' . strrchr($target, ':')) : false;
    if ($site === false) {
        $says = !$isSocks && $target[0] === '/' ? 'directly' : 'by the proxy';
        fwrite($client, ($method === 'CONNECT' ? 'HTTP/1.1 403 Forbidden' : 'HTTP/1.1 200 OK') . "\r\nContent-Length: " . strlen($says) . "\r\nConnection: close\r\n\r\n" . $says);
        fclose($client);
        continue;
    }

    fwrite($client, "HTTP/1.1 200 Connection established\r\n\r\n");
    $ends = [$client, $site];
    for (;;) {
        $read = $ends;
        $none = null;
        if (stream_select($read, $none, $none, 10) < 1) {
            break;
        }
        foreach ($read as $from) {
            $bytes = fread($from, 65536);
            if ($bytes === '' || $bytes === false) {
                break 2;
            }
            fwrite($from === $client ? $site : $client, $bytes);
        }
    }
    fclose($client);
    fclose($site);
}
