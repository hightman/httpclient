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
 * HTTP response
 *
 * @author hightman
 * @since 1.0
 */
class Response
{
    use HeaderTrait;
    /**
     * @var integer response status code
     */
    public $status;
    /**
     * @var string Reason phrase, such as 'Not Found', 'Forbidden' ...
     */
    public $statusText;
    /**
     * @var string|null Transport or callback error message.
     */
    public $error;
    /**
     * @var string response body content.
     */
    public $body;
    /**
     * @var float Elapsed seconds since the original request started, including previous hops.
     */
    public $timeCost;
    /**
     * @var string|null Original request URL.
     */
    public $url;
    /**
     * @var integer number of redirects
     */
    public $numRedirected = 0;
    /** @var string|null URL of the current hop once processed. */
    public $effectiveUrl;
    /** @var string|null Machine-readable failure code. */
    public $errorCode;
    /** @var string|null Processing stage where the failure occurred. */
    public $errorPhase;

    /**
     * @return string|null Last processed URL, falling back to the original URL.
     */
    public function getEffectiveUrl()
    {
        return $this->effectiveUrl === null ? $this->url : $this->effectiveUrl;
    }

    /**
     * An HTTP error status alone does not indicate a transport failure.
     *
     * @return array{code:string,phase:string,message:string}|null Failure details or null on success.
     */
    public function getErrorInfo()
    {
        if (!$this->hasError()) {
            return null;
        }
        return [
            'code' => $this->errorCode ?: 'CALLBACK',
            'phase' => $this->errorPhase ?: 'callback',
            'message' => $this->error,
        ];
    }

    /**
     * Constructor
     * @param string|null $url Original request URL.
     */
    public function __construct($url)
    {
        $this->reset();
        $this->url = $url;
    }

    /**
     * Convert to string (body)
     * @return string
     */
    public function __toString()
    {
        return $this->body;
    }

    /**
     * Check has error or not
     * @return bool
     */
    public function hasError()
    {
        return $this->error !== null;
    }

    /**
     * Clear per-hop data while retaining the original URL and redirect count.
     */
    public function reset()
    {
        $this->status = 400;
        $this->statusText = 'Bad Request';
        $this->body = '';
        $this->error = null;
        $this->effectiveUrl = $this->errorCode = $this->errorPhase = null;
        $this->timeCost = 0;
        $this->clearHeader();
        $this->clearCookie();
    }

    /**
     * Redirect to another url
     * This method can be used in request callback.
     * @param string $url target url to be redirected to.
     */
    public function redirect($url)
    {
        // has redirect from upstream
        if (in_array($this->status, [301, 302, 303, 307, 308], true) && $this->hasHeader('location')) {
            return;
        }
        $this->status = 302;
        $this->setHeader('location', $url);
    }

    /**
     * Decode a JSON body with objects represented as associative arrays.
     *
     * @return mixed Decoded value, false for a non-JSON media type, or null on malformed JSON.
     * @see decodeJsonOrFail()
     */
    public function getJson()
    {
        if (!$this->hasJsonContentType()) {
            return false;
        }
        return json_decode($this->body, true);
    }

    /**
     * Decode JSON while preserving valid null and false values.
     *
     * @return mixed Decoded value with JSON objects represented as associative arrays.
     * @throws \UnexpectedValueException If the media type is not JSON or decoding fails.
     */
    public function decodeJsonOrFail()
    {
        if (!$this->hasJsonContentType()) {
            throw new \UnexpectedValueException('Expected a JSON Content-Type');
        }
        $value = json_decode($this->body, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $message = function_exists('json_last_error_msg') ? json_last_error_msg() : json_last_error();
            throw new \UnexpectedValueException('Invalid JSON: ' . $message, json_last_error());
        }
        return $value;
    }

    private function hasJsonContentType()
    {
        $contentType = $this->getHeader('content-type');
        return is_string($contentType) && preg_match('~(?:/|\+)json(?:\s*;|\s*$)~i', $contentType);
    }
}
