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
 * HTTP request
 *
 * @author hightman
 * @since 1.0
 */
class Request
{
    use HeaderTrait;

    const DNS_CACHE_LIMIT = 1024;
    const DNS_CACHE_TTL = 60; // seconds

    /**
     * @var array|null Stream context options merged into connection defaults.
     * @see https://www.php.net/manual/en/context.php
     */
    public $contextOptions;

    /**
     * @var bool disable proxy for this request
     */
    public $disableProxy = false;

    private $_url, $_urlParams, $_rawUrl, $_body;
    private $_generatedHeaders = [];
    private $_formBody;
    private $_method = 'GET';
    private $_maxRedirect = 5;
    private $_totalTimeout;
    private $_maxResponseBytes;
    private $_postFields = [];
    private $_postFiles = [];
    private static $_dns = [];
    private static $_mimes = [
        'gif' => 'image/gif', 'png' => 'image/png', 'bmp' => 'image/bmp',
        'jpeg' => 'image/jpeg', 'pjpg' => 'image/pjpg', 'jpg' => 'image/jpeg',
        'tif' => 'image/tiff', 'htm' => 'text/html', 'css' => 'text/css',
        'html' => 'text/html', 'txt' => 'text/plain', 'gz' => 'application/x-gzip',
        'tgz' => 'application/x-gzip', 'tar' => 'application/x-tar',
        'zip' => 'application/zip', 'hqx' => 'application/mac-binhex40',
        'doc' => 'application/msword', 'pdf' => 'application/pdf',
        'ps' => 'application/postcript', 'rtf' => 'application/rtf',
        'dvi' => 'application/x-dvi', 'latex' => 'application/x-latex',
        'swf' => 'application/x-shockwave-flash', 'tex' => 'application/x-tex',
        'mid' => 'audio/midi', 'au' => 'audio/basic', 'mp3' => 'audio/mpeg',
        'ram' => 'audio/x-pn-realaudio', 'ra' => 'audio/x-realaudio',
        'rm' => 'audio/x-pn-realaudio', 'wav' => 'audio/x-wav', 'wma' => 'audio/x-ms-media',
        'wmv' => 'video/x-ms-media', 'mpg' => 'video/mpeg', 'mpga' => 'video/mpeg',
        'wrl' => 'model/vrml', 'mov' => 'video/quicktime', 'avi' => 'video/x-msvideo',
    ];

    /**
     * Constructor
     * @param string|null $url Initial request URL.
     * @param string|null $method Request method, defaulting to GET.
     */
    public function __construct($url = null, $method = null)
    {
        if ($url !== null) {
            $this->setUrl($url);
        }
        if ($method !== null) {
            $this->setMethod($method);
        }
    }

    /**
     * Convert to string
     * @return string url
     */
    public function __toString()
    {
        return $this->getUrl();
    }

    /**
     * Get max redirects
     * @return integer the max redirects.
     */
    public function getMaxRedirect()
    {
        return $this->_maxRedirect;
    }

    /**
     * Set max redirects
     * @param integer $num max redirects to be set.
     */
    public function setMaxRedirect($num)
    {
        $this->_maxRedirect = intval($num);
    }

    /**
     * @return string|null URL as supplied by the caller, or null before initialization.
     */
    public function getRawUrl()
    {
        return $this->_rawUrl;
    }

    /**
     * Get request URL
     * @return string|null Normalized URL, or null before initialization.
     */
    public function getUrl()
    {
        return $this->_url;
    }

    /**
     * Set request URL
     * Relative paths are resolved when the server provides HTTP_HOST.
     * @param string $url raw url
     */
    public function setUrl($url)
    {
        $this->removeGeneratedHeader('host');
        $this->removeGeneratedHeader('authorization');
        $this->_rawUrl = $url;
        if (strncasecmp($url, 'http://', 7) && strncasecmp($url, 'https://', 8) && isset($_SERVER['HTTP_HOST'])) {
            if (substr($url, 0, 1) != '/') {
                $url = substr($_SERVER['SCRIPT_NAME'], 0, strrpos($_SERVER['SCRIPT_NAME'], '/') + 1) . $url;
            }
            $https = !empty($_SERVER['HTTPS']) && strcasecmp($_SERVER['HTTPS'], 'off') !== 0;
            $url = ($https ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . $url;
        }
        $this->_url = str_replace('&amp;', '&', $url);
        $this->_urlParams = null;
    }

    /**
     * Prepare and cache the URL fields used to open the connection.
     *
     * The first call after invalidation may resolve DNS and generate Host
     * and Authorization headers. originHost identifies the URL host even
     * when the caller supplies a different Host header.
     *
     * @return array|false Parsed and derived fields, or false for an invalid URL.
     */
    public function getUrlParams()
    {
        if ($this->_urlParams === null) {
            if (!is_string($this->getUrl()) || $this->getUrl() === '') {
                return false;
            }
            $pa = @parse_url($this->getUrl());
            if ($pa === false || !isset($pa['host'])) {
                return false;
            }
            $pa['scheme'] = isset($pa['scheme']) ? strtolower($pa['scheme']) : 'http';
            if ($pa['scheme'] !== 'http' && $pa['scheme'] !== 'https') {
                return false;
            }
            if (!isset($pa['path'])) {
                $pa['path'] = '/';
            }
            // basic auth
            if (isset($pa['user']) && isset($pa['pass'])) {
                $this->applyBasicAuth($pa['user'], $pa['pass']);
            }
            // convert host to IP address
            $port = isset($pa['port']) ? intval($pa['port']) : ($pa['scheme'] === 'https' ? 443 : 80);
            $pa['originHost'] = strtolower(trim($pa['host'], '[]'));
            $pa['port'] = $port;
            $pa['ip'] = $this->hasHeader('x-server-ip') ?
                $this->getHeader('x-server-ip') : self::getIp($pa['originHost']);
            $ip = trim($pa['ip'], '[]');
            $address = strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip;
            $pa['conn'] = ($pa['scheme'] === 'https' ? 'ssl' : 'tcp') . '://' . $address . ':' . $port;
            // host header
            if (!$this->hasHeader('host')) {
                $hostHeader = strtolower($pa['host']);
                if ($port !== ($pa['scheme'] === 'https' ? 443 : 80)) {
                    $hostHeader .= ':' . $port;
                }
                $this->setGeneratedHeader('host', $hostHeader);
            } elseif (!isset($this->_generatedHeaders['host'])) {
                $pa['host'] = $this->getHeader('host');
            }
            $this->_urlParams = $pa;
        }
        return $this->_urlParams;
    }

    /**
     * Get url parameter by key
     * @param string $key parameter name
     * @return mixed URL field value, or null for an absent key or invalid URL.
     */
    public function getUrlParam($key)
    {
        $pa = $this->getUrlParams();
        return isset($pa[$key]) ? $pa[$key] : null;
    }

    /**
     * Get http request method
     * @return string the request method
     */
    public function getMethod()
    {
        return $this->_method;
    }

    /**
     * Set http request method
     * @param string $method request method
     */
    public function setMethod($method)
    {
        $method = strtoupper($method);
        if ($this->_method !== $method && $this->_body === null) {
            $this->resetFormBody();
        }
        $this->_method = $method;
    }

    /**
     * Prepare the body before collecting headers for transmission.
     *
     * Form encoding can generate Content-Type and Content-Length. The
     * encoded form is cached so multipart boundaries match the body.
     *
     * @return string Request payload.
     */
    public function getBody()
    {
        if ($this->_body !== null) {
            if (!$this->hasHeader('content-length')) {
                $this->setGeneratedHeader('content-length', strlen($this->_body));
            }
            return $this->_body;
        }
        if (!in_array($this->_method, ['POST', 'PUT', 'PATCH'], true)) {
            return '';
        }
        if ($this->_formBody === null) {
            $this->_formBody = $this->getPostBody();
        }
        $this->setGeneratedHeader('content-length', strlen($this->_formBody));
        return $this->_formBody;
    }

    private function resetFormBody()
    {
        $this->_formBody = null;
        $this->removeGeneratedHeader('content-type');
        $this->removeGeneratedHeader('content-length');
    }

    /**
     * Set http request body
     * @param string|null $body Explicit payload or null to clear it.
     */
    public function setBody($body)
    {
        $this->resetFormBody();
        $this->_body = $body === null ? null : (string) $body;
        $this->setGeneratedHeader('content-length', $this->_body === null ? null : strlen($this->_body));
    }

    /**
     * Encode the request body as JSON.
     * @param mixed $data json data
     * @throws \InvalidArgumentException if the value cannot be encoded
     */
    public function setJsonBody($data)
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            $message = function_exists('json_last_error_msg') ? json_last_error_msg() : json_last_error();
            throw new \InvalidArgumentException('Cannot encode JSON: ' . $message);
        }
        $this->setBody($body);
        $this->setGeneratedHeader('content-type', 'application/json');
    }

    /**
     * Add field for the request use POST
     * @param string $key field name.
     * @param mixed $value field value, array supported.
     */
    public function addPostField($key, $value)
    {
        $this->setMethod('POST');
        $this->setBody(null);
        if (!is_array($value)) {
            $this->_postFields[$key] = strval($value);
        } else {
            $value = $this->formatArrayField($value);
            foreach ($value as $k => $v) {
                $k = $key . '[' . $k . ']';
                $this->_postFields[$k] = $v;
            }
        }
    }

    /**
     * Add file to be uploaded for request use POST
     * @param string $key field name.
     * @param string $file file path to be uploaded.
     * @param string|null $content File contents or null to read from disk.
     * @throws \InvalidArgumentException if the specified file cannot be read
     */
    public function addPostFile($key, $file, $content = null)
    {
        if ($content === null) {
            if (!is_file($file) || ($content = @file_get_contents($file)) === false) {
                throw new \InvalidArgumentException('Cannot read upload file: ' . $file);
            }
        }
        $this->setMethod('POST');
        $this->setBody(null);
        $this->_postFiles[$key] = [basename($file), $content];
    }

    /**
     * Combine request body from post fields & files
     * @return string request body content
     */
    protected function getPostBody()
    {
        $data = '';
        if (count($this->_postFiles) > 0) {
            $boundary = md5($this->_rawUrl . microtime());
            foreach ($this->_postFields as $k => $v) {
                $data .= '--' . $boundary . Client::CRLF . 'Content-Disposition: form-data; name="' . $k . '"'
                    . Client::CRLF . Client::CRLF . $v . Client::CRLF;
            }
            foreach ($this->_postFiles as $k => $v) {
                $ext = strtolower(substr($v[0], strrpos($v[0], '.') + 1));
                $type = isset(self::$_mimes[$ext]) ? self::$_mimes[$ext] : 'application/octet-stream';
                $data .= '--' . $boundary . Client::CRLF . 'Content-Disposition: form-data; name="' . $k . '"; filename="' . $v[0] . '"'
                    . Client::CRLF . 'Content-Type: ' . $type . Client::CRLF . 'Content-Transfer-Encoding: binary'
                    . Client::CRLF . Client::CRLF . $v[1] . Client::CRLF;
            }
            $data .= '--' . $boundary . '--' . Client::CRLF;
            $this->setGeneratedHeader('content-type', 'multipart/form-data; boundary=' . $boundary);
        } else {
            if (count($this->_postFields) > 0) {
                foreach ($this->_postFields as $k => $v) {
                    $data .= '&' . rawurlencode($k) . '=' . rawurlencode($v);
                }
                $data = substr($data, 1);
                $this->setGeneratedHeader('content-type', 'application/x-www-form-urlencoded');
            }
        }
        return $data;
    }

    /**
     * Set the time budget across queueing, connection setup and redirects.
     *
     * The event loop checks the deadline between operations. Synchronous
     * DNS resolution and callbacks can run past it.
     *
     * @param float|null $seconds Null disables the deadline. Negative values become zero.
     * @return void
     */
    public function setTotalTimeout($seconds)
    {
        $this->_totalTimeout = $seconds === null ? null : max(0.0, (float) $seconds);
    }

    /**
     * @return float|null Total budget in seconds, or null if disabled.
     */
    public function getTotalTimeout()
    {
        return $this->_totalTimeout;
    }

    /**
     * Limit both the received entity and the decoded body on each response.
     *
     * @param int|null $bytes Null disables the limit. Negative values become zero.
     * @return void
     */
    public function setMaxResponseBytes($bytes)
    {
        $this->_maxResponseBytes = $bytes === null ? null : max(0, (int) $bytes);
    }

    /**
     * @return int|null Maximum body size in bytes, or null if unlimited.
     */
    public function getMaxResponseBytes()
    {
        return $this->_maxResponseBytes;
    }

    // get ip address
    protected static function getIp($host)
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $host;
        }
        if (!isset(self::$_dns[$host]) || self::$_dns[$host][1] <= time()) {
            unset(self::$_dns[$host]);
            if (count(self::$_dns) >= self::DNS_CACHE_LIMIT) {
                reset(self::$_dns);
                unset(self::$_dns[key(self::$_dns)]);
            }
            self::$_dns[$host] = [gethostbyname($host), time() + self::DNS_CACHE_TTL];
        }
        return self::$_dns[$host][0];
    }

    // format array field (convert N-DIM(n>=2) array => 2-DIM array)
    private function formatArrayField($arr, $pk = null)
    {
        $ret = [];
        foreach ($arr as $k => $v) {
            if ($pk !== null) {
                $k = $pk . $k;
            }
            if (is_array($v)) {
                $ret = array_merge($ret, $this->formatArrayField($v, $k . ']['));
            } else {
                $ret[$k] = $v;
            }
        }
        return $ret;
    }

    private function headerChanged($key)
    {
        if ($key === null) {
            $this->_generatedHeaders = [];
            $this->_formBody = null;
        } else {
            unset($this->_generatedHeaders[$key]);
        }
        if ($key === null || $key === 'host' || $key === 'x-server-ip') {
            $this->_urlParams = null;
        }
    }

    private function setGeneratedHeader($key, $value)
    {
        $this->setHeader($key, $value);
        if ($value !== null) {
            $this->_generatedHeaders[$key] = true;
        }
    }

    private function removeGeneratedHeader($key)
    {
        if (isset($this->_generatedHeaders[$key])) {
            $this->setHeader($key, null);
        }
    }

    // apply basic auth
    private function applyBasicAuth($user, $pass)
    {
        $this->setGeneratedHeader('authorization', 'Basic ' . base64_encode($user . ':' . $pass));
    }
}
