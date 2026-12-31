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
 * Http response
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
     * @var string response status line, such as 'Not Found', 'Forbidden' ...
     */
    public $statusText;
    /**
     * @var string error message, null if has not error.
     */
    public $error;
    /**
     * @var string response body content.
     */
    public $body;
    /**
     * @var float time cost to complete this request.
     */
    public $timeCost;
    /**
     * @var string raw request url.
     */
    public $url;
    /**
     * @var integer number of redirects
     */
    public $numRedirected = 0;
    public $effectiveUrl;
    public $errorCode;
    public $errorPhase;

    public function getEffectiveUrl()
    {
        return $this->effectiveUrl === null ? $this->url : $this->effectiveUrl;
    }

    /** A transport failure is distinct from a valid HTTP error response. */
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
     * @param string $url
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
     * Reset object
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
     * Get json response data
     * @return mixed
     */
    public function getJson()
    {
        if (!$this->hasJsonContentType()) {
            return false;
        }
        return json_decode($this->body, true);
    }

    /** Decode a JSON response without conflating null, false and parse failures. */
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
