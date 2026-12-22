<?php
// A small site for PoolTest that answers many requests side by side, which `php -S` does not. Prints its port.
$server = stream_socket_server('tcp://127.0.0.1:0');
fwrite(STDOUT, substr(strrchr(stream_socket_get_name($server, false), ':'), 1) . "\n");
$clients = $due = [];
$most = 0;
$answer = static function (string $path) use (&$most): string {
    [$status, $headers, $body] = match ($path) {
        '/moved' => [302, "Location: /ok?token=secret\r\n", ''],
        '/metadata' => [302, "Location: http://169.254.169.254/latest/\r\n", ''],
        '/big' => [200, '', '<title>Big page</title>' . str_repeat('x', 5_000_000)],
        '/broken' => [502, '', ''],
        '/most' => [200, '', "<title>$most</title>"],
        default => [200, '', '<title>Fine</title>'],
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
            $due[] = [microtime(true) + (preg_match('~^/slow/(\d+)$~', $path, $m) ? $m[1] / 1000 : 0), $socket, $path];
            $most = max($most, count($due));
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
