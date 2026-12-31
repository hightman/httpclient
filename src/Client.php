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
 * Http client
 *
 * @author hightman
 * @since 1.0
 */
class Client
{
    use HeaderTrait;
    const PACKAGE = __CLASS__;
    const VERSION = '1.x';
    const CRLF = "\r\n";

    /**
     * @var int Maximum concurrent connections per pool (address, proxy, context and TLS host).
     */
    public static $maxBurst = 10;

    /** @var float Idle connection lifetime in seconds. */
    public static $idleTimeout = 30;
    /** @var int Maximum number of cached idle connections. */
    public static $maxIdleConnections = 128;

    private $_cookiePath, $_parser, $_timeout;
    private $_maxConcurrency;
    private static $_debugOpen = false;
    private static $_processKey;

    /**
     * Open/close debug mode
     * @param string $msg
     */
    public static function debug($msg)
    {
        if ($msg === 'open' || $msg === 'close') {
            self::$_debugOpen = $msg === 'open';
        } elseif (self::$_debugOpen === true) {
            $key = self::$_processKey === null ? '' : '[' . self::$_processKey . '] ';
            echo '[DEBUG] ', date('H:i:s '), $key, implode('', func_get_args()), self::CRLF;
        }
    }

    /**
     * Decompress data
     * @param string $data compressed string
     * @return string|false decompressed data or false on failure
     */
    public static function gzdecode($data)
    {
        return function_exists('gzdecode') ? @gzdecode($data) : false;
    }

    /**
     * Constructor
     * @param callable|ParseInterface|null $p Handler for each response, including redirect hops.
     */
    public function __construct($p = null)
    {
        $this->applyDefaultHeader();
        $this->setParser($p);
    }

    /**
     * Merge unexpired persistent cookies into the configured file.
     */
    public function __destruct()
    {
        if ($this->_cookiePath !== null) {
            $this->saveCookie($this->_cookiePath);
        }
    }

    /**
     * Set the inactivity timeout for each active request (null disables it)
     * @param float|null $sec Idle time in seconds. Negative values are clamped to zero.
     */
    public function setTimeout($sec)
    {
        $this->_timeout = $sec === null ? null : max(0.0, (float) $sec);
    }

    /**
     * Limit active requests across all connection pools in one exec() call.
     *
     * @param int|null $limit Values below one become one. Null leaves only the per-pool limit.
     * @return void
     */
    public function setMaxConcurrency($limit)
    {
        $this->_maxConcurrency = $limit === null ? null : max(1, (int) $limit);
    }

    /**
     * Set cookie storage path
     * Persistent cookies are merged into the jar when this client is destroyed.
     * @param string $file file path to store cookies.
     */
    public function setCookiePath($file)
    {
        $this->_cookiePath = $file;
        $this->loadCookie($file);
    }

    /**
     * Set response parse handler
     * @param callable|ParseInterface|null $p Pass null to clear the handler.
     */
    public function setParser($p)
    {
        if ($p === null || $p instanceof ParseInterface || is_callable($p)) {
            $this->_parser = $p;
        }
    }

    /**
     * Run parse handler
     * @param Response $res response object
     * @param Request $req request object
     * @param int|string|null $key Batch key or null for a single request.
     */
    public function runParser($res, $req, $key = null)
    {
        if ($this->_parser !== null) {
            self::debug('run parser: ', $req->getRawUrl());
            if ($this->_parser instanceof ParseInterface) {
                $this->_parser->parse($res, $req, $key);
            } else {
                call_user_func($this->_parser, $res, $req, $key);
            }
        }
    }

    /**
     * Clear headers and apply defaults.
     */
    public function clearHeader()
    {
        $this->_headers = [];
        $this->applyDefaultHeader();
    }

    /**
     * Send a HEAD request or a keyed batch of HEAD requests.
     *
     * @param string|string[] $url URL or list of URLs.
     * @param array $params Query parameters appended to each URL.
     * @return Response|Response[]|false A response, a keyed batch, or false for an empty batch.
     */
    public function head($url, $params = [])
    {
        if (is_array($url)) {
            return $this->mhead($url, $params);
        }
        return $this->exec($this->buildRequest('HEAD', $url, $params));
    }

    /**
     * Send multiple HEAD requests in parallel.
     *
     * @param string[] $urls URLs indexed by request key.
     * @param array $params Query parameters appended to each URL.
     * @return Response[]|false Responses indexed by input key, or false for an empty batch.
     */
    public function mhead($urls, $params = [])
    {
        return $this->exec($this->buildRequests('HEAD', $urls, $params));
    }

    /**
     * Send a GET request or a keyed batch of GET requests.
     *
     * @param string|string[] $url URL or list of URLs.
     * @param array $params Query parameters appended to each URL.
     * @return Response|Response[]|false A response, a keyed batch, or false for an empty batch.
     */
    public function get($url, $params = [])
    {
        if (is_array($url)) {
            return $this->mget($url, $params);
        }
        return $this->exec($this->buildRequest('GET', $url, $params));
    }

    /**
     * Send multiple GET requests in parallel.
     *
     * @param string[] $urls URLs indexed by request key.
     * @param array $params Query parameters appended to each URL.
     * @return Response[]|false Responses indexed by input key, or false for an empty batch.
     */
    public function mget($urls, $params = [])
    {
        return $this->exec($this->buildRequests('GET', $urls, $params));
    }

    /**
     * Send a DELETE request or a keyed batch of DELETE requests.
     *
     * @param string|string[] $url URL or list of URLs.
     * @param array $params Query parameters appended to each URL.
     * @return Response|Response[]|false A response, a keyed batch, or false for an empty batch.
     */
    public function delete($url, $params = [])
    {
        if (is_array($url)) {
            return $this->mdelete($url, $params);
        }
        return $this->exec($this->buildRequest('DELETE', $url, $params));
    }

    /**
     * Send multiple DELETE requests in parallel.
     *
     * @param string[] $urls URLs indexed by request key.
     * @param array $params Query parameters appended to each URL.
     * @return Response[]|false Responses indexed by input key, or false for an empty batch.
     */
    public function mdelete($urls, $params = [])
    {
        return $this->exec($this->buildRequests('DELETE', $urls, $params));
    }

    /**
     * Shortcut of POST request
     * @param string|Request $url request URL string, or request object.
     * @param array $params post fields.
     * @return Response result response object.
     */
    public function post($url, $params = [])
    {
        $req = $url instanceof Request ? $url : $this->buildRequest('POST', $url);
        foreach ($params as $key => $value) {
            $req->addPostField($key, $value);
        }
        return $this->exec($req);
    }

    /**
     * Shortcut of PUT request
     * @param string|Request $url request URL string, or request object.
     * @param string $content content to be put.
     * @return Response result response object.
     */
    public function put($url, $content = '')
    {
        $req = $url instanceof Request ? $url : $this->buildRequest('PUT', $url);
        $req->setBody($content);
        return $this->exec($req);
    }

    /**
     * Send a GET request and decode the JSON response.
     * @param string $url request URL string.
     * @param array $params extra query params, appended to URL.
     * @return mixed Decoded value, false for a non-JSON media type, or null on malformed JSON.
     */
    public function getJson($url, $params = [])
    {
        $req = $this->buildRequest('GET', $url, $params);
        $req->setHeader('accept', 'application/json');
        $res = $this->exec($req);
        return $res === false ? false : $res->getJson();
    }

    /**
     * Send a POST request and decode the JSON response.
     * @param string $url request URL string.
     * @param mixed $params Value to encode as JSON.
     * @throws \InvalidArgumentException If JSON encoding fails.
     * @return mixed Decoded value, false for a non-JSON media type, or null on malformed JSON.
     */
    public function postJson($url, $params = [])
    {
        $req = $this->buildRequest('POST', $url);
        $req->setHeader('accept', 'application/json');
        $req->setJsonBody($params);
        $res = $this->exec($req);
        return $res === false ? false : $res->getJson();
    }

    /**
     * Send a PUT request and decode the JSON response.
     * @param string $url request URL string.
     * @param mixed $params Value to encode as JSON.
     * @throws \InvalidArgumentException If JSON encoding fails.
     * @return mixed Decoded value, false for a non-JSON media type, or null on malformed JSON.
     */
    public function putJson($url, $params = [])
    {
        $req = $this->buildRequest('PUT', $url);
        $req->setHeader('accept', 'application/json');
        $req->setJsonBody($params);
        $res = $this->exec($req);
        return $res === false ? false : $res->getJson();
    }

    /**
     * Run one request or a batch, preserving the input keys.
     *
     * Callbacks run for each hop before redirects are followed. A thrown
     * exception aborts the remaining requests and propagates to the caller.
     *
     * @param Request|Request[] $req Batch entries other than Request objects are ignored.
     * @return Response|Response[]|false False if there are no requests to run.
     */
    public function exec($req)
    {
        // build recs
        $recs = [];
        if ($req instanceof Request) {
            $recs[] = new Processor($this, $req);
        } elseif (is_array($req)) {
            foreach ($req as $key => $value) {
                if ($value instanceof Request) {
                    $recs[$key] = new Processor($this, $value, $key);
                }
            }
        }
        if (count($recs) === 0) {
            return false;
        }
        try {
            // loop to process
            while (true) {
                // Queued requests can expire while all connection slots are busy.
                $rfds = $wfds = [];
                $nextDeadline = $xfds = null;
                $active = 0;
                $progress = false;
                if ($this->_maxConcurrency !== null) {
                    foreach ($recs as $rec) {
                        if ($rec->conn) {
                            ++$active;
                        }
                    }
                }
                foreach ($recs as $rec) {
                    if ($rec->finished) {
                        continue;
                    }
                    self::$_processKey = $rec->key;
                    $deadline = $rec->nextDeadline($this->_timeout);
                    if (!$rec->conn && ($deadline === null || microtime(true) < $deadline)
                        && ($this->_maxConcurrency === null || $active < $this->_maxConcurrency)) {
                        if ($rec->getConn()) {
                            ++$active;
                            $deadline = $rec->nextDeadline($this->_timeout);
                        } elseif ($rec->finished) {
                            $progress = true;
                            continue;
                        }
                    }
                    if ($deadline !== null) {
                        if (microtime(true) >= $deadline) {
                            if ($rec->conn) {
                                --$active;
                            }
                            $rec->finish('TIMEOUT');
                            $progress = true;
                            continue;
                        }
                        $nextDeadline = $nextDeadline === null ? $deadline : min($nextDeadline, $deadline);
                    }
                    if ($rec->conn) {
                        $rfds[] = $rec->conn->getSock();
                        if ($rec->conn->hasDataToWrite()) {
                            $wfds[] = $rec->conn->getSock();
                        }
                    }
                }
                self::$_processKey = null;
                if (!$rfds) {
                    if ($progress) {
                        continue; // A timeout may have freed a slot for an earlier request.
                    }
                    foreach ($recs as $rec) {
                        if (!$rec->finished) {
                            $rec->finish('NO AVAILABLE CONNECTION');
                        }
                    }
                    break;
                }
                // select sockets
                self::debug('stream_select(rfds[', count($rfds), '], wfds[', count($wfds), ']) ...');
                if ($nextDeadline === null) {
                    $num = @stream_select($rfds, $wfds, $xfds, null);
                } else {
                    $wait = max(0, $nextDeadline - microtime(true));
                    $sec = (int) $wait;
                    $usec = (int) (($wait - $sec) * 1000000);
                    $num = @stream_select($rfds, $wfds, $xfds, $sec, $usec);
                }
                self::debug('select result: ', $num === false ? 'false' : $num);
                if ($num === false) {
                    foreach ($recs as $rec) {
                        if (!$rec->finished) {
                            $rec->finish('SELECT ERROR');
                        }
                    }
                    break;
                } elseif ($num > 0) {
                    // rfds
                    foreach ($rfds as $sock) {
                        if (!($conn = Connection::findBySock($sock)) || !$conn->getExArg()) {
                            continue;
                        }
                        $rec = $conn->getExArg();
                        /* @var $rec Processor */
                        self::$_processKey = $rec->key;
                        $rec->recv();
                    }
                    // wfds
                    foreach ($wfds as $sock) {
                        if (!($conn = Connection::findBySock($sock)) || !$conn->getExArg()) {
                            continue;
                        }
                        $rec = $conn->getExArg();
                        /* @var $rec Processor */
                        self::$_processKey = $rec->key;
                        $rec->send();
                    }
                }
            }
        } catch (\Exception $e) {
            $this->abortRequests($recs);
            throw $e;
        } catch (\Throwable $e) {
            $this->abortRequests($recs);
            throw $e;
        }
        // return value
        if (!is_array($req)) {
            $ret = $recs[0]->res;
        } else {
            $ret = [];
            foreach ($recs as $key => $rec) {
                $ret[$key] = $rec->res;
            }
        }
        return $ret;
    }

    private function abortRequests($requests)
    {
        foreach ($requests as $request) {
            if ($request->conn) {
                $request->conn->close(true);
                $request->conn = null;
            }
        }
        self::$_processKey = null;
    }

    /**
     * Build a http request
     * @param string $method
     * @param string $url
     * @param array $params
     * @return Request
     */
    protected function buildRequest($method, $url, $params = [])
    {
        if (count($params) > 0) {
            $parts = explode('#', $url, 2);
            $url = $parts[0];
            $query = http_build_query($params);
            if ($query !== '') {
                if (strpos($url, '?') === false) {
                    $url .= '?';
                } elseif (substr($url, -1) !== '&' && substr($url, -1) !== '?') {
                    $url .= '&';
                }
                $url .= $query;
            }
            if (isset($parts[1])) {
                $url .= '#' . $parts[1];
            }
        }
        return new Request($url, $method);
    }

    /**
     * Build multiple http requests
     * @param string $method
     * @param array $urls
     * @param array $params
     * @return Request[]
     */
    protected function buildRequests($method, $urls, $params = [])
    {
        $reqs = [];
        foreach ($urls as $key => $url) {
            $reqs[$key] = $this->buildRequest($method, $url, $params);
        }
        return $reqs;
    }

    /**
     * @return string default user-agent
     */
    protected function defaultAgent()
    {
        $agent = 'Mozilla/5.0 (Compatible; ' . self::PACKAGE . '/' . self::VERSION . ') ';
        $agent .= 'php-' . php_sapi_name() . '/' . phpversion() . ' ';
        $agent .= php_uname('s') . '/' . php_uname('r');
        return $agent;
    }

    /**
     * Default HTTP headers
     */
    protected function applyDefaultHeader()
    {
        $this->setHeader([
            'accept' => '*/*',
            'accept-language' => 'zh-cn,zh',
            'connection' => 'Keep-Alive',
            'user-agent' => $this->defaultAgent(),
        ]);
    }
}
