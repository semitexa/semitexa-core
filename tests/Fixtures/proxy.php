<?php

declare(strict_types=1);

/**
 * A forward proxy, and the only way to a name in .test: it takes each for 127.0.0.1. Writes the head of every request into
 * the file it is given. Asked for a path instead of an address it says "directly", so it is a site as well.
 */
$server = stream_socket_server('tcp://127.0.0.1:0') ?: exit(1);
echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";

for (;;) {
    $client = @stream_socket_accept($server, 60);
    if ($client === false) {
        continue;
    }
    $head = '';
    while (($line = fgets($client)) !== false && trim($line) !== '') {
        $head .= $line;
    }
    file_put_contents($argv[1], $head . "\n", FILE_APPEND);
    [$method, $target] = explode(' ', $head . '  ');

    $site = $method === 'CONNECT' && !str_contains($target, '.invalid') ? @stream_socket_client('tcp://127.0.0.1' . strrchr($target, ':')) : false;
    if ($site === false) {
        $says = $target[0] === '/' ? 'directly' : 'by the proxy';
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
