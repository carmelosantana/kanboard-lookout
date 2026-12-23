<?php
// A name server for ResolverTest. Prints its port. Names that start with dead never get an answer, flaky.example only the second time.
$socket = stream_socket_server('udp://127.0.0.1:0', $errno, $message, STREAM_SERVER_BIND);
fwrite(STDOUT, substr(strrchr(stream_socket_get_name($socket, false), ':'), 1) . "\n");
$seen = [];
while (true) {
    $packet = stream_socket_recvfrom($socket, 4096, 0, $peer);
    $name = '';
    for ($at = 12; ($size = ord($packet[$at])) > 0; $at += 1 + $size) {
        $name .= ($name === '' ? '' : '.') . substr($packet, $at + 1, $size);
    }
    $type = unpack('n', $packet, $at + 1)[1];
    $question = substr($packet, 12, $at + 5 - 12);
    $seen[$name . $type] = ($seen[$name . $type] ?? 0) + 1;
    if (str_starts_with($name, 'dead') || ($name === 'flaky.example' && $seen[$name . $type] === 1)) {
        continue;
    }
    $ips = match (true) {
        $name === 'both.example' => [1 => ['93.184.215.14', '93.184.215.15'], 28 => ['2606:4700::1111']][$type],
        $name === 'nas.lan.example', $name === 'flaky.example', preg_match('/^s\d+\.example$/', $name) === 1 => $type === 1 ? ['93.184.215.20'] : [],
        $name === 'alias.example', $name === 'forged.example' => $type === 1 ? ['93.184.215.30'] : [],
        default => [],
    };
    $owner = "\xc0\x0c";
    $records = $name === 'alias.example' ? $owner . pack('nnNn', 5, 1, 60, 8) . "\x05other\xc0\x12" : '';
    $owner = $records === '' ? $owner : pack('n', 0xc000 | 12 + strlen($question) + 12);
    $count = $records === '' ? 0 : 1;
    foreach ($ips as $ip) {
        $data = inet_pton($ip);
        $records .= $owner . pack('nnNn', $type, 1, 60, strlen($data)) . $data;
        ++$count;
    }
    $id = substr($packet, 0, 2);
    if ($name === 'forged.example') { // answers to nothing that was asked come first
        stream_socket_sendto($socket, chr(ord($id[0]) ^ 1) . $id[1] . pack('n5', 0x8180, 1, 1, 0, 0) . $question . "\xc0\x0c" . pack('nnNn', $type, 1, 60, 4) . "\x0a\0\0\x01", 0, $peer);
        stream_socket_sendto($socket, "\xff\xff\xff", 0, $peer);
    }
    stream_socket_sendto($socket, $id . pack('n5', $name === 'gone.example' ? 0x8183 : 0x8180, 1, $count, 0, 0) . $question . $records, 0, $peer);
}
