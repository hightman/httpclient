<?php
/**
 * A parallel HTTP client written in pure PHP
 *
 * @author hightman <hightman@twomice.net>
 * @link http://hightman.cn
 * @copyright Copyright (c) 2015 Twomice Studio.
 */

namespace hightman\http;

/**
 * Manage one request and all its redirect hops within the client event loop.
 * @author hightman
 * @since 1.0
 */
class Processor
{
    // Count status lines and headers across interim and final responses for one hop.
    const MAX_HEADER_BYTES = 262144;

    /**
     * @var int|string|null Batch key or null for a single request.
     */
    public $key;

    /**
     * @var Client|null Client retained until the final hop completes.
     */
    public $cli;

    /**
     * @var Request|null Current request, released after the final hop.
     */
    public $req;

    /**
     * @var Response Response reused across redirect hops.
     */
    public $res;

    /**
     * @var Connection|null|false Null while queued or released, false on connection failure.
     */
    public $conn = null;

    /**
     * @var boolean whether the process is completed
     */
    public $finished;

    protected $headerOk, $timeBegin, $chunkLeft;
    public $lastActivity;
    private $deadline;
    private $dropSensitiveHeaders = false;
    private $httpVersion = null;
    private $chunkState = 'size';
    private $headerBytes = 0;

    /**
     * Constructor
     * @param Client $cli
     * @param Request $req
     * @param int|string|null $key
     */
    public function __construct($cli, $req, $key = null)
    {
        $this->cli = $cli;
        $this->req = $req;
        $this->key = $key;
        $this->res = new Response($req->getRawUrl());
        $this->finished = $this->headerOk = false;
        $this->lastActivity = $this->timeBegin = microtime(true);
        $budget = $req->getTotalTimeout();
        $this->deadline = $budget === null ? null : $this->timeBegin + $budget;
    }

    /**
     * Queued requests have a total deadline but no inactivity timer.
     *
     * @param float|null $timeout Inactivity limit in seconds, or null to disable it.
     * @return float|null Earliest applicable Unix timestamp in seconds, or null if none.
     */
    public function nextDeadline($timeout)
    {
        $deadline = $this->deadline;
        if ($this->conn) {
            $tls = $this->conn->getHandshakeDeadline();
            if ($tls !== null) {
                $deadline = $deadline === null ? $tls : min($deadline, $tls);
            }
            if ($timeout !== null) {
                $idle = $this->lastActivity + $timeout;
                $deadline = $deadline === null ? $idle : min($deadline, $idle);
            }
        }
        return $deadline;
    }

    /**
     * Destructor
     */
    public function __destruct()
    {
        if ($this->conn) {
            $this->conn->close(true);
        }
        $this->req = $this->cli = $this->res = $this->conn = null;
    }

    /**
     * Acquire a connection and prepare the request for writing.
     *
     * @return Connection|null|false Null while queued or after early completion, false on connection failure.
     */
    public function getConn()
    {
        if ($this->conn === null) {
            if (!$this->req->getUrlParams()) {
                $this->res->error = 'Invalid HTTP URL';
                $this->finish('INVALID URL');
                return null;
            }
            $this->conn = Connection::connect($this->req->getUrlParam('conn'), $this);
            if ($this->conn === false) {
                $this->res->error = Connection::getLastError() ?: 'Connection failed';
                $this->finish('BROKEN');
            } else {
                if ($this->conn !== null) {
                    try {
                        $this->conn->addWriteData($this->getRequestBuf());
                        $this->lastActivity = microtime(true);
                    } catch (\InvalidArgumentException $e) {
                        $this->res->error = $e->getMessage();
                        $this->finish('INVALID REQUEST');
                    }
                }
            }
        }
        return $this->conn;
    }

    public function send()
    {
        if ($this->conn->write() === false) {
            $this->finish('BROKEN');
        }
    }

    public function recv()
    {
        if ($this->conn->proxyState !== 0) {
            if ($this->conn->proxyRead() === false) {
                $this->finish('BROKEN');
            }
        } else {
            return $this->headerOk ? $this->readBody() : $this->readHeader();
        }
    }

    /**
     * Complete one hop and decide whether the processor needs another.
     *
     * Release the connection before invoking the callback. The callback
     * can change the response or request a redirect, so inspect Location
     * after it returns. Only the hop state resets on a redirect. The total
     * deadline and elapsed time span the entire chain.
     *
     * @param string $type NORMAL, BROKEN, TIMEOUT, INVALID URL, INVALID REQUEST,
     *     PROTOCOL ERROR, NO AVAILABLE CONNECTION or SELECT ERROR.
     */
    public function finish($type = 'NORMAL')
    {
        $this->finished = true;
        $this->res->effectiveUrl = $this->req->getUrl();
        if ($type !== 'NORMAL') {
            $this->res->errorCode = str_replace(' ', '_', $type);
            if ($type === 'INVALID URL' || $type === 'INVALID REQUEST') {
                $this->res->errorPhase = 'request';
            } elseif (!$this->conn) {
                $this->res->errorPhase = $this->conn === false ? 'connect' : 'queue';
            } elseif ($this->conn->proxyState !== 0) {
                $this->res->errorPhase = 'proxy';
            } else {
                $this->res->errorPhase = $this->headerOk ? 'body' : 'headers';
            }
        }
        if ($type === 'BROKEN') {
            $this->res->error = $this->res->error ?: (Connection::getLastError() ?: 'Connection failed');
        } else {
            if ($type !== 'NORMAL') {
                $this->res->error = $this->res->error ?: ucfirst(strtolower($type));
            }
        }
        // gzip decode
        $encoding = $this->res->getHeader('content-encoding');
        if ($type === 'NORMAL' && $this->res->body !== '' && is_string($encoding) && stripos($encoding, 'gzip') !== false) {
            $limit = $this->req->getMaxResponseBytes();
            $decoded = $limit === null ? Client::gzdecode($this->res->body)
                : (function_exists('gzdecode') ? @gzdecode($this->res->body, max(1, $limit)) : false);
            if ($decoded === false) {
                $this->res->error = $limit === null ? 'Invalid gzip response' : 'Invalid or oversized gzip response';
                $this->res->errorCode = 'GZIP_ERROR';
                $this->res->errorPhase = 'decode';
                $type = 'BROKEN';
            } else {
                $this->res->body = $decoded;
            }
        }
        $this->res->timeCost = microtime(true) - $this->timeBegin;
        $hadConnection = (bool) $this->conn;
        if ($this->conn) {
            $close = strtolower(implode(',', (array) $this->res->getHeader('connection')));
            $requestClose = strtolower(implode(',', (array) ($this->req->getHeader('connection') ?: $this->cli->getHeader('connection'))));
            $tokens = preg_split('/\s*,\s*/', $close);
            $this->conn->close(
                $type !== 'NORMAL' || $this->res->status === 101
                || in_array('close', $tokens, true)
                || in_array('close', preg_split('/\s*,\s*/', $requestClose), true)
                || ($this->httpVersion === '1.0' && !in_array('keep-alive', $tokens, true))
            );
            $this->conn = null;
        }
        $this->cli->runParser($this->res, $this->req, $this->key);
        if ($hadConnection) {
            if ($type === 'NORMAL' && !$this->res->hasError()
                && in_array($this->res->status, [301, 302, 303, 307, 308], true)
                && $this->res->numRedirected < $this->req->getMaxRedirect()
                && ($location = $this->res->getHeader('location')) !== null
            ) {
                Client::debug('follow HTTP redirect');
                // A follow-up request must not rewrite the caller's original method, URL or body.
                $req = $this->req = clone $this->req;
                $prevUrl = $req->getUrl();
                $location = self::resolveRedirect($prevUrl, $location);
                if ($location === false) {
                    $this->res->error = 'Invalid redirect URL';
                    $this->res->errorCode = 'INVALID_REDIRECT';
                    $this->res->errorPhase = 'redirect';
                    $this->req = $this->cli = null;
                    return;
                }
                $oldOrigin = self::origin($prevUrl);
                $newOrigin = self::origin($location);
                if ($oldOrigin !== $newOrigin) {
                    $this->dropSensitiveHeaders = true;
                    $req->setHeader('authorization', null);
                    $req->setHeader('proxy-authorization', null);
                    $req->setHeader('referer', null);
                    $req->contextOptions = null;
                } elseif (!$req->getHeader('referer')) {
                    $req->setHeader('referer', self::referer($prevUrl));
                }
                $req->setUrl($location);
                $req->clearCookie();
                if ($oldOrigin !== $newOrigin) {
                    $req->setHeader('host', null);
                    $req->setHeader('x-server-ip', null);
                }
                if ($this->res->status === 303 || (in_array($this->res->status, [301, 302], true) && $req->getMethod() === 'POST')) {
                    if ($req->getMethod() !== 'HEAD') {
                        $req->setMethod('GET');
                    }
                    $req->setHeader('content-type', null);
                    $req->setBody(null);
                }
                // reset response
                $this->res->numRedirected++;
                $this->finished = $this->headerOk = false;
                $this->httpVersion = null;
                $this->headerBytes = 0;
                return $this->res->reset();
            }
        }
        Client::debug('finished', $this->res->hasError() ? ' (' . $this->res->error . ')' : '');
        $this->req = $this->cli = null;
    }


    private static function origin($url)
    {
        $p = parse_url($url);
        $scheme = strtolower($p['scheme']);
        return $scheme . '://' . strtolower($p['host']) . ':' . (isset($p['port']) ? $p['port'] : ($scheme === 'https' ? 443 : 80));
    }

    private static function referer($url)
    {
        // Do not disclose URL user information or fragments in Referer.
        $p = parse_url($url);
        return $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '')
            . (isset($p['path']) ? $p['path'] : '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    private static function resolveRedirect($base, $location)
    {
        if (!is_string($location) || preg_match('/[\r\n]/', $location)) {
            return false;
        }
        $location = explode('#', trim($location), 2)[0];
        $p = parse_url($base);
        $authority = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $location)) {
            $target = $location;
        } elseif (substr($location, 0, 2) === '//') {
            $target = $p['scheme'] . ':' . $location;
        } elseif ($location === '') {
            $target = explode('#', $base, 2)[0];
        } elseif ($location[0] === '?') {
            $target = $authority . (isset($p['path']) ? $p['path'] : '/') . $location;
        } else {
            $parts = explode('?', $location, 2);
            $path = $parts[0];
            if ($path[0] !== '/') {
                $basePath = isset($p['path']) ? $p['path'] : '/';
                $path = substr($basePath, 0, strrpos($basePath, '/') + 1) . $path;
            }
            // Terminal dot segments refer to a directory, so retain its slash.
            if (preg_match('~/\.\.?$~', $path)) {
                $path .= '/';
            }
            $segments = [];
            foreach (explode('/', substr($path, 1)) as $segment) {
                if ($segment === '..') {
                    array_pop($segments);
                } elseif ($segment !== '.') {
                    $segments[] = $segment;
                }
            }
            $target = $authority . '/' . implode('/', $segments) . (isset($parts[1]) ? '?' . $parts[1] : '');
        }
        $parsed = parse_url($target);
        return $parsed && isset($parsed['host'], $parsed['scheme']) && in_array(strtolower($parsed['scheme']), ['http', 'https'], true) && !isset($parsed['user']) ? $target : false;
    }

    private function protocolError($message)
    {
        $this->res->error = $message;
        $this->finish('PROTOCOL ERROR');
    }

    private function readHeader()
    {
        while (($line = $this->conn->getLine()) !== null) {
            if ($line === false) {
                return $this->finish('BROKEN');
            }
            $this->headerBytes += strlen($line) + 2;
            if ($this->headerBytes > self::MAX_HEADER_BYTES) {
                return $this->protocolError('HTTP response headers too large');
            }
            if ($this->httpVersion === null) {
                if (!preg_match('/^HTTP\/(1\.[01]) ([0-9]{3})(?: (.*))?$/D', $line, $m)) {
                    return $this->protocolError('Invalid HTTP status line');
                }
                $this->httpVersion = $m[1];
                $this->res->status = (int) $m[2];
                $this->res->statusText = isset($m[3]) ? $m[3] : '';
                continue;
            }
            if ($line === '') {
                if ($this->res->status >= 100 && $this->res->status < 200 && $this->res->status !== 101) {
                    $this->res->clearHeader();
                    $this->httpVersion = null;
                    continue;
                }
                $this->headerOk = true;
                $this->chunkLeft = 0;
                $this->chunkState = 'size';
                return $this->readBody();
            }
            $pos = strpos($line, ':');
            if ($pos === false || $pos === 0) {
                return $this->protocolError('Malformed HTTP header');
            }
            $key = substr($line, 0, $pos);
            $this->res->addHeader($key, trim(substr($line, $pos + 1)));
            if (strcasecmp($key, 'Set-Cookie') === 0) {
                $cookie = $this->parseCookieLine($line);
                if ($cookie !== false) {
                    $this->res->setRawCookie($cookie['name'], $cookie['value']);
                    $this->cli->setRawCookie($cookie['name'], $cookie['value'], $cookie['expires'], $cookie['domain'], $cookie['path'], $cookie['secure'], $cookie['hostOnly']);
                }
            }
        }
    }

    private function readBody()
    {
        $res = $this->res;
        $conn = $this->conn;
        if ($this->req->getMethod() === 'HEAD' || in_array($res->status, [101, 204, 304], true)) {
            return $this->finish();
        }
        $limit = $this->req->getMaxResponseBytes();
        $length = $res->getHeader('content-length');
        $encoding = $res->getHeader('transfer-encoding');
        if ($encoding !== null) {
            if ($length !== null || strtolower(trim(implode(',', (array) $encoding))) !== 'chunked') {
                return $this->protocolError('Unsupported or ambiguous response framing');
            }
            while (true) {
                if ($this->chunkState === 'data') {
                    $buf = $conn->read($this->chunkLeft);
                    if ($buf === false) {
                        return $this->finish('BROKEN');
                    }
                    if ($buf === null) {
                        return;
                    }
                    $res->body .= $buf;
                    $this->chunkLeft -= strlen($buf);
                    if ($this->chunkLeft === 0) {
                        $this->chunkState = 'crlf';
                    }
                } else {
                    $line = $conn->getLine();
                    if ($line === false) {
                        return $this->finish('BROKEN');
                    }
                    if ($line === null) {
                        return;
                    }
                    if ($this->chunkState === 'trailers') {
                        if ($line === '') {
                            return $this->finish();
                        }
                        $pos = strpos($line, ':');
                        if ($pos === false) {
                            return $this->protocolError('Malformed chunk trailer');
                        }
                        $name = strtolower(substr($line, 0, $pos));
                        if (!in_array($name, ['content-length', 'transfer-encoding', 'connection', 'set-cookie'], true)) {
                            $res->addHeader($name, trim(substr($line, $pos + 1)));
                        }
                    } elseif ($this->chunkState === 'crlf') {
                        if ($line !== '') {
                            return $this->protocolError('Missing chunk terminator');
                        }
                        $this->chunkState = 'size';
                    } else {
                        $size = explode(';', $line, 2)[0];
                        if (!preg_match('/^[0-9a-f]+$/iD', $size) || hexdec($size) > PHP_INT_MAX) {
                            return $this->protocolError('Invalid chunk size');
                        }
                        $this->chunkLeft = (int) hexdec($size);
                        if ($limit !== null && $this->chunkLeft > $limit - strlen($res->body)) {
                            return $this->protocolError('Response body exceeds byte limit');
                        }
                        $this->chunkState = $this->chunkLeft === 0 ? 'trailers' : 'data';
                    }
                }
            }
        }
        if ($length !== null) {
            $lengths = preg_split('/\s*,\s*/', implode(',', (array) $length));
            if (count(array_unique($lengths)) !== 1 || !preg_match('/^[0-9]+$/D', $lengths[0]) || (float) $lengths[0] > PHP_INT_MAX) {
                return $this->protocolError('Invalid Content-Length');
            }
            if ($limit !== null && (int) $lengths[0] > $limit) {
                return $this->protocolError('Response body exceeds byte limit');
            }
            $remaining = (int) $lengths[0] - strlen($res->body);
            if ($remaining < 0) {
                return $this->protocolError('Invalid Content-Length');
            }
            if ($remaining === 0) {
                return $this->finish();
            }
            $buf = $conn->read($remaining);
            if ($buf === false) {
                return $this->finish('BROKEN');
            }
            if ($buf !== null) {
                $res->body .= $buf;
                if (strlen($buf) === $remaining) {
                    return $this->finish();
                }
            }
        } else {
            $res->setHeader('connection', 'close');
            $buf = $conn->read();
            if ($limit !== null && is_string($buf) && strlen($buf) > $limit - strlen($res->body)) {
                return $this->protocolError('Response body exceeds byte limit');
            }
            if ($buf === false) {
                return $this->finish();
            }
            if ($buf !== null) {
                $res->body .= $buf;
            }
        }
    }

    private function parseCookieLine($line)
    {
        $host = strtolower(trim(parse_url($this->req->getUrl(), PHP_URL_HOST), '[]'));
        $path = $this->req->getUrlParam('path');
        $slash = strrpos($path, '/');
        $defaultPath = $slash > 0 ? substr($path, 0, $slash) : '/';
        $parts = explode(';', trim(substr($line, strpos($line, ':') + 1)));
        $pair = explode('=', array_shift($parts), 2);
        if (count($pair) !== 2 || trim($pair[0]) === '' || preg_match('/[\x00-\x20\x7f]/', trim($pair[0]))) {
            return false;
        }
        $cookie = ['name' => trim($pair[0]), 'value' => trim($pair[1]), 'expires' => null, 'path' => $defaultPath, 'domain' => $host, 'secure' => false, 'hostOnly' => true];
        $maxAge = null;
        $pathSpecified = false;
        foreach ($parts as $part) {
            $attribute = explode('=', trim($part), 2);
            $key = strtolower(trim($attribute[0]));
            $value = isset($attribute[1]) ? trim($attribute[1]) : '';
            if ($key === 'domain') {
                $domain = strtolower(ltrim($value, '.'));
                if ($domain === '' || ($host !== $domain && (filter_var($host, FILTER_VALIDATE_IP) || substr($host, -strlen('.' . $domain)) !== '.' . $domain)) || (strpos($domain, '.') === false && $host !== $domain)) {
                    return false;
                }
                $cookie['domain'] = $domain;
                $cookie['hostOnly'] = false;
            } elseif ($key === 'path' && substr($value, 0, 1) === '/') {
                $cookie['path'] = $value;
                $pathSpecified = true;
            } elseif ($key === 'expires') {
                $timestamp = strtotime($value);
                if ($timestamp !== false) {
                    $cookie['expires'] = $timestamp;
                }
            } elseif ($key === 'max-age' && preg_match('/^-?[0-9]+$/D', $value)) {
                $maxAge = (int) $value;
            } elseif ($key === 'secure') {
                $cookie['secure'] = true;
            }
        }
        if ($maxAge !== null) {
            $cookie['expires'] = $maxAge <= 0 ? time() : time() + min($maxAge, PHP_INT_MAX - time());
        }
        if (stripos($cookie['name'], '__Secure-') === 0 && !$cookie['secure']) {
            return false;
        }
        if (stripos($cookie['name'], '__Host-') === 0 && (!$cookie['secure'] || !$cookie['hostOnly'] || !$pathSpecified || $cookie['path'] !== '/')) {
            return false;
        }
        if ($this->req->getUrlParam('scheme') !== 'https') {
            // Insecure responses cannot set Secure cookies or overlay/delete
            // existing ones with a less secure cookie of the same name.
            if ($cookie['secure'] || $this->cli->hasSecureCookieOverlap($cookie['name'], $cookie['domain'], $cookie['path'])) {
                return false;
            }
        }
        return $cookie;
    }

    private function getRequestBuf()
    {
        // request line
        $cli = $this->cli;
        $req = $this->req;
        $pa = $req->getUrlParams();
        $header = $req->getMethod() . ' ' . $pa['path'];
        if (isset($pa['query'])) {
            $header .= '?' . $pa['query'];
        }
        $header .= ' HTTP/1.1' . Client::CRLF;
        // Encoding the body can generate Content-Type and Content-Length.
        $body = $req->getBody();
        Client::debug('request body(', strlen($body) . ')');
        $cli->applyCookie($req);
        if (!preg_match('/^[!#$%&\'*+.^_`|~0-9A-Z-]+$/D', $req->getMethod()) || preg_match('/[\x00-\x20\x7f]/', $pa['path'] . (isset($pa['query']) ? $pa['query'] : ''))) {
            throw new \InvalidArgumentException('Invalid request method or target');
        }
        foreach (array_merge($cli->getHeader(null), $req->getHeader(null)) as $key => $value) {
            if ($this->dropSensitiveHeaders && in_array(strtolower($key), ['authorization', 'proxy-authorization', 'referer', 'cookie'], true)) {
                continue;
            }
            $lower = strtolower($key);
            if ($lower === 'x-server-ip') {
                continue;
            }
            if ($lower === 'transfer-encoding' || ($lower === 'content-length' && (!is_scalar($value) || (string) $value !== (string) strlen($body)))) {
                throw new \InvalidArgumentException('Invalid or unsupported request framing');
            }
            $header .= $this->formatHeaderLine($key, $value);
        }
        Client::debug('request header bytes: ', strlen($header));
        return $header . Client::CRLF . $body;
    }

    private function formatHeaderLine($key, $value)
    {
        if (is_array($value)) {
            $line = '';
            foreach ($value as $val) {
                $line .= $this->formatHeaderLine($key, $val);
            }
            return $line;
        }
        if (!preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/D', $key) || preg_match('/[\r\n\x00]/', (string) $value)) {
            throw new \InvalidArgumentException('Invalid request header');
        }
        if (strpos($key, '-') === false) {
            $line = ucfirst($key);
        } else {
            $parts = explode('-', $key);
            $line = ucfirst($parts[0]);
            for ($i = 1; $i < count($parts); $i++) {
                $line .= '-' . ucfirst($parts[$i]);
            }
        }
        $line .= ': ' . $value . Client::CRLF;
        return $line;
    }
}
