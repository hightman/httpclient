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
 * Interface for classes that parse the HTTP response.
 *
 * @author hightman
 * @since 1.0
 */
interface ParseInterface
{
    /**
     * Handle a response before the client decides whether to follow a redirect.
     *
     * The client resets the same Response object for the next hop.
     * Clone it here to retain a snapshot of an intermediate response.
     *
     * @param Response $res Response for this hop, including any transport error.
     * @param Request $req Request for this hop.
     * @param int|string|null $key Batch key or null for a single request.
     * @return void
     */
    public function parse(Response $res, Request $req, $key);
}
