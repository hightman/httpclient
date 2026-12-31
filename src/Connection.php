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
 * Connection manager
 *
 * @author hightman
 * @since 1.0
 */
class Connection
{
    /**
     * The connection socket flags
     */
    const FLAG_NEW = 0x01;
    const FLAG_NEW2 = 0x02;
    const FLAG_BUSY = 0x04;
    const FLAG_OPENED = 0x08;
    const FLAG_REUSED = 0x10;
    const FLAG_SELECT = 0x20;

    // Socket read limits in bytes, including line terminators.
    const READ_BUFFER_SIZE = 8192;
    const MAX_LINE_BYTES = 65536;

    // Socket timeout argument and proxy TLS handshake timeout, in seconds.
    const CONNECT_TIMEOUT = 10;
    const PROXY_TLS_TIMEOUT = 10;

    protected $outBuf, $outLen;
    private $lineBuffer = '';
    private $proxyBuffer = '';
    private $proxyOut = '';
    private $proxyOutNext = 0;
    private $proxyMethod = null;
    // Even proxy states wait for reads before sending any HTTP data.
    const PROXY_TLS = 8;
    private $tlsDeadline;
    private $proxyAccepted = false;
    private $proxy;
    private $context;
    private $lastUsed = 0;
    protected $arg, $sock, $conn, $flag = 0;
    private static $_objs = [];
    private static $_refs = [];
    private static $_lastError;

    /**
     * Odd states send a frame. A completed write advances to the next even state.
     * States 1/2 negotiate the initial request, 3/4 authenticate SOCKS5,
     * and 5/6 open the SOCKS5 tunnel. State 8 resumes TLS on readable events.
     *
     * @var int Zero when no proxy negotiation is pending.
     */
    public $proxyState = 0;

    /**
     * @var array|null Proxy configuration shared by all clients.
     */
    private static $_proxy = null;

    /**
     * Set socks5 proxy server
     * @param string|null $host Proxy server address or null to disable.
     * @param int $port proxy server port, default to 1080
     * @param string|null $user Authentication username.
     * @param string|null $pass Authentication password.
     * @deprecated use `useProxy` instead
     */
    public static function useSocks5($host, $port = 1080, $user = null, $pass = null)
    {
        if ($host === null || $host === '') {
            self::useProxy(null);
            return;
        }
        $url = 'socks5://';
        if ($user !== null && $pass !== null) {
            $url .= rawurlencode($user) . ':' . rawurlencode($pass) . '@';
        }
        $url .= $host . ':' . $port;
        self::useProxy($url);
    }

    /**
     * Proxy setting
     *   - socks5 with authentication: socks5://user:pass@127.0.0.1:1080
     *   - socks4: socks4://127.0.0.1:1080
     *   - http with authentication: http://user:pass@127.0.0.1:8080
     *   - http without authentication: 127.0.0.1:1080
     * @param string|null $url Proxy URL or null to disable proxying.
     */
    public static function useProxy($url)
    {
        self::$_proxy = null;
        if (!empty($url)) {
            if (!strpos($url, '://')) {
                $url = 'http://' . $url;
            }
            $pa = parse_url($url);
            if ($pa === false || empty($pa['host'])) {
                return;
            }
            if (!isset($pa['scheme'])) {
                $pa['scheme'] = 'http';
            } else {
                $pa['scheme'] = strtolower($pa['scheme']);
            }
            if (!isset($pa['port'])) {
                $pa['port'] = substr($pa['scheme'], 0, 5) === 'socks' ? 1080 : 80;
            }
            if (isset($pa['user']) && !isset($pa['pass'])) {
                $pa['pass'] = '';
            }
            if ($pa['scheme'] === 'tcp' || $pa['scheme'] === 'https') {
                $pa['scheme'] = 'http';
            }
            if ($pa['scheme'] === 'socks') {
                $pa['scheme'] = isset($pa['user']) ? 'socks5' : 'socks4';
            }
            if (in_array($pa['scheme'], ['http', 'socks4', 'socks5'])) {
                self::$_proxy = $pa;
                Client::debug('use proxy: ', $pa['scheme'], '://', $pa['host'], ':', $pa['port']);
            } else {
                Client::debug('invalid proxy URL');
            }
        }
    }

    /**
     * Acquire a connection from the pool or start an asynchronous connection.
     *
     * @param string $conn Transport endpoint such as tcp://127.0.0.1:80.
     * @param mixed $arg Owner returned by getExArg(). A Processor supplies request options.
     * @return Connection|null|false Null when the pool is busy, false on failure.
     */
    public static function connect($conn, $arg = null)
    {
        if (!is_string($conn) || $conn === '') {
            self::$_lastError = 'Invalid URL';
            return false;
        }
        self::prunePool();
        self::$_lastError = null;
        $proxy = self::$_proxy;
        $context = ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]];
        $host = null;
        if ($arg instanceof Processor) {
            $req = $arg->req;
            $proxy = $req->disableProxy ? null : $proxy;
            $host = $req->getUrlParam('originHost');
            if (strncmp($conn, 'ssl:', 4) === 0) {
                $context['ssl']['peer_name'] = $host;
            }
            if (is_array($req->contextOptions)) {
                $context = array_replace_recursive($context, $req->contextOptions);
            }
        } elseif (strncmp($conn, 'ssl:', 4) === 0) {
            $context['ssl']['peer_name'] = parse_url($conn, PHP_URL_HOST);
        }
        // Preserve IP-based sharing for plain HTTP, but never mix TLS identities,
        // proxy routes or differing stream context settings.
        $identity = [$conn, $proxy, $context, strncmp($conn, 'ssl:', 4) === 0 ? $host : null];
        $key = self::poolIdentity($identity);
        $obj = null;
        if (!isset(self::$_objs[$key])) {
            self::$_objs[$key] = [];
        }
        $busy = 0;
        foreach (self::$_objs[$key] as $tmp) {
            if ($tmp->flag & self::FLAG_BUSY) {
                ++$busy;
            }
        }
        if ($busy >= max(1, (int) Client::$maxBurst)) {
            return null;
        }
        foreach (self::$_objs[$key] as $tmp) {
            if (!($tmp->flag & self::FLAG_BUSY)) {
                // Detect connections closed while idle, and discard old idle sockets.
                if (is_resource($tmp->sock) && ($tmp->lastUsed + Client::$idleTimeout < microtime(true) || feof($tmp->sock))) {
                    $tmp->close(true);
                }
                $obj = $tmp;
                break;
            }
        }
        if ($obj === null && count(self::$_objs[$key]) < max(1, (int) Client::$maxBurst)) {
            $obj = new self($conn);
            $obj->proxy = $proxy;
            $obj->context = $context;
            self::$_objs[$key][] = $obj;
        }
        if ($obj !== null) {
            $obj->arg = $arg;
            if ($obj->flag & self::FLAG_OPENED) {
                $obj->flag |= self::FLAG_REUSED;
            } elseif (!$obj->openSock()) {
                $obj->close(true);
                return false;
            }
            $obj->flag |= self::FLAG_BUSY;
            $obj->outBuf = null;
            $obj->outLen = 0;
        }
        return $obj;
    }

    private static function poolIdentity($value)
    {
        // Stream context options can contain resources or callbacks. Do not
        // accidentally collapse distinct resources into the same serialized key.
        $serialize = function ($item) use (&$serialize) {
            if (is_array($item)) {
                $out = [];
                foreach ($item as $k => $v) {
                    $out[$k] = $serialize($v);
                }
                return ['array', $out];
            }
            if (is_object($item)) {
                return ['object', spl_object_hash($item)];
            }
            if (is_resource($item)) {
                return ['resource', (string) $item];
            }
            return ['scalar', $item];
        };
        return hash('sha256', serialize($serialize($value)));
    }

    private static function prunePool()
    {
        $idle = [];
        foreach (self::$_objs as $key => $list) {
            foreach ($list as $i => $obj) {
                if ($obj->flag & self::FLAG_BUSY) {
                    continue;
                }
                if (!is_resource($obj->sock) || feof($obj->sock) || microtime(true) - $obj->lastUsed > Client::$idleTimeout) {
                    $obj->close(true);
                    unset(self::$_objs[$key][$i]);
                } else {
                    $idle[] = [$key, $i, $obj->lastUsed];
                }
            }
            if (!self::$_objs[$key]) {
                unset(self::$_objs[$key]);
            }
        }
        $limit = max(0, (int) Client::$maxIdleConnections);
        if (count($idle) > $limit) {
            usort($idle, function ($a, $b) { return $a[2] == $b[2] ? 0 : ($a[2] < $b[2] ? -1 : 1); });
            foreach (array_slice($idle, 0, count($idle) - $limit) as $entry) {
                self::$_objs[$entry[0]][$entry[1]]->close(true);
                unset(self::$_objs[$entry[0]][$entry[1]]);
                if (!self::$_objs[$entry[0]]) {
                    unset(self::$_objs[$entry[0]]);
                }
            }
        }
    }

    /**
     * Find connection object by socket, used after stream_select()
     * @param resource $sock
     * @return Connection|null Connection registered for this socket.
     */
    public static function findBySock($sock)
    {
        $sock = strval($sock);
        return isset(self::$_refs[$sock]) ? self::$_refs[$sock] : null;
    }

    /**
     * Get last error
     * @return string|null Most recent connection error, shared across the pool.
     */
    public static function getLastError()
    {
        return self::$_lastError;
    }

    /**
     * Close the connection
     * @param boolean $realClose whether to shutdown the connection, default is added to the pool for next request.
     */
    public function close($realClose = false)
    {
        $this->arg = null;
        $this->flag &= ~self::FLAG_BUSY;
        // Decide before dropping the buffer: a partial write cannot be pooled.
        $discard = $realClose === true || !$this->sock || $this->hasDataToWrite();
        $this->outBuf = null;
        $this->outLen = 0;
        if ($discard) {
            Client::debug('close conn \'', $this->conn, '\': ', $this->sock);
            if (is_resource($this->sock)) {
                $this->delSockRef();
                fclose($this->sock);
            }
            $this->flag = 0;
            $this->sock = false;
            $this->lineBuffer = $this->proxyBuffer = $this->proxyOut = '';
            $this->proxyState = 0;
            $this->proxyMethod = null;
            $this->proxyAccepted = false;
        } else {
            $this->lastUsed = microtime(true);
            Client::debug('free conn \'', $this->conn, '\': ', $this->sock);
            // A completed batch may not acquire another connection. Enforce
            // the idle cache limit as soon as a socket becomes idle.
            self::prunePool();
        }
    }

    /**
     * Append writing cache
     * @param string $buf Data to append to the write buffer.
     */
    public function addWriteData($buf)
    {
        if ($this->outBuf === null) {
            $this->outBuf = $buf;
        } else {
            $this->outBuf .= $buf;
        }
    }

    /**
     * @return boolean if there is data to be written.
     */
    public function hasDataToWrite()
    {
        if ($this->proxyState > 0) {
            return $this->proxyState & 1 ? true : false;
        }
        return ($this->outBuf !== null && strlen($this->outBuf) > $this->outLen);
    }

    /**
     * Write directly or advance the pending proxy or request write.
     *
     * @param string|null $buf Pass null to flush pending data.
     * @return int|false Bytes written, zero for no progress, or false on failure.
     */
    public function write($buf = null)
    {
        if ($buf === null) {
            if ($this->proxyState > 0) {
                return $this->proxyWrite();
            }
            $len = 0;
            if ($this->hasDataToWrite()) {
                $buf = $this->outLen > 0 ? substr($this->outBuf, $this->outLen) : $this->outBuf;
                $len = $this->write($buf);
                if ($len !== false) {
                    $this->outLen += $len;
                }
            }
            return $len;
        }
        $n = @fwrite($this->sock, $buf);
        if ($n === false) {
            self::$_lastError = 'Socket write failed: ' . self::lastPhpError();
        } elseif ($n > 0) {
            $this->touch();
        }
        Client::debug('write data to socket: ', strlen($buf), ' = ', $n === false ? 'false' : $n);
        if ($n === 0 && $this->ioEmptyError()) {
            $n = false;
        }
        $this->ioFlagReset();
        return $n;
    }

    private function touch()
    {
        if ($this->arg instanceof Processor) {
            $this->arg->lastActivity = microtime(true);
        }
    }

    /**
     * Read one line, retaining partial data across calls.
     *
     * @return string|null|false Line without its terminator, null while incomplete, or false on EOF or error.
     */
    public function getLine()
    {
        // fgets() reserves one byte of the supplied length.
        $part = @fgets($this->sock, self::READ_BUFFER_SIZE + 1);
        if ($part === false || $part === '') {
            $line = $this->ioEmptyError() ? false : null;
        } else {
            $this->touch();
            $this->lineBuffer .= $part;
            if (strlen($this->lineBuffer) > self::MAX_LINE_BYTES) {
                self::$_lastError = 'HTTP header line too long';
                $line = false;
            } elseif (substr($this->lineBuffer, -1) === "\n") {
                $line = rtrim($this->lineBuffer, "\r\n");
                $this->lineBuffer = '';
            } else {
                $line = null;
            }
        }
        $this->ioFlagReset();
        return $line;
    }

    /**
     * Read data from socket
     * @param int $size the max number of bytes to be read.
     * @return string|null|false Data, null while waiting, or false on EOF or error.
     */
    public function read($size = self::READ_BUFFER_SIZE)
    {
        $buf = @fread($this->sock, max(1, min(self::READ_BUFFER_SIZE, $size)));
        if (is_string($buf) && $buf !== '') {
            $this->touch();
        }
        if ($buf === '' || $buf === false) {
            $buf = $this->ioEmptyError() ? false : null;
        }
        $this->ioFlagReset();
        return $buf;
    }

    /**
     * Read data for proxy communication
     * @return bool
     */
    public function proxyRead()
    {
        if ($this->proxyState === self::PROXY_TLS) {
            return $this->continueTls();
        }
        $state = $this->proxyState;
        $scheme = $this->proxy['scheme'];
        if ($scheme === 'http') {
            while (($line = $this->getLine()) !== null) {
                if ($line === false) {
                    return false;
                }
                if ($line === '') {
                    if (!$this->proxyAccepted) {
                        self::$_lastError = 'Invalid HTTP proxy response';
                        return false;
                    }
                    return $this->finishProxy();
                }
                if (!$this->proxyAccepted) {
                    if (!preg_match('/^HTTP\/1\.[01] 2[0-9]{2}(?: |$)/', $line)) {
                        self::$_lastError = 'HTTP proxy rejected CONNECT';
                        return false;
                    }
                    $this->proxyAccepted = true;
                }
            }
            return true;
        }
        // SOCKS replies can arrive across several packets. Accumulate exactly
        // the required bytes, including variable-length SOCKS5 bound addresses.
        $length = $scheme === 'socks4' ? 8 : ($state === 6 ? 4 : 2);
        if ($scheme === 'socks5' && $state === 6 && strlen($this->proxyBuffer) >= 4) {
            $atyp = ord($this->proxyBuffer[3]);
            if ($atyp === 1) {
                $length = 10;
            } elseif ($atyp === 4) {
                $length = 22;
            } elseif ($atyp === 3) {
                $length = strlen($this->proxyBuffer) < 5 ? 5 : 7 + ord($this->proxyBuffer[4]);
            } else {
                self::$_lastError = 'Invalid SOCKS5 address type';
                return false;
            }
        }
        if (strlen($this->proxyBuffer) < $length) {
            $buf = $this->read($length - strlen($this->proxyBuffer));
            if ($buf === false) {
                return false;
            }
            $this->proxyBuffer .= (string) $buf;
            if (strlen($this->proxyBuffer) < $length) {
                return true;
            }
            if ($scheme === 'socks5' && $state === 6 && $length <= 5) {
                return $this->proxyRead();
            }
        }
        $buf = $this->proxyBuffer;
        $this->proxyBuffer = '';
        if ($scheme === 'socks4' && substr($buf, 0, 2) === "\x00\x5a") {
            return $this->finishProxy();
        }
        if ($scheme === 'socks5') {
            if ($state === 2 && $this->proxyMethod === 0 && $buf === "\x05\x00") {
                $this->proxyState = 5;
                return true;
            }
            if ($state === 2 && $this->proxyMethod === 2 && $buf === "\x05\x02" && isset($this->proxy['user'])) {
                $this->proxyState = 3;
                return true;
            }
            if ($state === 4 && $buf === "\x01\x00") {
                $this->proxyState = 5;
                return true;
            }
            if ($state === 6 && substr($buf, 0, 3) === "\x05\x00\x00") {
                return $this->finishProxy();
            }
        }
        self::$_lastError = 'SOCKS proxy rejected negotiation';
        return false;
    }

    private function finishProxy()
    {
        $this->proxyState = 0;
        if (strncmp($this->conn, 'ssl:', 4) !== 0) {
            return true;
        }
        $this->proxyState = self::PROXY_TLS;
        $this->tlsDeadline = microtime(true) + self::PROXY_TLS_TIMEOUT;
        return $this->continueTls();
    }

    /**
     * @return float|null Unix timestamp in seconds while proxy TLS is pending.
     */
    public function getHandshakeDeadline()
    {
        return $this->proxyState === self::PROXY_TLS ? $this->tlsDeadline : null;
    }

    /**
     * Write data for proxy communication
     * @return int|false Bytes written for the current frame, or false on failure.
     */
    public function proxyWrite()
    {
        if ($this->proxyOut === '') {
            $state = $this->proxyState;
            $scheme = $this->proxy['scheme'];
            $pa = parse_url($this->conn);
            $host = trim($pa['host'], '[]');
            $port = isset($pa['port']) ? $pa['port'] : 80;
            $this->proxyOutNext = $state + 1;
            if ($scheme === 'http' && $state === 1) {
                $authority = $pa['host'] . ':' . $port;
                $buf = 'CONNECT ' . $authority . ' HTTP/1.1' . Client::CRLF;
                $buf .= 'Host: ' . $authority . Client::CRLF;
                if (isset($this->proxy['user'])) {
                    $buf .= 'Proxy-Authorization: Basic ' . base64_encode(rawurldecode($this->proxy['user']) . ':' . rawurldecode($this->proxy['pass'])) . Client::CRLF;
                }
                $this->proxyOut = $buf . Client::CRLF;
            } elseif ($scheme === 'socks4' && $state === 1) {
                // SOCKS4a carries a hostname when no IPv4 address is available.
                if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                    self::$_lastError = 'SOCKS4 cannot connect to IPv6';
                    return false;
                }
                $ipv4 = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
                $this->proxyOut = "\x04\x01" . pack('n', $port) . ($ipv4 ? inet_pton($host) : "\x00\x00\x00\x01") . "\x00";
                if (!$ipv4) {
                    $this->proxyOut .= $host . "\x00";
                }
            } elseif ($scheme === 'socks5' && $state === 1) {
                $this->proxyMethod = isset($this->proxy['user']) ? 2 : 0;
                $this->proxyOut = "\x05\x01" . chr($this->proxyMethod);
            } elseif ($scheme === 'socks5' && $state === 3) {
                $user = rawurldecode($this->proxy['user']);
                $pass = rawurldecode($this->proxy['pass']);
                if (strlen($user) > 255 || strlen($pass) > 255) {
                    self::$_lastError = 'SOCKS5 credentials too long';
                    return false;
                }
                $this->proxyOut = chr(1) . chr(strlen($user)) . $user . chr(strlen($pass)) . $pass;
            } elseif ($scheme === 'socks5' && $state === 5) {
                $ip = @inet_pton($host);
                if ($ip !== false) {
                    $address = (strlen($ip) === 4 ? "\x01" : "\x04") . $ip;
                } elseif (strlen($host) <= 255) {
                    $address = "\x03" . chr(strlen($host)) . $host;
                } else {
                    self::$_lastError = 'SOCKS5 hostname too long';
                    return false;
                }
                $this->proxyOut = "\x05\x01\x00" . $address . pack('n', $port);
            } else {
                self::$_lastError = 'Invalid proxy negotiation state';
                return false;
            }
        }
        $n = $this->write($this->proxyOut);
        if ($n !== false) {
            $this->proxyOut = substr($this->proxyOut, $n);
            if ($this->proxyOut === '') {
                $this->proxyState = $this->proxyOutNext;
            }
        }
        return $n;
    }

    /**
     * Get the connection socket
     * @return resource|false the socket
     */
    public function getSock()
    {
        $this->flag |= self::FLAG_SELECT;
        return $this->sock;
    }

    /**
     * @return mixed the external argument
     */
    public function getExArg()
    {
        return $this->arg;
    }

    /**
     * Destructor.
     */
    public function __destruct()
    {
        $this->close(true);
    }

    /**
     * @param boolean $repeat whether it is repeat connection
     * @return resource|false Socket or false if opening it failed.
     */
    protected function openSock($repeat = false)
    {
        $this->delSockRef();
        $this->flag |= self::FLAG_NEW;
        if ($repeat === true) {
            if (is_resource($this->sock)) {
                fclose($this->sock);
            }
            $this->flag |= self::FLAG_NEW2;
        }
        $useProxy = $this->proxy !== null;
        $ctx = $this->context;
        $this->lineBuffer = $this->proxyBuffer = $this->proxyOut = '';
        $this->proxyState = 0;
        $this->proxyMethod = null;
        $this->proxyAccepted = false;
        $conn = $useProxy ? 'tcp://' . $this->proxy['host'] . ':' . $this->proxy['port'] : $this->conn;
        $this->sock = @stream_socket_client($conn, $errno, $error, self::CONNECT_TIMEOUT,
            STREAM_CLIENT_ASYNC_CONNECT, stream_context_create($ctx));
        if ($this->sock === false) {
            if (empty($error)) {
                $error = self::lastPhpError();
            }
            Client::debug($repeat ? 're' : '', 'open \'', $conn, '\' failed: ', $error);
            self::$_lastError = $error;
        } else {
            Client::debug($repeat ? 're' : '', 'open \'', $conn, '\' success: ', $this->sock);
            stream_set_blocking($this->sock, false);
            $this->flag |= self::FLAG_OPENED;
            $this->addSockRef();
            if ($useProxy === true) {
                $this->proxyState = 1;
            }
        }
        return $this->sock;
    }

    protected function ioEmptyError()
    {
        if (!is_resource($this->sock) || feof($this->sock)) {
            // Never replay a request after any bytes were transmitted: POST and
            // other non-idempotent actions may already have been processed.
            if (($this->flag & self::FLAG_REUSED) && $this->outLen === 0 && $this->openSock(true)) {
                return false;
            }
            self::$_lastError = 'Connection closed: ' . self::lastPhpError();
            return true;
        }
        return false;
    }

    protected function ioFlagReset()
    {
        $this->flag &= ~(self::FLAG_NEW | self::FLAG_REUSED | self::FLAG_SELECT);
        if ($this->flag & self::FLAG_NEW2) {
            $this->flag |= self::FLAG_NEW;
            $this->flag ^= self::FLAG_NEW2;
        }
    }

    protected function addSockRef()
    {
        if (is_resource($this->sock)) {
            $sock = strval($this->sock);
            self::$_refs[$sock] = $this;
        }
    }

    protected function delSockRef()
    {
        if (is_resource($this->sock)) {
            $sock = strval($this->sock);
            unset(self::$_refs[$sock]);
        }
    }

    protected function __construct($conn)
    {
        $this->conn = $conn;
        $this->sock = false;
    }

    private function continueTls()
    {
        $method = defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT : STREAM_CRYPTO_METHOD_TLS_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
            $method |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        }
        $result = @stream_socket_enable_crypto($this->sock, true, $method);
        if ($result === 0) {
            return true; // Resume on the next handshake record.
        }
        if ($result !== true) {
            self::$_lastError = 'Enable crypto error: ' . self::lastPhpError();
            return false;
        }
        $this->touch();
        $this->proxyState = 0;
        return true;
    }

    private static function lastPhpError()
    {
        $error = error_get_last();
        return ($error !== null && isset($error['message'])) ? $error['message'] : null;
    }
}
