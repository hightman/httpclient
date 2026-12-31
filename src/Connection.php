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

    protected $outBuf, $outLen;
    private $lineBuffer = '';
    private $proxyBuffer = '';
    private $proxyOut = '';
    private $proxyOutNext = 0;
    private $proxyMethod = null;
    private $proxyAccepted = false;
    protected $arg, $sock, $conn, $flag = 0;
    private static $_objs = [];
    private static $_refs = [];
    private static $_lastError;

    /**
     * @var int proxy state
     */
    public $proxyState = 0;

    /**
     * @var array proxy setting
     */
    private static $_proxy = null;

    /**
     * Set socks5 proxy server
     * @param string $host proxy server address, passed null to disable
     * @param int $port proxy server port, default to 1080
     * @param string $user authentication username
     * @param string $pass authentication password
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
     * @param string $url proxy setting URL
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
     * Create connection, with built-in pool.
     * @param string $conn connection string, like `protocol://host:port`.
     * @param mixed $arg external argument, fetched by `[[getExArg()]]`
     * @return static the connection object, null if it reaches the upper limit of concurrent, or false on failure.
     */
    public static function connect($conn, $arg = null)
    {
        $obj = null;
        if (!isset(self::$_objs[$conn])) {
            self::$_objs[$conn] = [];
        }
        foreach (self::$_objs[$conn] as $tmp) {
            if (!($tmp->flag & self::FLAG_BUSY)) {
                Client::debug('reuse conn \'', $tmp->conn, '\': ', $tmp->sock);
                $obj = $tmp;
                break;
            }
        }
        if ($obj === null && count(self::$_objs[$conn]) < Client::$maxBurst) {
            $obj = new self($conn);
            self::$_objs[$conn][] = $obj;
            Client::debug('create conn \'', $conn, '\'');
        }
        if ($obj !== null) {
            $obj->arg = $arg;
            if ($obj->flag & self::FLAG_OPENED) {
                $obj->flag |= self::FLAG_REUSED;
            } else {
                if (!$obj->openSock()) {
                    return false;
                }
            }
            $obj->flag |= self::FLAG_BUSY;
            $obj->outBuf = null;
            $obj->outLen = 0;
        }
        return $obj;
    }

    /**
     * Find connection object by socket, used after stream_select()
     * @param resource $sock
     * @return Connection the connection object or null if not found.
     */
    public static function findBySock($sock)
    {
        $sock = strval($sock);
        return isset(self::$_refs[$sock]) ? self::$_refs[$sock] : null;
    }

    /**
     * Get last error
     * @return string the last error message.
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
        if ($realClose === true) {
            Client::debug('close conn \'', $this->conn, '\': ', $this->sock);
            $this->flag &= ~self::FLAG_OPENED;
            if (is_resource($this->sock)) {
                $this->delSockRef();
                fclose($this->sock);
            }
            $this->sock = false;
            $this->lineBuffer = $this->proxyBuffer = $this->proxyOut = '';
            $this->proxyState = 0;
            $this->proxyMethod = null;
            $this->proxyAccepted = false;
        } else {
            Client::debug('free conn \'', $this->conn, '\': ', $this->sock);
        }
    }

    /**
     * Append writing cache
     * @param $buf string data content.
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
     * Write data to socket
     * @param string $buf the string to be written, passing null to flush cache.
     * @return mixed the number of bytes were written, 0 if the buffer is full, or false on error.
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
        Client::debug('write data to socket: ', strlen($buf), ' = ', $n === false ? 'false' : $n);
        if ($n === 0 && $this->ioEmptyError()) {
            $n = false;
        }
        $this->ioFlagReset();
        return $n;
    }

    /**
     * Read one line (not contains \r\n at the end)
     * @return mixed line string, null when has not data, or false on error.
     */
    public function getLine()
    {
        $part = @fgets($this->sock, 8193);
        if ($part === false || $part === '') {
            $line = $this->ioEmptyError() ? false : null;
        } else {
            $this->lineBuffer .= $part;
            if (strlen($this->lineBuffer) > 65536) {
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
     * @return mixed the read string, null when has not data, or false on error.
     */
    public function read($size = 8192)
    {
        $buf = @fread($this->sock, max(1, min(8192, $size)));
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
        $state = $this->proxyState;
        $scheme = self::$_proxy['scheme'];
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
            if ($state === 2 && $this->proxyMethod === 2 && $buf === "\x05\x02" && isset(self::$_proxy['user'])) {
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

    /**
     * Write data for proxy communication
     * @return mixed
     */
    private function finishProxy()
    {
        $this->proxyState = 0;
        if (strncmp($this->conn, 'ssl:', 4) === 0 && !$this->enableCrypto()) {
            self::$_lastError = 'Enable crypto error: ' . self::lastPhpError();
            return false;
        }
        return true;
    }

    public function proxyWrite()
    {
        if ($this->proxyOut === '') {
            $state = $this->proxyState;
            $scheme = self::$_proxy['scheme'];
            $pa = parse_url($this->conn);
            $host = trim($pa['host'], '[]');
            $port = isset($pa['port']) ? $pa['port'] : 80;
            $this->proxyOutNext = $state + 1;
            if ($scheme === 'http' && $state === 1) {
                $authority = $pa['host'] . ':' . $port;
                $buf = 'CONNECT ' . $authority . ' HTTP/1.1' . Client::CRLF;
                $buf .= 'Host: ' . $authority . Client::CRLF;
                if (isset(self::$_proxy['user'])) {
                    $buf .= 'Proxy-Authorization: Basic ' . base64_encode(rawurldecode(self::$_proxy['user']) . ':' . rawurldecode(self::$_proxy['pass'])) . Client::CRLF;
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
                $this->proxyMethod = isset(self::$_proxy['user']) ? 2 : 0;
                $this->proxyOut = "\x05\x01" . chr($this->proxyMethod);
            } elseif ($scheme === 'socks5' && $state === 3) {
                $user = rawurldecode(self::$_proxy['user']);
                $pass = rawurldecode(self::$_proxy['pass']);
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
     * @return resource the connection socket
     */
    protected function openSock($repeat = false)
    {
        $this->delSockRef();
        $this->lineBuffer = $this->proxyBuffer = $this->proxyOut = '';
        $this->proxyState = 0;
        $this->proxyMethod = null;
        $this->proxyAccepted = false;
        $this->flag |= self::FLAG_NEW;
        if ($repeat === true) {
            @fclose($this->sock);
            $this->flag |= self::FLAG_NEW2;
        }
        // context options
        $useProxy = self::$_proxy !== null;
        $ctx = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]];
        if ($this->arg instanceof Processor) {
            $req = $this->arg->req;
            if ($req->disableProxy === true) {
                $useProxy = false;
            }
            if (!strncmp($this->conn, 'ssl:', 4)) {
                $ctx['ssl']['peer_name'] = $req->getUrlParam('host');
            }
            if (is_array($req->contextOptions)) {
                foreach ($req->contextOptions as $key => $value) {
                    if (isset($ctx[$key])) {
                        $ctx[$key] = array_merge($ctx[$key], $value);
                    } else {
                        $ctx[$key] = $value;
                    }
                }
            }
        }
        $conn = $useProxy ? 'tcp://' . self::$_proxy['host'] . ':' . self::$_proxy['port'] : $this->conn;
        $this->sock = @stream_socket_client($conn, $errno, $error, 10, STREAM_CLIENT_ASYNC_CONNECT, stream_context_create($ctx));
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
        if ($this->flag & self::FLAG_SELECT) {
            if (substr($this->conn, 0, 4) === 'ssl:') {
                $meta = stream_get_meta_data($this->sock);
                if ($meta['eof'] !== true && $meta['unread_bytes'] === 0) {
                    return false;
                }
            }
            if (!($this->flag & self::FLAG_REUSED) || !$this->openSock(true)) {
                self::$_lastError = ($this->flag & self::FLAG_NEW) ? 'Unable to connect' : 'Stream read error';
                self::$_lastError .= ': ' . self::lastPhpError();
                return true;
            }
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
        if ($this->sock !== false) {
            $sock = strval($this->sock);
            self::$_refs[$sock] = $this;
        }
    }

    protected function delSockRef()
    {
        if ($this->sock !== false) {
            $sock = strval($this->sock);
            unset(self::$_refs[$sock]);
        }
    }

    protected function __construct($conn)
    {
        $this->conn = $conn;
        $this->sock = false;
    }

    private function enableCrypto($enable = true)
    {
        $method = defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT : STREAM_CRYPTO_METHOD_TLS_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
            $method |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
        }
        stream_set_timeout($this->sock, 10);
        stream_set_blocking($this->sock, true);
        $res = @stream_socket_enable_crypto($this->sock, $enable, $method);
        stream_set_blocking($this->sock, false);
        return $res === true;
    }

    private static function lastPhpError()
    {
        $error = error_get_last();
        return ($error !== null && isset($error['message'])) ? $error['message'] : null;
    }
}
