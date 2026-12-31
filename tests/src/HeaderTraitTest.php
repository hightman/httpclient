<?php

namespace hightman\http\tests;

use hightman\http\Client;
use hightman\http\Request;
use hightman\http\Response;
use PHPUnit\Framework\TestCase;

final class HeaderTraitTest extends TestCase
{
    public function testHeadersAreCaseInsensitiveAndReplaceable(): void
    {
        $request = new Request();
        $request->setHeader('X-Test', 'one');
        self::assertSame('one', $request->getHeader('x-test'));
        self::assertTrue($request->hasHeader('X-TEST'));
        $request->setHeader('x-test', 'two');
        self::assertSame(['x-test' => 'two'], $request->getHeader());
        $request->setHeader('X-Test', null);
        self::assertFalse($request->hasHeader('x-test'));
        self::assertNull($request->getHeader('x-test'));
    }

    public function testHeaderArrayAndRepeatedValues(): void
    {
        $response = new Response('http://127.0.0.1/');
        $response->setHeader(['X-A' => 'one', 'X-B' => 'two']);
        $response->addHeader('X-A', 'three');
        $response->addHeader(['x-a' => 'four', 'X-C' => 'five']);
        $response->addHeader('X-Nothing', null);
        self::assertSame(['one', 'three', 'four'], $response->getHeader('x-a'));
        self::assertSame('two', $response->getHeader('x-b'));
        self::assertSame('five', $response->getHeader('x-c'));
        self::assertFalse($response->hasHeader('x-nothing'));
        $response->clearHeader();
        self::assertSame([], $response->getHeader());
    }

    public function testExplicitCaseSensitiveHeaderAccess(): void
    {
        $request = new Request();
        $request->setHeader('X-Exact', 'one', false);
        $request->addHeader('X-Exact', 'two', false);
        self::assertSame(['one', 'two'], $request->getHeader('X-Exact', false));
        self::assertTrue($request->hasHeader('X-Exact', false));
        self::assertNull($request->getHeader('X-Exact'));
    }

    public function testCookieEncodingRawValueAndDeletion(): void
    {
        $client = new Client();
        $client->setCookie('search', 'a b&%');
        $client->setRawCookie('raw', 'a%20b');
        self::assertSame('a b&%', $client->getCookie('search'));
        self::assertSame('a b', $client->getCookie('raw'));
        self::assertSame('search=a%20b%26%25', $client->fetchCookieToSend('example.test', '/')['search']);
        self::assertSame('raw=a%20b', $client->fetchCookieToSend('example.test', '/')['raw']);
        $client->setCookie('empty', '');
        self::assertSame('', $client->getCookie('empty'));
        $client->setCookie('empty', null);
        $client->setRawCookie('raw', null);
        self::assertNull($client->getCookie('empty'));
        self::assertNull($client->getCookie('raw'));
    }

    public function testCookieRecordsAndClearScope(): void
    {
        $client = new Client();
        $client->setCookie('global', 'one');
        $client->setRawCookie('root', 'two', null, 'example.test', '/');
        $client->setRawCookie('path', 'three', null, 'example.test', '/a');
        self::assertSame('one', $client->getCookie(null)['global']['value']);
        self::assertSame('two', $client->getCookie(null, 'example.test')['root']['value']);
        $client->clearCookie('example.test', '/a');
        self::assertNull($client->getCookie('path', 'example.test'));
        self::assertSame('two', $client->getCookie('root', 'example.test'));
        $client->clearCookie('example.test');
        self::assertNull($client->getCookie('root', 'example.test'));
        self::assertSame('one', $client->getCookie('global'));
        $client->clearCookie(null);
        self::assertSame([], $client->getCookie(null));
    }

    public function testExpiredCookieIsRemoved(): void
    {
        $client = new Client();
        $client->setRawCookie('sid', 'live', time() + 3600, 'example.test');
        self::assertSame('live', $client->getCookie('sid', 'example.test'));
        $client->setRawCookie('sid', 'deleted', time() - 3600, 'example.test');
        self::assertNull($client->getCookie('sid', 'example.test'));
        self::assertSame([], $client->fetchCookieToSend('example.test', '/'));
    }

    public function testDomainAndHostOnlyCookieScopes(): void
    {
        $client = new Client();
        $client->setRawCookie('domain', 'one', null, '.EXAMPLE.test');
        $client->setRawCookie('host', 'two', null, 'www.example.test', '/', false, true);
        self::assertSame(['host' => 'host=two', 'domain' => 'domain=one'], $client->fetchCookieToSend('www.example.test', '/'));
        self::assertSame(['domain' => 'domain=one'], $client->fetchCookieToSend('sub.www.example.test', '/'));
        self::assertSame([], $client->fetchCookieToSend('notexample.test', '/'));
    }

    public function testCookiePathBoundaryAndSpecificity(): void
    {
        $client = new Client();
        $client->setRawCookie('sid', 'root', null, 'example.test', '/');
        $client->setRawCookie('sid', 'specific', null, 'example.test', '/app');
        self::assertSame('sid=specific', $client->fetchCookieToSend('example.test', '/app')['sid']);
        self::assertSame('sid=specific', $client->fetchCookieToSend('example.test', '/app/next')['sid']);
        self::assertSame('sid=root', $client->fetchCookieToSend('example.test', '/apple')['sid']);
    }

    public function testWhenPathsTieMoreSpecificDomainWins(): void
    {
        $client = new Client();
        $client->setRawCookie('sid', 'parent', null, 'example.test');
        $client->setRawCookie('sid', 'sub', null, 'api.example.test');
        self::assertSame('sid=sub', $client->fetchCookieToSend('api.example.test', '/')['sid']);
    }

    public function testSecureCookieRequiresHttpsAndGlobalCookiesCanBeExcluded(): void
    {
        $client = new Client();
        $client->setCookie('manual', 'one');
        $client->setRawCookie('sid', 'two', null, 'example.test', '/', true, true);
        self::assertSame(['manual' => 'manual=one'], $client->fetchCookieToSend('example.test', '/', false));
        self::assertSame(['sid' => 'sid=two'], $client->fetchCookieToSend('example.test', '/', true, false));
    }

    public function testSecureCookieOverlapRequiresSameNameAndMatchingDomainPath(): void
    {
        $client = new Client();
        $client->setRawCookie('sid', 'one', time() + 3600, 'api.example.test', '/app', true);
        self::assertTrue($client->hasSecureCookieOverlap('sid', 'example.test', '/app/child'));
        self::assertTrue($client->hasSecureCookieOverlap('sid', 'v2.api.example.test', '/app'));
        self::assertFalse($client->hasSecureCookieOverlap('sid', 'api.example.test', '/'));
        self::assertFalse($client->hasSecureCookieOverlap('sid', 'other.example.test', '/app'));
        self::assertFalse($client->hasSecureCookieOverlap('other', 'api.example.test', '/app'));
        $client->setRawCookie('sid', 'one', time() - 3600, 'api.example.test', '/app', true);
        self::assertFalse($client->hasSecureCookieOverlap('sid', 'api.example.test', '/app'));
    }

    public function testApplyCookieOverlaysRequestSpecificCookiesAndRebuildsHeader(): void
    {
        $client = new Client();
        $client->setCookie('sid', 'global');
        $client->setRawCookie('tls', 'secure', null, 'example.test', '/', true, true);
        $request = new Request('https://example.test/');
        $request->setHeader('x-server-ip', '127.0.0.1');
        $request->getUrlParams();
        $request->setCookie('sid', 'request');
        $request->setHeader('cookie', 'old=value');
        $client->applyCookie($request);
        $header = implode('; ', (array) $request->getHeader('cookie'));
        self::assertStringContainsString('sid=request', $header);
        self::assertStringContainsString('tls=secure', $header);
        self::assertStringNotContainsString('sid=global', $header);
        self::assertStringNotContainsString('old=value', $header);
        $client->applyCookie($request, false);
        $header = implode('; ', (array) $request->getHeader('cookie'));
        self::assertSame('tls=secure', $header);
    }
    public function testCookieMatchingUsesUrlHostInsteadOfCustomHostHeader(): void
    {
        $client = new Client();
        $client->setRawCookie('actual', 'one', null, 'example.test', '/', false, true);
        $client->setRawCookie('other', 'two', null, 'attacker.test', '/', false, true);
        $request = new Request('http://example.test/');
        $request->setHeader(['host' => 'attacker.test', 'x-server-ip' => '127.0.0.1']);
        $request->getUrlParams();
        $client->applyCookie($request);
        self::assertSame('actual=one', $request->getHeader('cookie'));
    }

    public function testClientCookieStoresAreIndependent(): void
    {
        $first = new Client();
        $second = new Client();
        $first->setCookie('session', 'one');
        self::assertNull($second->getCookie('session'));
        $second->setCookie('session', 'two');
        self::assertSame('one', $first->getCookie('session'));
        self::assertSame('two', $second->getCookie('session'));
    }

    public function testNumericCookieNamesAndCaseSensitiveBulkHeaders(): void
    {
        $c = new Client();
        foreach (['0', '123', '001'] as $name) {
            $c->setCookie($name, 'value');
            self::assertSame('value', $c->getCookie($name));
        }
        $c->setHeader(['Case' => 'a'], null, false);
        $c->addHeader(['Case' => 'b'], null, false);
        self::assertSame(['a', 'b'], $c->getHeader('Case', false));
    }

    public function testLegacyCookieOverridesCanForwardAllScopeArguments(): void
    {
        $c = new class extends Client {
            public function setRawCookie($key, $value, $expires = null, $domain = '-', $path = '/')
            {
                parent::setRawCookie(...func_get_args());
            }
            public function applyCookie($req)
            {
                parent::applyCookie(...func_get_args());
            }
            public function fetchCookieToSend($host, $path)
            {
                return parent::fetchCookieToSend(...func_get_args());
            }
        };
        $c->setRawCookie('a', '1', null, 'example.test', '/', true, true);
        $c->setCookie('manual', '2');
        $r = new Request('https://example.test/');
        $r->setHeader('x-server-ip', '127.0.0.1');
        $c->applyCookie($r, false);
        self::assertSame('a=1', $r->getHeader('cookie'));
        self::assertSame([], $c->fetchCookieToSend('example.test', '/', false, false));
        self::assertSame([], $c->fetchCookieToSend('sub.example.test', '/', true, false));
    }
}
