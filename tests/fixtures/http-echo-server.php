<?php

// Loopback-only HTTP/1.1 fixture for PHPUnit integration tests.
$listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (!$listener) {
    fwrite(STDERR, $error . PHP_EOL);
    exit(1);
}
echo stream_socket_get_name($listener, false), PHP_EOL;
flush();

while ($peer = @stream_socket_accept($listener, 5)) {
    stream_set_timeout($peer, 3);
    $line = fgets($peer);
    if ($line === false || count($requestLine = explode(' ', trim($line))) !== 3) {
        fclose($peer);
        continue;
    }
    [$method, $target] = $requestLine;
    $headers = [];
    while (($line = fgets($peer)) !== false && trim($line) !== '') {
        $separator = strpos($line, ':');
        if ($separator !== false) {
            $headers[strtolower(substr($line, 0, $separator))] = trim(substr($line, $separator + 1));
        }
    }
    $body = '';
    $remaining = isset($headers['content-length']) ? (int) $headers['content-length'] : 0;
    while ($remaining > 0) {
        $chunk = fread($peer, min(8192, $remaining));
        if ($chunk === false || $chunk === '') {
            break;
        }
        $body .= $chunk;
        $remaining -= strlen($chunk);
    }

    $response = json_encode(['method' => $method, 'target' => $target, 'headers' => $headers, 'body' => $body]);
    $extra = '';
    if ($target === '/set-cookie') {
        $extra = "Set-Cookie: fixture=one; Path=/\r\n";
    } elseif ($target === '/redirect') {
        $extra = "Location: /destination\r\n";
    }
    $status = $target === '/redirect' ? '302 Found' : '200 OK';
    fwrite($peer, "HTTP/1.1 $status\r\nContent-Type: application/json\r\n" .
        "Content-Length: " . strlen($response) . "\r\nConnection: close\r\n" . $extra . "\r\n" .
        ($method === 'HEAD' ? '' : $response));
    fclose($peer);
}
fclose($listener);
