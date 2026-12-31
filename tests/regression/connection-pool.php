<?php
require dirname(__DIR__, 2) . '/httpclient.inc.php';
use hightman\http\Client;
use hightman\http\Request;
error_reporting(E_ALL);
set_error_handler(function ($severity, $message, $file, $line) {
    if (error_reporting() & $severity) throw new ErrorException($message, 0, $severity, $file, $line);
});
function request($client, $url, $cert = null) {
    $request = new Request($url);
    $request->setHeader('x-server-ip', '127.0.0.1');
    if ($cert !== null) $request->contextOptions = ['ssl' => ['cafile' => $cert]];
    return $client->exec($request);
}
function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
    echo "OK $message\n";
}
$client = new Client(); $client->setTimeout(3);
$http = (int) $argv[1]; $https = (int) $argv[2]; $cert = $argv[3];
$a=request($client, 'http://one.test:'.$http);
$b=request($client, 'http://two.test:'.$http);
check(!$a->hasError() && !$b->hasError() && $a->body === $b->body, 'HTTP keeps IP-level connection reuse');
$a=request($client, 'https://one.test:'.$https,$cert);
$b=request($client, 'https://two.test:'.$https,$cert);
$c=request($client, 'https://one.test:'.$https,$cert);
check(!$a->hasError() && !$b->hasError() && !$c->hasError() && $a->body !== $b->body && $a->body === $c->body, 'TLS isolates host but reuses same origin');
check(request($client, 'https://bad.test:'.$https,$cert)->hasError(), 'TLS verifies hostname');
check(request($client, 'https://one.test:'.$https)->hasError(), 'TLS verifies certificate trust, including when another trusted context exists');
Client::$maxIdleConnections = 0;
$d=request($client, 'http://one.test:'.$http);
check(!$d->hasError(), 'Idle cache cap supports disabling retention');
