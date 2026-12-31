<?php

namespace hightman\http\tests;

use hightman\http\Client;
use hightman\http\Processor;
use hightman\http\Request;
use hightman\http\Response;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../SocketReads.php';

/** Scripted transport for deterministic HTTP parsing tests. */
final class ScriptedConnection
{
    public $proxyState = 0;
    public $lines = [];
    public $chunks = [];
    public $closeCalls = [];
    public $writeResult = 1;
    public $proxyReadResult = true;
    public $writeCalls = 0;
    public $proxyReadCalls = 0;

    public function getLine()
    {
        return array_shift($this->lines);
    }

    public function read($size = 8192)
    {
        if (!$this->chunks) {
            return null;
        }
        $chunk = array_shift($this->chunks);
        if (is_string($chunk) && strlen($chunk) > $size) {
            array_unshift($this->chunks, substr($chunk, $size));
            return substr($chunk, 0, $size);
        }
        return $chunk;
    }

    public function close($realClose = false)
    {
        $this->closeCalls[] = $realClose;
    }

    public function write()
    {
        ++$this->writeCalls;
        return $this->writeResult;
    }

    public function proxyRead()
    {
        ++$this->proxyReadCalls;
        return $this->proxyReadResult;
    }
}

final class ProcessorTest extends TestCase
{
    use SocketReads;

    private function fixture(array $lines = [], array $chunks = [], $method = 'GET', $url = 'http://127.0.0.1/', $client = null): array
    {
        $client = $client ?: new Client();
        $request = new Request($url, $method);
        $request->setHeader('x-server-ip', '127.0.0.1');
        $request->getUrlParams();
        $processor = new Processor($client, $request, 'batch-key');
        $connection = new ScriptedConnection();
        $connection->lines = $lines;
        $connection->chunks = $chunks;
        $processor->conn = $connection;
        return [$processor, $connection, $client];
    }

    public function testConstructorAndExistingConnection(): void
    {
        [$processor, $connection, $client] = $this->fixture();
        self::assertSame('batch-key', $processor->key);
        self::assertSame($client, $processor->cli);
        self::assertInstanceOf(Response::class, $processor->res);
        self::assertSame('http://127.0.0.1/', $processor->res->url);
        self::assertFalse($processor->finished);
        self::assertGreaterThan(0, $processor->lastActivity);
        self::assertSame($connection, $processor->getConn());
    }

    public function testDestructorClosesOutstandingConnection(): void
    {
        [$processor, $connection] = $this->fixture();
        unset($processor);
        self::assertSame([true], $connection->closeCalls);
    }

    public function testGetConnHandlesInvalidUrlWithoutOpeningTransport(): void
    {
        $processor = new Processor(new Client(), new Request(''));
        self::assertNull($processor->getConn());
        self::assertTrue($processor->finished);
        self::assertSame('Invalid HTTP URL', $processor->res->error);
    }

    public function testSendDelegatesToTransportAndHandlesFailure(): void
    {
        [$processor, $connection] = $this->fixture();
        $processor->send();
        self::assertSame(1, $connection->writeCalls);
        self::assertFalse($processor->finished);
        $connection->writeResult = false;
        $processor->send();
        self::assertTrue($processor->finished);
        self::assertTrue($processor->res->hasError());
        self::assertSame([true], $connection->closeCalls);
    }

    public function testRecvDelegatesToProxyUntilHandshakeFinishes(): void
    {
        [$processor, $connection] = $this->fixture();
        $connection->proxyState = 2;
        $processor->recv();
        self::assertSame(1, $connection->proxyReadCalls);
        self::assertFalse($processor->finished);
        $connection->proxyReadResult = false;
        $processor->recv();
        self::assertTrue($processor->finished);
        self::assertTrue($processor->res->hasError());
        self::assertSame([true], $connection->closeCalls);
    }

    public function testFixedLengthBodyCanArriveInMultipleReads(): void
    {
        [$processor, $connection] = $this->fixture(
            ['HTTP/1.1 200 OK', 'Content-Length: 4', 'X-Test: first', 'X-Test: second', ''],
            ['ab', null, 'cd']
        );
        $processor->recv();
        self::assertSame('ab', $processor->res->body);
        self::assertFalse($processor->finished);
        $processor->recv();
        self::assertFalse($processor->finished);
        $processor->recv();
        self::assertTrue($processor->finished);
        self::assertSame('abcd', $processor->res->body);
        self::assertSame(['first', 'second'], $processor->res->getHeader('x-test'));
        self::assertSame([false], $connection->closeCalls);
    }

    public function testHeadAndBodylessResponsesDoNotReadBody(): void
    {
        foreach ([['HEAD', 200], ['GET', 204], ['GET', 304]] as [$method, $status]) {
            [$processor, $connection] = $this->fixture(
                ['HTTP/1.1 ' . $status, 'Content-Length: 4', ''], ['data'], $method
            );
            $processor->recv();
            self::assertTrue($processor->finished);
            self::assertSame('', $processor->res->body);
            self::assertSame(['data'], $connection->chunks);
        }
    }

    public function testInformationalResponseHeadersAreDiscarded(): void
    {
        [$processor] = $this->fixture([
            'HTTP/1.1 103 Early Hints', 'Link: /preload', '',
            'HTTP/1.1 200 OK', 'Content-Length: 0', ''
        ]);
        $processor->recv();
        self::assertTrue($processor->finished);
        self::assertSame(200, $processor->res->status);
        self::assertNull($processor->res->getHeader('link'));
    }

    public function testChunkedResponseCollectsTrailersButNotFramingHeaders(): void
    {
        [$processor] = $this->fixture(
            ['HTTP/1.1 200 OK', 'Transfer-Encoding: chunked', '', '3;ext=1', '', '2', '', '0',
                'X-Checksum: yes', 'Content-Length: 999', 'Set-Cookie: ignored=1', ''],
            ['abc', 'de']
        );
        $processor->recv();
        self::assertTrue($processor->finished);
        self::assertSame('abcde', $processor->res->body);
        self::assertSame('yes', $processor->res->getHeader('x-checksum'));
        self::assertNull($processor->res->getHeader('content-length'));
        self::assertNull($processor->res->getCookie('ignored'));
    }

    public function testMalformedStatusHeaderAndLengthProduceErrors(): void
    {
        $cases = [
            [['invalid status', ''], 'Invalid HTTP status line'],
            [['HTTP/1.1 200 OK', 'malformed', ''], 'Malformed HTTP header'],
            [['HTTP/1.1 200 OK', 'Content-Length: no', ''], 'Invalid Content-Length'],
            [['HTTP/1.1 200 OK', 'Content-Length: 1', 'Content-Length: 2', ''], 'Invalid Content-Length'],
            [['HTTP/1.1 200 OK', 'Content-Length: 1', 'Transfer-Encoding: chunked', ''], 'Unsupported or ambiguous response framing'],
        ];
        foreach ($cases as [$lines, $error]) {
            [$processor, $connection] = $this->fixture($lines);
            $processor->recv();
            self::assertTrue($processor->finished);
            self::assertSame($error, $processor->res->error);
            self::assertSame([true], $connection->closeCalls);
        }
    }

    public function testChunkErrorsAndMissingTerminatorAreRejected(): void
    {
        foreach ([['not-hex', 'Invalid chunk size'], ['1', 'Missing chunk terminator']] as [$size, $error]) {
            [$processor, $connection] = $this->fixture(
                ['HTTP/1.1 200 OK', 'Transfer-Encoding: chunked', '', $size, 'not-empty'],
                ['x']
            );
            $processor->recv();
            self::assertSame($error, $processor->res->error);
            self::assertSame([true], $connection->closeCalls);
        }
    }

    public function testUnknownLengthResponseEndsOnConnectionClose(): void
    {
        [$processor, $connection] = $this->fixture(['HTTP/1.1 200 OK', ''], ['part', false]);
        $processor->recv();
        self::assertFalse($processor->finished);
        $processor->recv();
        self::assertTrue($processor->finished);
        self::assertSame('part', $processor->res->body);
        self::assertSame([true], $connection->closeCalls);
    }

    public function testGzipSuccessAndCorruption(): void
    {
        foreach ([gzencode('decoded'), 'invalid gzip'] as $body) {
            [$processor, $connection] = $this->fixture(
                ['HTTP/1.1 200 OK', 'Content-Encoding: gzip', 'Content-Length: ' . strlen($body), ''],
                [$body]
            );
            $processor->recv();
            self::assertTrue($processor->finished);
            if ($body === 'invalid gzip') {
                self::assertSame('Invalid gzip response', $processor->res->error);
                self::assertSame([true], $connection->closeCalls);
            } else {
                self::assertSame('decoded', $processor->res->body);
                self::assertFalse($processor->res->hasError());
            }
        }
    }

    public function testCookiePrefixesAndDomainValidation(): void
    {
        [$processor, , $client] = $this->fixture([
            'HTTP/1.1 200 OK',
            'Set-Cookie: __Host-valid=1; Secure; Path=/',
            'Set-Cookie: __Host-invalid=1; Secure; Domain=example.test; Path=/',
            'Set-Cookie: __Secure-invalid=1; Path=/',
            'Set-Cookie: foreign=1; Domain=other.test',
            'Content-Length: 0', ''
        ], [], 'GET', 'https://example.test/app/page');
        $processor->recv();
        $cookies = $client->fetchCookieToSend('example.test', '/', true);
        self::assertSame(['__Host-valid' => '__Host-valid=1'], $cookies);
    }

    public function testFinishCallsParserAfterReleasingConnection(): void
    {
        $seen = [];
        $client = new Client(function ($response, $request, $key) use (&$seen) {
            $seen[] = [$response, $request, $key];
        });
        [$processor, $connection] = $this->fixture([], [], 'GET', 'http://127.0.0.1/', $client);
        $response = $processor->res;
        $request = $processor->req;
        $processor->finish('TIMEOUT');
        self::assertTrue($processor->finished);
        self::assertSame('Timeout', $response->error);
        self::assertGreaterThanOrEqual(0, $response->timeCost);
        self::assertSame([true], $connection->closeCalls);
        self::assertNull($processor->conn);
        self::assertSame([[$response, $request, 'batch-key']], $seen);
    }

    public function testNormalRedirectResolvesDirectoryAndUpdatesMethod(): void
    {
        [$processor, $connection] = $this->fixture(
            ['HTTP/1.1 302 Found', 'Location: ../next', 'Content-Length: 0', ''],
            [], 'POST', 'http://127.0.0.1/app/sub/item'
        );
        $processor->req->setBody('old');
        $processor->recv();
        self::assertSame([false], $connection->closeCalls);
        self::assertFalse($processor->finished);
        self::assertSame(1, $processor->res->numRedirected);
        self::assertSame('http://127.0.0.1/app/next', $processor->req->getUrl());
        self::assertSame('GET', $processor->req->getMethod());
        self::assertSame('', $processor->req->getBody());
    }

    public function testTimeoutOrMalformedRedirectDoesNotResetError(): void
    {
        [$processor] = $this->fixture(
            ['HTTP/1.1 302 Found', 'Location: /next', 'Content-Length: 1', ''], [null]
        );
        $processor->recv();
        $processor->finish('TIMEOUT');
        self::assertTrue($processor->finished);
        self::assertSame('Timeout', $processor->res->error);
        self::assertSame(0, $processor->res->numRedirected);
        self::assertSame(302, $processor->res->status);
        [$processor] = $this->fixture(
            ['HTTP/1.1 302 Found', 'Location: /next', 'Content-Length: 1', 'Transfer-Encoding: chunked', '']
        );
        $processor->recv();
        self::assertSame('Unsupported or ambiguous response framing', $processor->res->error);
        self::assertSame(0, $processor->res->numRedirected);
    }
    public function testConnectionCloseHeaderAndHttp10ControlSocketRetention(): void
    {
        foreach ([
            ['HTTP/1.0 200 OK', [], true],
            ['HTTP/1.0 200 OK', ['Connection: keep-alive'], false],
            ['HTTP/1.1 200 OK', ['Connection: close'], true],
        ] as [$statusLine, $headers, $realClose]) {
            [$processor, $connection] = $this->fixture(array_merge([$statusLine, 'Content-Length: 0'], $headers, ['']));
            $processor->recv();
            self::assertSame([$realClose], $connection->closeCalls);
        }
        [$processor, $connection] = $this->fixture(['HTTP/1.1 200 OK', 'Content-Length: 0', '']);
        $processor->req->setHeader('Connection', 'close');
        $processor->recv();
        self::assertSame([true], $connection->closeCalls);
    }

    public function testRedirectLimitAndUnsupportedLocations(): void
    {
        [$processor] = $this->fixture(['HTTP/1.1 302 Found', 'Location: /next', 'Content-Length: 0', '']);
        $processor->req->setMaxRedirect(0);
        $processor->recv();
        self::assertTrue($processor->finished);
        self::assertSame(302, $processor->res->status);
        self::assertSame(0, $processor->res->numRedirected);
        [$processor] = $this->fixture(['HTTP/1.1 302 Found', 'Location: ftp://example.test/file', 'Content-Length: 0', '']);
        $processor->recv();
        self::assertSame('Invalid redirect URL', $processor->res->error);
        self::assertTrue($processor->finished);
    }

    public function testRedirectPreservesMethodAndBodyFor307And308(): void
    {
        foreach ([307, 308] as $status) {
            [$processor] = $this->fixture(['HTTP/1.1 ' . $status, 'Location: /next', 'Content-Length: 0', ''], [], 'PUT');
            $processor->req->setBody('raw bytes');
            $processor->recv();
            self::assertSame('PUT', $processor->req->getMethod());
            self::assertSame('raw bytes', $processor->req->getBody());
            self::assertSame('/next', $processor->req->getUrlParam('path'));
            self::assertSame(1, $processor->res->numRedirected);
        }
    }

    public function testHttpRequestSerializationUsesHeaderPrecedenceAndExactFraming(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($server, $error);
        $processor = null;
        $peer = null;
        try {
            $endpoint = stream_socket_get_name($server, false);
            $request = new Request('http://' . $endpoint . '/path?q=1', 'PATCH');
            $request->setBody("a\x00b");
            $request->setHeader(['x-test' => 'request-value', 'x-server-ip' => '127.0.0.1']);
            $client = new Client();
            $client->setHeader('x-test', 'default-value');
            $processor = new Processor($client, $request);
            self::assertInstanceOf(\hightman\http\Connection::class, $processor->getConn());
            $peer = stream_socket_accept($server, 2);
            self::assertIsResource($peer);
            stream_set_blocking($peer, false);
            $processor->send();
            $wire = $this->readFrame($peer);
            $received = strlen(explode("\r\n\r\n", $wire, 2)[1]);
            if ($received < 3) {
                $wire .= $this->readFrame($peer, 3 - $received);
            }
            self::assertStringStartsWith("PATCH /path?q=1 HTTP/1.1\r\n", $wire);
            self::assertStringContainsString("X-Test: request-value\r\n", $wire);
            self::assertStringNotContainsString('default-value', $wire);
            self::assertStringNotContainsString('X-Server-Ip:', $wire);
            self::assertStringContainsString("Content-Length: 3\r\n", $wire);
            self::assertStringEndsWith("\r\n\r\na\x00b", $wire);
        } finally {
            unset($processor);
            if (is_resource($peer)) {
                fclose($peer);
            }
            fclose($server);
        }
    }

    public function testInvalidOutgoingHeadersMethodsAndFramingAreRejected(): void
    {
        foreach ([
            ['GET', '/path', ['x-header' => "bad\r\nInjected: 1"], 'Invalid request header'],
            ['BAD METHOD', '/path', [], 'Invalid request method or target'],
            ['GET', '/bad path', [], 'Invalid request method or target'],
            ['GET', '/path', ['transfer-encoding' => 'chunked'], 'Invalid or unsupported request framing'],
            ['GET', '/path', ['content-length' => '2'], 'Invalid or unsupported request framing'],
        ] as [$method, $path, $headers, $error]) {
            $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $message);
            self::assertIsResource($server, $message);
            try {
                $request = new Request('http://' . stream_socket_get_name($server, false) . $path, $method);
                $request->setHeader($headers);
                $processor = new Processor(new Client(), $request);
                $processor->getConn();
                self::assertTrue($processor->finished);
                self::assertSame($error, $processor->res->error);
                self::assertNull($processor->conn);
            } finally {
                unset($processor);
                fclose($server);
            }
        }
    }

    public function testResponseBudgetCoversFramingAndDecodedGzip(): void
    {
        foreach ([
            [['Content-Length: 5', ''], ['hello']],
            [['Transfer-Encoding: chunked', '', '3', '', '2'], ['abc', 'de']],
            [['Connection: close', ''], ['hello']],
        ] as [$lines, $chunks]) {
            array_unshift($lines, 'HTTP/1.1 200 OK');
            [$processor, $conn] = $this->fixture($lines, $chunks);
            $processor->req->setMaxResponseBytes(4);
            $processor->recv();
            self::assertSame('Response body exceeds byte limit', $processor->res->error);
            self::assertSame([true], $conn->closeCalls);
        }
        $body = str_repeat('a', 256);
        $gzip = gzencode($body);
        foreach ([100, 256] as $limit) {
            [$processor] = $this->fixture([
                'HTTP/1.1 200 OK', 'Content-Encoding: gzip', 'Content-Length: ' . strlen($gzip), ''
            ], [$gzip]);
            $processor->req->setMaxResponseBytes($limit);
            $processor->recv();
            self::assertSame($limit < 256, $processor->res->hasError());
            self::assertLessThanOrEqual($limit, strlen($processor->res->body));
        }
    }
}
