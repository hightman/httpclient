<?php
/**
 * Demo for the parallel HTTP client
 *
 * @author hightman <hightman@twomice.net>
 * @link http://hightman.cn
 * @copyright Copyright (c) 2015 Twomice Studio.
 */

use hightman\http\Client;
use hightman\http\Request;

require_once __DIR__ . '/httpclient.inc.php';

if (PHP_SAPI !== 'cli') {
    exit;
}
if (!isset($argv[1]) || !preg_match('/^127\.0\.0\.1:([1-9][0-9]{0,4})$/D', $argv[1], $matches)
    || (int) $matches[1] > 65535) {
    fwrite(STDERR, "Run php tests/fixtures/http-echo-server.php in another terminal.\n"
        . "Then pass the printed address to php demo.php 127.0.0.1:PORT\n");
    exit(1);
}

$base = 'http://' . $argv[1];
$http = new Client();
$http->setTimeout(2);
$http->setMaxConcurrency(2);

$upload = new Request($base . '/upload');
$upload->addPostField('name', 'example');
$upload->addPostFile('sample', 'example.txt', 'Hello from PHP');

$requests = [
    'search' => new Request($base . '/search?q=php'),
    'upload' => $upload,
    'redirect' => new Request($base . '/redirect'),
];
$failed = false;
foreach ($http->exec($requests) as $key => $response) {
    if ($response->hasError()) {
        fwrite(STDERR, $key . ' failed: ' . $response->error . PHP_EOL);
        $failed = true;
        continue;
    }
    $echo = $response->decodeJsonOrFail();
    printf("%s %d %s %s (%d bytes)\n", $key, $response->status, $echo['method'],
        $echo['target'], strlen($echo['body']));
}
exit($failed ? 1 : 0);
