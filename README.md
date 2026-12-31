# A parallel HTTP client written in pure PHP

A lightweight HTTP/1.1 client for PHP that sends requests and processes responses
using PHP streams and sockets. It does not depend on cURL, an event-loop
package, or any third-party PHP library. Composer is optional.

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
- Automatic handling of 301 and 302 redirects with a configurable limit,
  chunked responses, and gzip decompression.
- Local DNS lookup caching and optional per-request destination IP overrides.
- Response callbacks, a configurable network timeout, and debug output.

## Requirements

- PHP >= 5.4.0 (the original package requirement).
- OpenSSL support for HTTPS; zlib support for gzip-compressed responses.
- JSON support when using the JSON helpers.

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
$http->setTimeout(5.0); // Network timeout in seconds, not a total request deadline.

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
responses; `exec()` itself returns only after the batch finishes. Parallelism overlaps network I/O; it does not
guarantee a particular speedup. DNS lookup and connection setup may add latency.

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
`multipart/form-data`. Alternatively, use `setBody()` to supply a raw POST or
PUT body, or `setJsonBody()` for JSON. Request and response bodies are buffered
in memory, so this is not a streaming upload/download API.

Use `setMaxRedirect(3)` on a request to limit automatic redirects (the default
is five); use zero to disable them.

### Headers and authentication

```php
$http->setHeader('accept-language', 'en'); // Defaults for this client.

$request = new Request('https://example.com/items');
$request->setHeader('authorization', 'Bearer ' . $token);
```

Request headers override client defaults. Header names are case-insensitive
by default; use `addHeader()` for repeated values and `setHeader($name, null)`
to remove a header. The library also supports HTTP Basic authentication from
URL user information; prefer a request-specific Authorization header to avoid
embedding credentials in URLs.

Use separate clients for different authentication contexts. Do not forward
credentials to untrusted redirect destinations; disable redirects when sending
sensitive requests on legacy builds.

### HTTPS and stream context options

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
Older versions of this library disabled TLS certificate and hostname
verification by default and did not isolate all connection-pool security
contexts. Do not use those versions for sensitive HTTPS requests; prefer a
version with TLS and connection-pool hardening, and never disable certificate
verification to resolve a trust error.

### Cookies

The client stores cookies returned in `Set-Cookie` and applies stored cookies
to subsequent requests. Each client maintains its own cookie store in memory.

```php
$http = new Client();
$http->setCookiePath('/private/path/cookies.dat'); // Optional persistence.

$res = $http->get('http://example.com/login');
$cookie = $res->getCookie('session');
```

`setCookiePath()` loads the existing cookie file, if any, and saves unexpired
cookies with explicit expiration dates when the client is destroyed. Session
cookies remain in memory. Store the cookie file outside the web root and
never load an untrusted cookie file.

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
must be HTTP. Older versions resolve destinations locally and may reuse a
socket across different proxy routes, so do not rely on route isolation without
the connection-pool hardening.

### Debugging

```php
Client::debug('open');
$res = $http->get('http://example.com/');
Client::debug('close');
```

Debug mode prints request, response, and connection details. It can expose
sensitive headers, cookies, and proxy credentials, so enable it only during
trusted development sessions.

## License

Released under the [MIT license](LICENSE).

## Issues

Please report bugs or ask questions on [GitHub Issues](https://github.com/hightman/httpclient/issues).
