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
 * Shared HTTP header, cookie matching and persistence operations.
 *
 * @author hightman
 * @since 1.0
 */
trait HeaderTrait
{
    protected $_headers = [];
    protected $_cookies = [];
    private $_cookieSnapshot = [];

    /**
     * Set http header or headers
     * @param mixed $key string key or key-value pairs to set multiple headers.
     * @param string|int|array|null $value Header value or null to remove it.
     * @param boolean $toLower convert key to lowercase
     */
    public function setHeader($key, $value = null, $toLower = true)
    {
        if (is_array($key)) {
            foreach ($key as $k => $v) {
                $this->setHeader($k, $v, $toLower);
            }
        } else {
            if ($toLower === true) {
                $key = strtolower($key);
            }
            $this->headerChanged($key);
            if ($value === null) {
                unset($this->_headers[$key]);
            } else {
                $this->_headers[$key] = $value;
            }
        }
    }

    /**
     * Add http header or headers
     * @param mixed $key string key or key-value pairs to be added.
     * @param string|int|null $value Value to append. Null is ignored.
     * @param boolean $toLower convert key to lowercase
     */
    public function addHeader($key, $value = null, $toLower = true)
    {
        if (is_array($key)) {
            foreach ($key as $k => $v) {
                $this->addHeader($k, $v, $toLower);
            }
        } else {
            if ($value !== null) {
                if ($toLower === true) {
                    $key = strtolower($key);
                }
                $this->headerChanged($key);
                if (!isset($this->_headers[$key])) {
                    $this->_headers[$key] = $value;
                } else {
                    if (is_array($this->_headers[$key])) {
                        $this->_headers[$key][] = $value;
                    } else {
                        $this->_headers[$key] = [$this->_headers[$key], $value];
                    }
                }
            }
        }
    }

    /**
     * Clean http header
     */
    public function clearHeader()
    {
        $this->headerChanged(null);
        $this->_headers = [];
    }

    /**
     * Request replaces this hook to invalidate cached URL data and distinguish
     * caller-supplied headers from generated ones.
     *
     * @param string|null $key Header being changed, or null when clearing all headers.
     */
    private function headerChanged($key)
    {
    }

    /**
     * Get a http header or all http headers
     * @param mixed $key the header key to be got, or null to get all headers
     * @param boolean $toLower convert key to lowercase
     * @return array|string|int|null All headers, a single or repeated value, or null if absent.
     */
    public function getHeader($key = null, $toLower = true)
    {
        if ($key === null) {
            return $this->_headers;
        }
        if ($toLower === true) {
            $key = strtolower($key);
        }
        return isset($this->_headers[$key]) ? $this->_headers[$key] : null;
    }

    /**
     * Check HTTP header is set or not
     * @param string $key the header key to be check, not case sensitive
     * @param boolean $toLower convert key to lowercase
     * @return boolean if there is http header with the name.
     */
    public function hasHeader($key, $toLower = true)
    {
        if ($toLower === true) {
            $key = strtolower($key);
        }
        return isset($this->_headers[$key]);
    }

    /**
     * Store a cookie without URL encoding.
     *
     * For compatibility with older overrides, secure and hostOnly are positional
     * arguments 6 and 7 only. Both default to false. Overrides forwarding to the
     * parent must pass these flags through to preserve cookie scope.
     *
     * @param string $key cookie name
     * @param string|null $value Cookie value or null to delete it.
     * @param int|null $expires Unix expiry timestamp or null for a session cookie.
     * @param string $domain cookie domain
     * @param string $path cookie path
     */
    public function setRawCookie($key, $value, $expires = null, $domain = '-', $path = '/')
    {
        // Keep the 1.13 declaration for subclasses. 1.14 added two positional flags.
        $secure = func_num_args() > 5 && func_get_arg(5);
        $hostOnly = func_num_args() > 6 && func_get_arg(6);
        $domain = strtolower($domain);
        if (substr($domain, 0, 1) === '.') {
            $domain = substr($domain, 1);
        }
        if (!isset($this->_cookies[$domain])) {
            $this->_cookies[$domain] = [];
        }
        if (!isset($this->_cookies[$domain][$path])) {
            $this->_cookies[$domain][$path] = [];
        }
        $list = &$this->_cookies[$domain][$path];
        if ($value === null || ($expires !== null && $expires <= time())) {
            unset($list[$key]);
        } else {
            $list[$key] = ['value' => $value, 'expires' => $expires, 'secure' => (bool) $secure, 'hostOnly' => (bool) $hostOnly];
        }
    }

    /**
     * Set a normal cookie
     * @param string $key cookie name
     * @param string|null $value Cookie value or null to delete it.
     */
    public function setCookie($key, $value)
    {
        $this->setRawCookie($key, $value === null ? null : rawurlencode((string) $value));
    }

    /**
     * Check whether a network cookie would overlay a live Secure cookie.
     *
     * Following the HTTP cookie storage algorithm, domain matching is
     * symmetric, but the new path must match the existing Secure path.
     */
    public function hasSecureCookieOverlap($key, $domain, $path)
    {
        $now = time();
        foreach ($this->_cookies as $storedDomain => $paths) {
            if ($storedDomain !== '-' && !$this->cookieDomainMatches($domain, $storedDomain)
                && !$this->cookieDomainMatches($storedDomain, $domain)) {
                continue;
            }
            foreach ($paths as $storedPath => $list) {
                if (!$this->cookiePathMatches($path, $storedPath) || !isset($list[$key])) {
                    continue;
                }
                $record = $list[$key];
                if (!empty($record['secure']) && ($record['expires'] === null || $record['expires'] > $now)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function cookieDomainMatches($host, $domain)
    {
        return (string) $host === (string) $domain
            || (!filter_var($host, FILTER_VALIDATE_IP) && substr($host, -strlen('.' . $domain)) === '.' . $domain);
    }

    private function cookiePathMatches($path, $cookiePath)
    {
        return $path === $cookiePath
            || (strncmp($cookiePath, $path, strlen($cookiePath)) === 0
                && (substr($cookiePath, -1) === '/' || substr($path, strlen($cookiePath), 1) === '/'));
    }

    /**
     * Clean all cookies
     * @param string $domain use null to clean all cookies, '-' to clean current cookies.
     * @param string $path
     */
    public function clearCookie($domain = '-', $path = null)
    {
        if ($domain === null) {
            $this->_cookies = [];
        } else {
            $domain = strtolower($domain);
            if ($path === null) {
                unset($this->_cookies[$domain]);
            } else {
                if (isset($this->_cookies[$domain])) {
                    unset($this->_cookies[$domain][$path]);
                }
            }
        }
    }

    /**
     * Get cookie value
     * @param string $key passing null to get all cookies
     * @param string $domain passing '-' to fetch from current session,
     * @return array|null|string
     */
    public function getCookie($key, $domain = '-')
    {
        $domain = strtolower($domain);
        if ($key === null) {
            $cookies = [];
        }
        $host = $domain;
        while (true) {
            if (isset($this->_cookies[$domain])) {
                foreach ($this->_cookies[$domain] as $path => $list) {
                    foreach ($list as $name => $record) {
                        if (($record['expires'] !== null && $record['expires'] <= time()) || (!empty($record['hostOnly']) && $host !== $domain)) {
                            continue;
                        }
                        if ($key === null && !isset($cookies[$name])) {
                            $cookies[$name] = $record;
                        } elseif ($key !== null && (string) $key === (string) $name) {
                            return rawurldecode($record['value']);
                        }
                    }
                }
            }
            if (($pos = strpos($domain, '.', 1)) === false) {
                break;
            }
            $domain = substr($domain, $pos + 1);
        }
        return $key === null ? $cookies : null;
    }

    /**
     * Replace the request's Cookie header with matching cookies.
     * Optional positional argument 2 (includeGlobal) defaults to true.
     * @param Request $req
     */
    public function applyCookie($req)
    {
        $includeGlobal = func_num_args() < 2 || func_get_arg(1);
        // Match the URL origin rather than a caller-supplied Host header.
        $host = strtolower(trim(parse_url($req->getUrl(), PHP_URL_HOST), '[]'));
        $path = $req->getUrlParam('path');
        $secure = $req->getUrlParam('scheme') === 'https';
        $cookies = $this->fetchCookieToSend($host, $path, $secure, $includeGlobal);
        if ($this !== $req) {
            $cookies = array_merge($cookies, $req->fetchCookieToSend($host, $path, $secure, $includeGlobal));
        }
        $req->setHeader('cookie', null);
        if ($cookies) {
            $req->setHeader('cookie', implode('; ', $cookies));
        }
    }

    /**
     * Optional positional arguments 3 and 4 are secure (default false)
     * and includeGlobal (default true).
     *
     * @param string $host Origin hostname.
     * @param string $path Request path.
     * @return string[] Cookie pairs indexed by name, preferring the most specific path.
     */
    public function fetchCookieToSend($host, $path)
    {
        $secure = func_num_args() > 2 && func_get_arg(2);
        $includeGlobal = func_num_args() < 4 || func_get_arg(3);
        $now = time();
        $host = strtolower($host);
        $matches = [];
        foreach ($this->_cookies as $domain => $paths) {
            if ($domain === '-' ? !$includeGlobal : ($host !== $domain && substr($host, -strlen('.' . $domain)) !== '.' . $domain)) {
                continue;
            }
            foreach ($paths as $cookiePath => $list) {
                if (!$this->cookiePathMatches($path, $cookiePath)) {
                    continue;
                }
                foreach ($list as $name => $record) {
                    if ((!empty($record['hostOnly']) && $host !== $domain) || (!empty($record['secure']) && !$secure) || ($record['expires'] !== null && $record['expires'] <= $now)) {
                        continue;
                    }
                    $matches[] = [$name, $record['value'], strlen($cookiePath), strlen($domain)];
                }
            }
        }
        // Prefer the most specific path, then domain, preserving the public
        // method's historical one-value-per-name return shape.
        usort($matches, function ($a, $b) {
            return $a[2] === $b[2] ? $b[3] - $a[3] : $b[2] - $a[2];
        });
        $cookies = [];
        foreach ($matches as $match) {
            if (!isset($cookies[$match[0]])) {
                $cookies[$match[0]] = $match[0] . '=' . $match[1];
            }
        }
        return $cookies;
    }

    protected function fetchCookieToSave()
    {
        $now = time();
        $cookies = [];
        foreach ($this->_cookies as $domain => $_list1) {
            $list1 = [];
            foreach ($_list1 as $path => $_list2) {
                $list2 = [];
                foreach ($_list2 as $k => $v) {
                    if ($v['expires'] === null || $v['expires'] <= $now) {
                        continue;
                    }
                    $list2[$k] = $v;
                }
                if (count($list2) > 0) {
                    $list1[$path] = $list2;
                }
            }
            if (count($list1) > 0) {
                $cookies[$domain] = $list1;
            }
        }
        return $cookies;
    }

    protected function loadCookie($file)
    {
        $this->_cookieSnapshot = [];
        if (!is_file($file)) {
            return;
        }
        $data = file_get_contents($file);
        if ($data === false) {
            return;
        }
        $this->_cookieSnapshot = self::decodeCookieFile($data);
        foreach ($this->_cookieSnapshot as $domain => $paths) {
            foreach ($paths as $path => $list) {
                foreach ($list as $name => $cookie) {
                    $this->setRawCookie($name, $cookie['value'], $cookie['expires'], $domain, $path,
                        $cookie['secure'], $cookie['hostOnly']);
                }
            }
        }
    }

    private static function decodeCookieFile($data)
    {
        $records = [];
        $cookies = json_decode($data, true);
        // Accept legacy storage only with object construction disabled (PHP 7+).
        if (!is_array($cookies) && PHP_VERSION_ID >= 70000) {
            $cookies = @unserialize($data, ['allowed_classes' => false]);
        }
        if (!is_array($cookies)) {
            return [];
        }
        foreach ($cookies as $domain => $paths) {
            if (!is_array($paths)) {
                continue;
            }
            foreach ($paths as $path => $list) {
                if (!is_array($list)) {
                    continue;
                }
                foreach ($list as $name => $record) {
                    if (!is_array($record) || !isset($record['value']) || !is_string($record['value'])) {
                        continue;
                    }
                    $expires = isset($record['expires']) && is_numeric($record['expires']) ? (int) $record['expires'] : null;
                    // Old files lack scope metadata: conservatively treat them as
                    // host-only and secure, except explicitly global manual cookies.
                    $secure = isset($record['secure']) ? (bool) $record['secure'] : $domain !== '-';
                    $hostOnly = isset($record['hostOnly']) ? (bool) $record['hostOnly'] : $domain !== '-';
                    if ($expires !== null && $expires > time()) {
                        $records[$domain][$path][$name] = [
                            'value' => $record['value'], 'expires' => $expires,
                            'secure' => $secure, 'hostOnly' => $hostOnly,
                        ];
                    }
                }
            }
        }
        return $records;
    }

    // Apply only this client's changes, so a stale reader cannot overwrite
    // unrelated updates or restore a cookie removed by another writer.
    private function mergeCookieChanges($latest)
    {
        $local = $this->fetchCookieToSave();
        foreach ($this->_cookieSnapshot as $domain => $paths) {
            foreach ($paths as $path => $list) {
                foreach ($list as $name => $old) {
                    if (!isset($local[$domain][$path][$name])) {
                        unset($latest[$domain][$path][$name]);
                    }
                }
                if (empty($latest[$domain][$path])) {
                    unset($latest[$domain][$path]);
                }
            }
            if (empty($latest[$domain])) {
                unset($latest[$domain]);
            }
        }
        foreach ($local as $domain => $paths) {
            foreach ($paths as $path => $list) {
                foreach ($list as $name => $record) {
                    if (!isset($this->_cookieSnapshot[$domain][$path][$name])
                        || $this->_cookieSnapshot[$domain][$path][$name] !== $record) {
                        $latest[$domain][$path][$name] = $record;
                    }
                }
            }
        }
        return $latest;
    }

    protected function saveCookie($file)
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            return;
        }
        // Lock a stable sibling: rename() replaces the jar's inode. Never
        // unlink the lock here, as other writers may already be waiting on it.
        $lock = @fopen($file . '.lock', 'c');
        if (!$lock) {
            return;
        }
        if (flock($lock, LOCK_EX)) {
            clearstatcache(true, $file);
            $contents = is_file($file) ? file_get_contents($file) : '';
            if ($contents !== false) {
                $latest = self::decodeCookieFile($contents);
                $this->writeCookieFile($dir, $file, $this->mergeCookieChanges($latest));
            }
        }
        fclose($lock);
    }

    private function writeCookieFile($dir, $file, $cookies)
    {
        $data = json_encode($cookies);
        if ($data === false) {
            return;
        }
        $temp = tempnam($dir, '.httpclient-cookie-');
        if ($temp === false) {
            return;
        }
        if (!chmod($temp, 0600) || file_put_contents($temp, $data) !== strlen($data) || !rename($temp, $file)) {
            @unlink($temp);
        }
    }
}
