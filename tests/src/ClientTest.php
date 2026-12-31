<?php

namespace hightman\http\tests;

use hightman\http\Client;
use hightman\http\ParseInterface;
use hightman\http\Request;
use hightman\http\Response;
use PHPUnit\Framework\TestCase;

/**
 * Records requests at the public execution boundary, without making a network call.
 * The real execution loop is tested by the Processor and loopback regression suites.
 */
final class RecordingClient extends Client
{
    public $lastRequest;
    public $available = true;

    public function exec($req)
    {
        $this->lastRequest = $req;
        if (!$this->available) {
            return false;
        }
        if (is_array($req)) {
            $responses = [];
            foreach ($req as $key => $request) {
                $responses[$key] = $this->makeResponse($request);
            }
            return $responses;
        }
        return $this->makeResponse($req);
    }

    private function makeResponse(Request $request): Response
    {
        $response = new Response($request->getRawUrl());
        $response->status = 200;
        $response->setHeader('content-type', 'application/json');
        $response->body = '{"ok":true}';
        return $response;
    }
}

final class ClientTest extends TestCase
{
    protected function tearDown(): void
    {
        Client::debug('close');
    }

    public function testDefaultAndRestoredClientHeaders(): void
    {
        $client = new Client();
        self::assertSame('*/*', $client->getHeader('accept'));
        self::assertSame('Keep-Alive', $client->getHeader('connection'));
        self::assertStringContainsString(Client::PACKAGE, $client->getHeader('user-agent'));
        $client->setHeader('x-extra', 'custom');
        $client->setHeader('accept', 'application/json');
        $client->clearHeader();
        self::assertSame('*/*', $client->getHeader('accept'));
        self::assertNull($client->getHeader('x-extra'));
    }

    public function testDebugCanBeEnabledAndDisabled(): void
    {
        ob_start();
        try {
            Client::debug('close');
            Client::debug('INVISIBLE-A');
            Client::debug('open');
            Client::debug('visible', '-message');
            Client::debug('close');
            Client::debug('INVISIBLE-B');
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertStringContainsString('[DEBUG]', $output);
        self::assertStringContainsString('visible-message', $output);
        self::assertStringNotContainsString('INVISIBLE-A', $output);
        self::assertStringNotContainsString('INVISIBLE-B', $output);
    }

    public function testGzipHelperHandlesValidAndInvalidData(): void
    {
        $data = "a\x00b\r\n";
        self::assertSame($data, Client::gzdecode(gzencode($data)));
        self::assertFalse(Client::gzdecode('not gzip'));
    }

    public function testCallableParserReceivesResponseRequestAndKey(): void
    {
        $seen = [];
        $client = new Client(function ($response, $request, $key) use (&$seen) {
            $seen[] = [$response, $request, $key];
        });
        $request = new Request('http://127.0.0.1/');
        $response = new Response($request->getUrl());
        $client->runParser($response, $request, 'named');
        self::assertSame([[$response, $request, 'named']], $seen);
        $client->setParser(null);
        $client->runParser($response, $request);
        self::assertCount(1, $seen);
    }

    public function testParserInterfaceAndInvalidParserDoNotReplaceValidHandler(): void
    {
        $parser = new class implements ParseInterface {
            public $seen = [];
            public function parse(Response $res, Request $req, $key)
            {
                $this->seen[] = [$res, $req, $key];
            }
        };
        $client = new Client();
        $client->setParser($parser);
        $client->setParser(new \stdClass());
        $request = new Request('http://127.0.0.1/');
        $response = new Response($request->getUrl());
        $client->runParser($response, $request, 4);
        self::assertSame([[$response, $request, 4]], $parser->seen);
    }

    public function testReadAndDeleteShortcutsAppendQueryAndUseCorrectMethod(): void
    {
        $client = new RecordingClient();
        foreach (['get' => 'GET', 'head' => 'HEAD', 'delete' => 'DELETE'] as $shortcut => $method) {
            $response = $client->$shortcut('http://127.0.0.1/items?old=1', ['q' => 'a b']);
            self::assertInstanceOf(Response::class, $response);
            self::assertSame($method, $client->lastRequest->getMethod());
            self::assertSame('http://127.0.0.1/items?old=1&q=a+b', $client->lastRequest->getUrl());
            $client->$shortcut('http://127.0.0.1/items', ['q' => 1]);
            self::assertSame('http://127.0.0.1/items?q=1', $client->lastRequest->getUrl());
        }
    }

    public function testParallelShortcutsPreserveKeysAndMethods(): void
    {
        $client = new RecordingClient();
        $urls = ['a' => 'http://127.0.0.1/a', 9 => 'http://127.0.0.1/b'];
        foreach (['get' => 'GET', 'head' => 'HEAD', 'delete' => 'DELETE'] as $shortcut => $method) {
            foreach ([$shortcut, 'm' . $shortcut] as $operation) {
                $responses = $client->$operation($urls, ['q' => 1]);
                self::assertSame(['a', 9], array_keys($responses));
                self::assertSame($method, $client->lastRequest['a']->getMethod());
                self::assertSame($method, $client->lastRequest[9]->getMethod());
                self::assertSame($urls[9] . '?q=1', $client->lastRequest[9]->getUrl());
            }
        }
    }

    public function testPostShortcutCreatesFormAndAcceptsRequestObject(): void
    {
        $client = new RecordingClient();
        $client->post('http://127.0.0.1/', ['a' => 'one']);
        self::assertSame('POST', $client->lastRequest->getMethod());
        self::assertSame('a=one', $client->lastRequest->getBody());
        $request = new Request('http://127.0.0.1/', 'POST');
        $request->addPostField('a', 'one');
        $client->post($request, ['b' => 'two']);
        self::assertSame($request, $client->lastRequest);
        self::assertSame('a=one&b=two', $request->getBody());
    }

    public function testPutShortcutPreservesExactRawBody(): void
    {
        $client = new RecordingClient();
        $client->put('http://127.0.0.1/', "a\x00b");
        self::assertSame('PUT', $client->lastRequest->getMethod());
        self::assertSame("a\x00b", $client->lastRequest->getBody());
        $request = new Request('http://127.0.0.1/', 'PUT');
        $client->put($request, 'next');
        self::assertSame($request, $client->lastRequest);
        self::assertSame('next', $request->getBody());
    }

    public function testJsonShortcutsBuildRequestsAndDecodeResponse(): void
    {
        $client = new RecordingClient();
        self::assertSame(['ok' => true], $client->getJson('http://127.0.0.1/', ['id' => 4]));
        self::assertSame('http://127.0.0.1/?id=4', $client->lastRequest->getUrl());
        self::assertSame('GET', $client->lastRequest->getMethod());
        self::assertSame('application/json', $client->lastRequest->getHeader('accept'));
        foreach (['postJson' => 'POST', 'putJson' => 'PUT'] as $shortcut => $method) {
            self::assertSame(['ok' => true], $client->$shortcut('http://127.0.0.1/', ['value' => 5]));
            self::assertSame($method, $client->lastRequest->getMethod());
            self::assertSame('application/json', $client->lastRequest->getHeader('accept'));
            self::assertSame('application/json', $client->lastRequest->getHeader('content-type'));
            self::assertSame(['value' => 5], json_decode($client->lastRequest->getBody(), true));
        }
    }

    public function testJsonShortcutsReturnFalseWhenExecutionFails(): void
    {
        $client = new RecordingClient();
        $client->available = false;
        foreach (['getJson', 'postJson', 'putJson'] as $shortcut) {
            self::assertFalse($client->$shortcut('http://127.0.0.1/'));
        }
    }

    public function testExecRejectsEmptyOrNonRequestInput(): void
    {
        $client = new Client();
        self::assertFalse($client->exec(null));
        self::assertFalse($client->exec([]));
        self::assertFalse($client->exec(['ignored']));
    }

    public function testExecReturnsInvalidUrlErrorsAndPreservesBatchKeys(): void
    {
        $client = new Client();
        $client->setTimeout(null);
        $response = $client->exec(new Request(''));
        self::assertSame('INVALID_URL', $response->getErrorInfo()['code']);
        self::assertSame('request', $response->getErrorInfo()['phase']);
        self::assertTrue($response->hasError());
        self::assertSame('Invalid HTTP URL', $response->error);
        $responses = $client->exec(['one' => new Request('ftp://127.0.0.1/'), 'ignored' => 1, 'two' => new Request('')]);
        self::assertSame(['one', 'two'], array_keys($responses));
        foreach ($responses as $response) {
            self::assertSame('Invalid HTTP URL', $response->error);
        }
    }

    public function testCookiePersistenceRoundTripAndSessionExclusion(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'httpclient-cookie-');
        self::assertIsString($path);
        unlink($path);
        try {
            $client = new Client();
            $client->setCookiePath($path);
            $client->setCookie('session', 'temporary');
            $client->setRawCookie('sid', 'saved', time() + 3600, 'example.test', '/app', true, true);
            unset($client);
            self::assertFileExists($path);
            $jar = json_decode(file_get_contents($path), true);
            self::assertSame('saved', $jar['example.test']['/app']['sid']['value']);
            self::assertTrue($jar['example.test']['/app']['sid']['secure']);
            self::assertArrayNotHasKey('-', $jar);
            clearstatcache(true, $path);
            self::assertSame(0600, fileperms($path) & 0777);
            $restored = new Client();
            $restored->setCookiePath($path);
            self::assertSame('sid=saved', $restored->fetchCookieToSend('example.test', '/app', true)['sid']);
            self::assertSame([], $restored->fetchCookieToSend('example.test', '/app', false));
            self::assertNull($restored->getCookie('session'));
            unset($restored);
        } finally {
            @unlink($path . '.lock');
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testLegacyCookieJarIsLoadedWithConservativeScope(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'httpclient-legacy-');
        self::assertIsString($path);
        try {
            file_put_contents($path, serialize(['example.test' => ['/' => [
                'sid' => ['value' => 'legacy', 'expires' => time() + 3600],
            ]]]));
            $client = new Client();
            $client->setCookiePath($path);
            self::assertSame(['sid' => 'sid=legacy'], $client->fetchCookieToSend('example.test', '/', true));
            self::assertSame([], $client->fetchCookieToSend('example.test', '/', false));
            self::assertSame([], $client->fetchCookieToSend('sub.example.test', '/', true));
            unset($client);
            self::assertIsArray(json_decode(file_get_contents($path), true));
        } finally {
            @unlink($path . '.lock');
            unlink($path);
        }
    }
    public function testZeroAndNegativeTimeoutsAbortWithoutWaitingForResponse(): void
    {
        foreach ([0, -10] as $seconds) {
            $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
            self::assertIsResource($server, $error);
            try {
                $client = new Client();
                $client->setTimeout($seconds);
                $response = $client->get('http://' . stream_socket_get_name($server, false));
                self::assertTrue($response->hasError());
                self::assertSame('Timeout', $response->error);
            } finally {
                fclose($server);
            }
        }
    }

    public function testInvalidCookieFileContentsDoNotPopulateJar(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'httpclient-invalid-cookie-');
        self::assertIsString($path);
        try {
            file_put_contents($path, '{"example.test":{"/":{"sid":{"value":[]}}}}');
            $client = new Client();
            $client->setCookiePath($path);
            self::assertSame([], $client->fetchCookieToSend('example.test', '/'));
            unset($client);
        } finally {
            @unlink($path . '.lock');
            unlink($path);
        }
    }

    public function testQueryParametersPrecedeFragments(): void
    {
        $c = new RecordingClient();
        $base = 'http://127.0.0.1/search';
        $c->mget(['one' => $base . '#tab?', 'two' => $base . '?a=1#tab'], ['q' => '#']);
        self::assertSame($base . '?q=%23#tab?', $c->lastRequest['one']->getRawUrl());
        self::assertSame('a=1&q=%23', $c->lastRequest['two']->getUrlParam('query'));
    }

    public function testStaleCookieSnapshotsMergeIndependentWritesAndKeepDeletions(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'shared-jar-');
        try {
            $expiry = time() + 600;
            $seed = new Client();
            $seed->setCookiePath($path);
            $seed->setRawCookie('old', 'remove', $expiry);
            unset($seed);
            $first = new Client();
            $second = new Client();
            $first->setCookiePath($path);
            $second->setCookiePath($path);
            $first->setCookie('old', null);
            $first->setRawCookie('one', '1', $expiry);
            $second->setRawCookie('two', '2', $expiry);
            unset($first);
            unset($second);
            $saved = new Client();
            $saved->setCookiePath($path);
            self::assertNull($saved->getCookie('old'));
            self::assertSame('1', $saved->getCookie('one'));
            self::assertSame('2', $saved->getCookie('two'));
            unset($saved);
        } finally {
            @unlink($path . '.lock');
            unlink($path);
        }
    }
}
