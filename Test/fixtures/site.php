<?php
// A small site for PoolTest that answers many requests side by side, which `php -S` does not. Prints its port.
$server = stream_socket_server('tcp://127.0.0.1:0');
fwrite(STDOUT, substr(strrchr(stream_socket_get_name($server, false), ':'), 1) . "\n");
$clients = $due = $endless = [];
$most = 0;
$zip = deflate_init(ZLIB_ENCODING_GZIP);
$bomb = deflate_add($zip, '', ZLIB_SYNC_FLUSH);
for ($i = 0; $i < 300; ++$i) {
    $bomb .= deflate_add($zip, str_repeat("\0", 1_000_000), ZLIB_NO_FLUSH);
}
$bomb .= deflate_add($zip, '', ZLIB_FINISH);
$answer = static function (string $path) use (&$most, $bomb): string {
    $hop = sscanf($path, '/chain/%d')[0] ?? null;
    [$status, $headers, $body] = match (true) {
        $path === '/moved' => [302, "Location: /ok?token=secret\r\n", ''],
        $path === '/lost' => [302, "Location: http://dead.example/\r\n", ''],
        $path === '/metadata' => [302, "Location: http://169.254.169.254/latest/\r\n", ''],
        $path === '/big' => [200, '', str_repeat('x', 5_000_000)],
        $path === '/bomb' => [200, "Content-Encoding: gzip\r\n", $bomb],
        $hop !== null => [$hop < 5 ? 302 : 200, $hop < 5 ? 'Location: /chain/' . ($hop + 1) . "\r\n" : '', str_repeat('x', 5_000_000)],
        $path === '/broken' => [502, '', ''],
        $path === '/most' => [200 + $most, '', ''],
        default => [200, '', 'Fine'],
    };

    return "HTTP/1.1 $status X\r\n{$headers}Content-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n$body";
};
while (true) {
    $read = [$server, ...$clients];
    $write = $except = null;
    if (@stream_select($read, $write, $except, 0, 10_000)) {
        foreach ($read as $socket) {
            if ($socket === $server) {
                $client = stream_socket_accept($server);
                $clients[(int) $client] = $client;
                continue;
            }
            unset($clients[(int) $socket]);
            $path = explode(' ', (string) fread($socket, 8192))[1] ?? '';
            if ($path === '') {
                fclose($socket);
                continue;
            }
            $path = strtok($path, '?');
            // What these send after the first bytes never ends.
            $start = ['/endless' => "HTTP/1.1 200 X\r\n\r\n", '/headers' => "HTTP/1.1 200 X\r\n", '/hollow' => "HTTP/1.1 200 X\r\nContent-Encoding: gzip\r\n\r\n" . "\x1f\x8b\x08\0\0\0\0\0\0\x03"][$path] ?? null;
            if ($start !== null) {
                stream_set_blocking($socket, false);
                fwrite($socket, $start);
                $endless[(int) $socket] = [$socket, str_repeat(['/endless' => 'x', '/headers' => "X-Filler: 12345678901234567890\r\n", '/hollow' => "\0\0\0\xff\xff"][$path], 2000)];
                continue;
            }
            $due[] = [microtime(true) + (preg_match('~^/slow/(\d+)$~', $path, $m) ? $m[1] / 1000 : 0), $socket, $path];
            $most = max($most, count($due));
        }
    }
    foreach ($endless as $i => [$socket, $more]) {
        // Cut anywhere, the rest would not fit the pattern, so only whole pieces go out.
        for ($sent = 0; $sent < strlen($more); $sent += $n) {
            $n = @fwrite($socket, substr($more, $sent));
            if ($n === false) {
                fclose($socket);
                unset($endless[$i]);
                break;
            }
            if ($n === 0) {
                $none = null;
                $ready = [$socket];
                if (!@stream_select($none, $ready, $none, 0, 50_000)) {
                    fclose($socket);
                    unset($endless[$i]);
                    break;
                }
            }
        }
    }
    foreach ($due as $i => [$at, $socket, $path]) {
        if (microtime(true) >= $at) {
            unset($due[$i]);
            @fwrite($socket, $answer($path));
            fclose($socket);
        }
    }
}
