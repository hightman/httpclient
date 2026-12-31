<?php

namespace hightman\http\tests;

use hightman\http\Response;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    public function testResponseDefaultsAndOriginalUrl(): void
    {
        $response = new Response('http://127.0.0.1/');
        self::assertSame('http://127.0.0.1/', $response->url);
        self::assertSame(400, $response->status);
        self::assertSame('Bad Request', $response->statusText);
        self::assertSame('', $response->body);
        self::assertSame(0, $response->numRedirected);
        self::assertFalse($response->hasError());
    }

    public function testStringConversionReturnsExactBody(): void
    {
        $response = new Response('http://127.0.0.1/');
        $response->body = "binary\x00body";
        self::assertSame($response->body, (string) $response);
    }

    public function testHttpFailureIsDistinctFromClientError(): void
    {
        $response = new Response('http://127.0.0.1/');
        $response->status = 503;
        self::assertFalse($response->hasError());
        $response->error = 'Timeout';
        self::assertTrue($response->hasError());
    }

    public function testResetClearsResponseDataButRetainsOriginalUrlAndRedirectCount(): void
    {
        $response = new Response('http://127.0.0.1/');
        $response->status = 200;
        $response->statusText = 'OK';
        $response->body = 'old body';
        $response->error = 'error';
        $response->timeCost = 1.2;
        $response->numRedirected = 2;
        $response->setHeader('x-test', 'one');
        $response->setCookie('session', 'old');
        $response->reset();
        self::assertSame(400, $response->status);
        self::assertSame('Bad Request', $response->statusText);
        self::assertSame('', $response->body);
        self::assertNull($response->error);
        self::assertSame(0, $response->timeCost);
        self::assertSame([], $response->getHeader());
        self::assertNull($response->getCookie('session'));
        self::assertSame('http://127.0.0.1/', $response->url);
        self::assertSame(2, $response->numRedirected);
    }

    public function testCallbackRedirectSetsLocationWithoutChangingRedirectCount(): void
    {
        $response = new Response('http://127.0.0.1/');
        $response->status = 200;
        $response->redirect('/new');
        self::assertSame(302, $response->status);
        self::assertSame('/new', $response->getHeader('location'));
        self::assertSame(0, $response->numRedirected);
    }

    public function testServerRedirectIsNotOverridden(): void
    {
        foreach ([301, 302, 303, 307, 308] as $status) {
            $response = new Response('http://127.0.0.1/');
            $response->status = $status;
            $response->setHeader('Location', '/upstream');
            $response->redirect('/callback');
            self::assertSame($status, $response->status);
            self::assertSame('/upstream', $response->getHeader('location'));
        }
    }

    public function testJsonAndStructuredSyntaxSuffix(): void
    {
        $response = new Response('http://127.0.0.1/');
        $response->body = '{"id":1,"ok":false}';
        foreach (['application/json', 'application/json; charset=UTF-8', 'Application/Problem+Json'] as $type) {
            $response->setHeader('Content-Type', $type);
            self::assertSame(['id' => 1, 'ok' => false], $response->getJson(), $type);
        }
    }

    public function testJsonNonJsonAndMalformedBodies(): void
    {
        $response = new Response('http://127.0.0.1/');
        $response->body = '{"id":1}';
        self::assertFalse($response->getJson());
        $response->setHeader('content-type', 'text/plain');
        self::assertFalse($response->getJson());
        $response->setHeader('content-type', 'application/json');
        $response->body = '{invalid';
        self::assertNull($response->getJson());
        $response->body = 'false';
        self::assertFalse($response->getJson());
        $response->body = '0';
        self::assertSame(0, $response->getJson());
    }

    public function testStrictJsonKeepsScalarsAndRejectsInvalidInput(): void
    {
        $r = new Response('http://127.0.0.1/');
        $r->setHeader('content-type', 'application/problem+json');
        foreach ([false, null, 0] as $value) {
            $r->body = json_encode($value);
            self::assertSame($value, $r->decodeJsonOrFail());
        }
        $r->body = '{';
        self::assertNull($r->getJson());
        try {
            $r->decodeJsonOrFail();
            self::fail('Invalid JSON accepted');
        } catch (\UnexpectedValueException $e) {
            self::assertSame(JSON_ERROR_SYNTAX, $e->getCode());
        }
        $r->clearHeader();
        $this->expectException(\UnexpectedValueException::class);
        $r->decodeJsonOrFail();
    }
}
