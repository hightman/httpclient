# A parallel HTTP client written in pure PHP

A lightweight HTTP/1.1 client for PHP that sends requests and processes responses
using PHP streams and sockets. It does not depend on cURL, an event-loop
package, or any third-party PHP library. Composer is optional.

This README describes `master`. Tagged releases may lack the TLS, redirect,
and cookie protections described below. Check your installed version before
sending credentials.

## Features

- Concurrent HTTP requests using non-blocking socket I/O and `stream_select()`.
- HTTP keep-alive and a reusable connection pool. Plain HTTP connections can
  be reused across different hostnames that resolve to the same IP and port.
- HTTP and HTTPS, custom request methods and headers, and a configurable
  concurrency limit.
- Automatic cookie management, with optional persistence between runs.
- HTTP CONNECT, SOCKS4, and SOCKS5 proxies, including authentication for
  HTTP and SOCKS5 proxies.
- Form-encoded requests, multipart file uploads (including in-memory files),
  raw request bodies, and JSON request/response helpers.
- Automatic handling of 301, 302, 303, 307, and 308 redirects with a configurable limit,
  chunked responses, and gzip decompression.
- Local DNS lookup caching for 60 seconds and optional per-request destination IP overrides.
- Response callbacks, a configurable network timeout, and debug output.

## Requirements

- PHP >= 5.4.0 (the original package requirement).
- OpenSSL support for HTTPS; zlib support for gzip-compressed responses.
- JSON support for the JSON helpers and cookie file persistence.

No external runtime package, cURL extension, or PHP sockets extension is
required. This is an HTTP/1.1 client, not an HTTP/2 or HTTP/3 implementation.

## Installation

### With Composer

```sh
composer require hightman/httpclient
```

Load Composer's autoloader in your application:

```php
require __DIR__ . '/vendor/autoload.php';
```

### Without Composer

Download and extract the [source archive](https://github.com/hightman/httpclient/archive/master.zip),
then include the library:

```php
require '/path/to/httpclient/httpclient.inc.php';
```

## Usage

The examples below use placeholder URLs and credentials; replace them with
your own endpoints.

### Send a request

```php
use hightman\http\Client;

$http = new Client();
$http->setTimeout(5.0); // Allow five seconds of inactivity per active request.

$res = $http->get('http://example.com/search', ['q' => 'php']);

if ($res->hasError()) {
    echo $res->error;
} else {
    echo $res->status, ' ', $res->statusText, PHP_EOL;
    echo $res->body;
}
```

The request methods return a `Response` object. Its public properties include
`status`, `statusText`, `body`, `url`, `timeCost` (seconds), and
`numRedirected`. Casting it to a string returns the response body.

`hasError()` reports a client/network error, not whether the HTTP status code
is successful. Check `status` separately when handling HTTP 4xx and 5xx responses.

Other shortcuts include:

```php
$res = $http->head('http://example.com/');
$res = $http->delete('http://example.com/items/42');
$res = $http->post('http://example.com/items', ['name' => 'example']);
$res = $http->put('http://example.com/items/42', 'new content');

$contentType = $res->getHeader('content-type');
$allHeaders = $res->getHeader();
```

### JSON APIs

```php
$data = $http->getJson('http://example.com/items', ['page' => 1]);
$data = $http->postJson('http://example.com/items', ['name' => 'example']);
$data = $http->putJson('http://example.com/items/42', ['name' => 'updated']);
```

The JSON helpers set the appropriate Accept header (and Content-Type for
JSON request bodies) and return decoded data rather than a `Response`.
Use a normal request and `$res->getJson()` if you also need the status code,
headers, or error details. JSON decoding depends on the response Content-Type.

Use `$res->decodeJsonOrFail()` to preserve valid JSON scalars, including
`null` and `false`, while throwing `UnexpectedValueException` for a non-JSON
media type or invalid JSON. Encoding an invalid request payload now throws
`InvalidArgumentException` before sending anything.

### Send requests in parallel

```php
use hightman\http\Client;
use hightman\http\Request;
use hightman\http\Response;

$http = new Client();
Client::$maxBurst = 10; // Maximum concurrent connections per pool.

$http->setParser(function (Response $res, Request $req, $key) {
    printf("%s: %s (%d bytes, %.3f s)\n",
        $key, $req->getUrl(), strlen($res->body), $res->timeCost);
});

$results = $http->mget([
    'first'  => 'http://example.com/first',
    'second' => 'http://example.com/second',
]);

echo $results['first']->status;
```

`mget()`, `mhead()`, and `mdelete()` accept URL arrays and return response
arrays with the same keys. The corresponding `get()`, `head()`, and
`delete()` shortcuts also accept arrays.

To mix HTTP methods or customize individual requests, pass an array of
`Request` objects to `exec()`:

```php
$create = new Request('http://example.com/items', 'POST');
$create->setJsonBody(['name' => 'example']);

$results = $http->exec([
    'list'   => new Request('http://example.com/items'),
    'create' => $create,
]);
```

The callback can be any PHP callable, or an object implementing
`hightman\http\ParseInterface::parse(Response $res, Request $req, $key)`.
It may also be provided to the `Client` constructor.
Callbacks run as responses are processed, including intermediate redirect
responses. `exec()` returns after the batch finishes. Each active request
has its own inactivity timer. Progress on one socket does not extend
another request’s timeout. DNS resolution and connection setup can add latency.

Use `$http->setMaxConcurrency(20)` to cap active transfers across all
pools in one batch. The per-pool limit still applies. For an individual
request, `$request->setTotalTimeout(30)` also counts queue time and redirects.
These optional limits default to `null` (disabled). Deadlines are checked
by the event loop and cannot interrupt synchronous DNS lookup or a callback.

### Customize a request

```php
use hightman\http\Request;

$request = new Request('http://example.com/upload', 'POST');
$request->setHeader('user-agent', 'My PHP client');

// Override DNS resolution for this request while retaining the URL hostname.
$request->setHeader('x-server-ip', '192.0.2.10');

$request->addPostField('name', 'example');
$request->addPostFile('upload', '/path/to/file.txt');
$request->addPostFile('virtual', 'example.txt', 'File contents');

$res = $http->exec($request);
```

Without files, POST fields are form-encoded; with files, the request uses
`multipart/form-data`. Alternatively, use `setBody()` to supply a raw POST,
PUT, or PATCH body, or `setJsonBody()` for JSON. Request and response bodies are buffered
in memory, so this is not a streaming upload/download API.

A missing or unreadable upload now raises `InvalidArgumentException`.
Pass an explicit empty string for a zero-byte in-memory upload.
`$request->setMaxResponseBytes(1048576)` limits each response to 1 MiB
both before and after gzip decoding. Exceeding the limit closes the connection
and sets a response error. Check `hasError()` before using the body. This
limit is disabled by default and does not bound the whole batch's memory.

### Redirects

The client follows up to five redirects by default. Set a different limit
with `$request->setMaxRedirect(3)` or disable redirects with
`$request->setMaxRedirect(0)`.

Each redirect uses a clone, so the original request keeps its URL, method
and body. Later callbacks see the follow-up request. The response keeps the
original `url`. Use `getEffectiveUrl()` for the last URL and `getErrorInfo()`
for an error's code, phase and message (or `null` on success).

A 301 or 302 changes POST to GET. A 303 switches to GET except for HEAD.
A 307 or 308 preserves the method and body. After a change of origin, the
client suppresses Authorization, Proxy-Authorization, Cookie, and Referer
headers and clears the request’s stream context options. Disable redirects
for sensitive request bodies or custom credential headers such as X-API-Key.

### Headers and authentication

```php
$http->setHeader('accept-language', 'en'); // Defaults for this client.

$request = new Request('https://example.com/items');
$request->setMaxRedirect(0);
$request->setHeader('authorization', 'Bearer ' . $token);
```

Request headers override client defaults. Header names are case-insensitive
by default; use `addHeader()` for repeated values and `setHeader($name, null)`
to remove a header. The library also supports HTTP Basic authentication from
URL user information; prefer a request-specific Authorization header to avoid
embedding credentials in URLs.

Use separate clients for different authentication contexts.

### HTTPS and connection pooling

HTTPS verifies the peer certificate and hostname by default. Connections
are pooled separately by TLS origin, stream context, and proxy route.
For a private certificate authority, set `cafile` to its CA bundle.

Configure PHP SSL and socket stream context options per request:

```php
$request = new Request('https://example.com/');
$request->contextOptions = [
    'ssl' => [
        'verify_peer'      => true,
        'verify_peer_name' => true,
        // 'cafile' => '/path/to/private-ca.pem',
    ],
];
$res = $http->exec($request);
```

See the [PHP stream context options](https://www.php.net/manual/en/context.php).
`Client::$maxBurst` limits concurrent connections per pool identity. Idle sockets
are retained for `Client::$idleTimeout` seconds (default 30), and the idle cache
is bounded by `Client::$maxIdleConnections` (default 128). These limits are checked
when acquiring a connection and when returning it to the idle pool. Set the
idle cache size to zero to disable retention.

Run the local HTTP/TLS regression test with `python3 tests/regression/connection-pool.py`.

### Cookies

Each client maintains its own cookie store in memory. Cookies received in
`Set-Cookie` are host-only by default. The client checks `Domain`, `Path`,
`Secure`, `Max-Age`, and `Expires`. No Public Suffix List is bundled.

```php
$http = new Client();
$http->setCookiePath('/private/path/cookies.dat'); // Optional persistence.

$res = $http->get('https://example.com/login');
$cookie = $res->getCookie('session');
```

`setCookiePath()` loads the file if it exists. When the client is destroyed,
it saves unexpired cookies with explicit expiration dates in an owner-only
JSON file. Session cookies remain in memory. Store the file outside the web
root and never load an untrusted cookie file.

Writers merge their changes under a sibling `.lock` file before replacing
the jar. Keep the lock file in place while any clients use the jar. For
conflicting changes to the same cookie, the last writer wins.

Automatic cookie handling rebuilds the outgoing Cookie header. Use
`setCookie()` for manual values. To support subclasses with the original
1.13 signatures, pass the extra 1.14 flags positionally, including in PHP 8.
Named arguments for these extra flags are no longer accepted. Overrides
should forward all arguments to preserve scope information.

| Method | Extra positional arguments |
| --- | --- |
| `setRawCookie` | 6: secure, 7: hostOnly |
| `applyCookie` | 2: includeGlobal |
| `fetchCookieToSend` | 3: secure, 4: includeGlobal |

PHP 7+ can read legacy serialized files with object creation disabled.
Legacy records without scope metadata default to host-only and HTTPS-only,
except for explicitly global cookies. Before rolling back to an older release,
restore a backup in the old format or delete the file and log in again.

Use `$request->setCookie($name, $value)` for a request-specific cookie,
`$http->setCookie()` for a client-wide cookie, and
`$http->clearCookie(null)` to clear the client's entire cookie store.
Client-wide cookies can be sent to multiple hosts: do not share a client or
cookie file across unrelated trust boundaries.

### Proxies

```php
use hightman\http\Connection;

// Choose one proxy configuration:
Connection::useProxy('socks5://127.0.0.1:1080');
Connection::useProxy('socks5://user:pass@127.0.0.1:1080');
Connection::useProxy('socks4://127.0.0.1:1080');
Connection::useProxy('http://127.0.0.1:8080');
Connection::useProxy('http://user:pass@127.0.0.1:8080');

// Disable the configured proxy:
Connection::useProxy(null);

// Or request a direct connection for one request:
$request->disableProxy = true;
```

Proxy configuration is static and applies across clients. HTTP proxies must
support CONNECT tunneling. Proxy URLs configure the proxy transport, not the
target website's protocol; using an HTTP proxy does not mean that the target
must be HTTP. The client attempts DNS resolution locally. Direct connections
and connections through different proxy configurations use separate pools.

### Debugging

```php
Client::debug('open');
$res = $http->get('http://example.com/');
Client::debug('close');
```

Debug mode prints request, response, and connection details. It can expose
sensitive URLs and connection details, so enable it only during
trusted development sessions.

## Development and tests

The test suite uses PHPUnit for deterministic unit tests and local HTTP
integration tests. The original protocol regressions run against loopback
HTTP, TLS, and SOCKS fixtures using Python 3's standard library. No public
website or external proxy is required.

From a source checkout:

```sh
composer install
composer test
composer test:regression
# Or run both:
composer test:all
```

The Composer test and coverage scripts use the root `phpunit.xml.dist`.
Run `vendor/bin/phpunit` from the checkout root to discover the same suites.
Release archives omit the tests. To try the CLI demo,
start `php tests/fixtures/http-echo-server.php` in another terminal and
pass the printed loopback address to `php demo.php 127.0.0.1:PORT` within
five seconds.

PHPUnit is a development dependency only. The regression runner needs Python 3
and the OpenSSL command-line tool for local TLS certificates. The library
itself still has no external runtime package dependencies.

The CI matrix checks PHP 7.4 and PHP 8.0 through 8.5. These are test targets,
not a recommendation to deploy PHP releases that no longer receive security
updates. The declared runtime requirement is unchanged.

To report PHPUnit line coverage, enable PCOV or Xdebug and run
`composer test:coverage` (with `XDEBUG_MODE=coverage` for Xdebug).
The separate protocol regression scripts are not included in that coverage
report.

## License

Released under the [MIT license](LICENSE).

## Issues

Please report bugs or ask questions on [GitHub Issues](https://github.com/hightman/httpclient/issues).
