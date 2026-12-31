<?php

namespace hightman\http\tests;

use hightman\http\Client;
use hightman\http\Connection;
use hightman\http\Request;
use hightman\http\Response;
use PHPUnit\Framework\TestCase;

final class ClientIntegrationTest extends TestCase
{
    private $server;
    private $pipes = [];
    private $url;
    private $oldBurst;
    private $oldIdleLimit;

    protected function setUp(): void
    {
        $this->oldBurst = Client::$maxBurst;
        $this->oldIdleLimit = Client::$maxIdleConnections;
        Client::$maxIdleConnections = 0;
        Connection::useProxy(null);
        $this->server = proc_open(
            // Keep the configured php.ini: on PHP 7.4 JSON can be a shared
            // extension and disabling configuration prevents the fixture from encoding replies.
            [PHP_BINARY, __DIR__ . '/../fixtures/http-echo-server.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->pipes
        );
        self::assertIsResource($this->server);
        $read = [$this->pipes[1]];
        $write = $except = null;
        self::assertSame(1, stream_select($read, $write, $except, 5), 'Fixture did not announce a listening address');
        $address = trim(fgets($this->pipes[1]));
        self::assertMatchesRegularExpression('/^127\.0\.0\.1:[0-9]+$/D', $address);
        $this->url = 'http://' . $address;
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            foreach ($this->pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($this->server);
        }
        Client::$maxBurst = $this->oldBurst;
        Client::$maxIdleConnections = $this->oldIdleLimit;
        Connection::useProxy(null);
    }

    private function client(): Client
    {
        $client = new Client();
        $client->setTimeout(2);
        return $client;
    }

    public function testRealSingleRequestMethodsAndJsonHelpers(): void
    {
        $client = $this->client();
        $client->setHeader('x-client', 'default');
        $response = $client->get($this->url . '/get', ['q' => 'a b']);
        self::assertFalse($response->hasError(), (string) $response->error);
        self::assertSame(200, $response->status);
        self::assertSame('GET', $response->getJson()['method']);
        self::assertSame('/get?q=a+b', $response->getJson()['target']);
        self::assertSame('default', $response->getJson()['headers']['x-client']);
        self::assertGreaterThanOrEqual(0, $response->timeCost);

        $response = $client->head($this->url . '/head');
        self::assertSame(200, $response->status);
        self::assertSame('', $response->body);
        self::assertGreaterThan(0, (int) $response->getHeader('content-length'));

        self::assertSame('DELETE', $client->delete($this->url . '/delete')->getJson()['method']);
        $posted = $client->post($this->url . '/post', ['a' => 'one space'])->getJson();
        self::assertSame('POST', $posted['method']);
        self::assertSame('a=one%20space', $posted['body']);
        self::assertSame('application/x-www-form-urlencoded', $posted['headers']['content-type']);
        $put = $client->put($this->url . '/put', 'raw')->getJson();
        self::assertSame('PUT', $put['method']);
        self::assertSame('raw', $put['body']);

        $data = $client->getJson($this->url . '/json');
        self::assertSame('application/json', $data['headers']['accept']);
        foreach (['postJson' => 'POST', 'putJson' => 'PUT'] as $shortcut => $method) {
            $data = $client->$shortcut($this->url . '/json', ['id' => 5]);
            self::assertSame($method, $data['method']);
            self::assertSame('application/json', $data['headers']['content-type']);
            self::assertSame(['id' => 5], json_decode($data['body'], true));
        }
    }

    public function testRealBatchPreservesKeysAndProcessesQueuedRequests(): void
    {
        Client::$maxBurst = 1;
        $client = $this->client();
        $keys = [];
        $client->setParser(function (Response $res, Request $req, $key) use (&$keys) {
            $keys[] = $key;
        });
        $patch = new Request($this->url . '/patch', 'PATCH');
        $patch->setBody('patch body');
        $responses = $client->exec([
            'first' => new Request($this->url . '/first'),
            5 => $patch,
            'last' => new Request($this->url . '/last', 'DELETE'),
        ]);
        self::assertSame(['first', 5, 'last'], array_keys($responses));
        foreach ($responses as $response) {
            self::assertFalse($response->hasError(), (string) $response->error);
        }
        self::assertSame(['first', 5, 'last'], $keys);
        self::assertSame('GET', $responses['first']->getJson()['method']);
        self::assertSame('PATCH', $responses[5]->getJson()['method']);
        self::assertSame('patch body', $responses[5]->getJson()['body']);
        self::assertSame('DELETE', $responses['last']->getJson()['method']);
    }

    public function testCookieRoundTripAndRedirectThroughPublicMethods(): void
    {
        $client = $this->client();
        $initial = $client->get($this->url . '/set-cookie');
        self::assertFalse($initial->hasError(), (string) $initial->error);
        self::assertSame('one', $initial->getCookie('fixture'));
        $response = $client->get($this->url . '/redirect');
        self::assertSame(200, $response->status);
        self::assertSame(1, $response->numRedirected);
        self::assertSame('/destination', $response->getJson()['target']);
        self::assertSame('fixture=one', $response->getJson()['headers']['cookie']);
    }

    public function testCallbackExceptionPropagatesAndClientCanBeUsedAgain(): void
    {
        $client = $this->client();
        $client->setParser(function () {
            throw new \RuntimeException('callback failure');
        });
        try {
            $client->mget([$this->url . '/first', $this->url . '/second']);
            self::fail('Expected callback exception');
        } catch (\RuntimeException $exception) {
            self::assertSame('callback failure', $exception->getMessage());
        }
        $client->setParser(null);
        $response = $client->get($this->url . '/next');
        self::assertFalse($response->hasError(), (string) $response->error);
        self::assertSame(200, $response->status);
    }

    public function testRedirectLeavesOriginalPostReusable(): void
    {
        $client = $this->client();
        $request = new Request($this->url . '/redirect', 'POST');
        $request->setBody('original');
        $response = $client->exec($request);
        self::assertSame('GET', $response->getJson()['method']);
        self::assertSame($this->url . '/destination', $response->getEffectiveUrl());
        self::assertSame($this->url . '/redirect', $response->url);
        self::assertNull($response->getErrorInfo());
        self::assertSame($this->url . '/redirect', $request->getUrl());
        self::assertSame('POST', $request->getMethod());
        self::assertSame('original', $request->getBody());
        self::assertSame(1, $client->exec($request)->numRedirected);
    }
}
