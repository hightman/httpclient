<?php

namespace hightman\http\tests;

use hightman\http\Request;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    public function testDefaultRequest(): void
    {
        $request = new Request();
        self::assertSame('GET', $request->getMethod());
        self::assertSame(5, $request->getMaxRedirect());
        self::assertFalse($request->disableProxy);
        self::assertNull($request->contextOptions);
        self::assertFalse($request->getUrlParams());
    }

    public function testUrlAccessorsPreserveRawAndNormalizeHtmlSeparators(): void
    {
        $url = 'http://127.0.0.1/items?a=1&amp;b=2';
        $request = new Request($url, 'head');
        self::assertSame($url, $request->getRawUrl());
        self::assertSame('http://127.0.0.1/items?a=1&b=2', $request->getUrl());
        self::assertSame($request->getUrl(), (string) $request);
        self::assertSame('HEAD', $request->getMethod());
    }

    public function testRedirectLimitAndMethodCanBeChanged(): void
    {
        $request = new Request();
        $request->setMaxRedirect(0);
        self::assertSame(0, $request->getMaxRedirect());
        $request->setMaxRedirect('3');
        self::assertSame(3, $request->getMaxRedirect());
        $request->setMethod('patch');
        self::assertSame('PATCH', $request->getMethod());
    }

    public function testParsedUrlUsesExplicitPortAndPath(): void
    {
        $request = new Request('http://EXAMPLE.test:8080/items?a=1#fragment');
        $request->setHeader('x-server-ip', '192.0.2.10');
        $params = $request->getUrlParams();
        self::assertSame('http', $params['scheme']);
        self::assertSame('example.test', $params['originHost']);
        self::assertSame('/items', $params['path']);
        self::assertSame('a=1', $params['query']);
        self::assertSame(8080, $params['port']);
        self::assertSame('192.0.2.10', $params['ip']);
        self::assertSame('tcp://192.0.2.10:8080', $params['conn']);
        self::assertSame('example.test:8080', $request->getHeader('host'));
    }

    public function testHttpsDefaultPortAndEmptyPath(): void
    {
        $request = new Request('https://example.test');
        $request->setHeader('x-server-ip', '127.0.0.1');
        self::assertSame(443, $request->getUrlParam('port'));
        self::assertSame('/', $request->getUrlParam('path'));
        self::assertSame('ssl://127.0.0.1:443', $request->getUrlParam('conn'));
        self::assertSame('example.test', $request->getHeader('host'));
        self::assertNull($request->getUrlParam('query'));
    }

    public function testIpLiteralAndIpv6Override(): void
    {
        $request = new Request('http://127.0.0.1/');
        self::assertSame('tcp://127.0.0.1:80', $request->getUrlParam('conn'));
        $request = new Request('http://example.test/');
        $request->setHeader('x-server-ip', '::1');
        self::assertSame('tcp://[::1]:80', $request->getUrlParam('conn'));
        self::assertSame('example.test', $request->getHeader('host'));
    }

    public function testCustomHostDoesNotChangeOriginOrConnection(): void
    {
        $request = new Request('http://example.test:8080/');
        $request->setHeader(['host' => 'override.test', 'x-server-ip' => '127.0.0.1']);
        self::assertSame('override.test', $request->getUrlParam('host'));
        self::assertSame('example.test', $request->getUrlParam('originHost'));
        self::assertSame('tcp://127.0.0.1:8080', $request->getUrlParam('conn'));
    }

    public function testBasicAuthenticationFromUrl(): void
    {
        $request = new Request('http://user:pass@127.0.0.1/');
        $request->getUrlParams();
        self::assertSame('Basic ' . base64_encode('user:pass'), $request->getHeader('authorization'));
    }

    public function testChangingUrlInvalidatesParsedPath(): void
    {
        $request = new Request('http://127.0.0.1/first?x=1');
        self::assertSame('/first', $request->getUrlParam('path'));
        $request->setUrl('http://127.0.0.1/second?x=2');
        self::assertSame('/second', $request->getUrlParam('path'));
        self::assertSame('x=2', $request->getUrlParam('query'));
    }

    public function testRelativeUrlInWebContext(): void
    {
        $server = $_SERVER;
        try {
            $_SERVER['HTTP_HOST'] = '127.0.0.1';
            $_SERVER['SCRIPT_NAME'] = '/app/index.php';
            $request = new Request('items');
            self::assertSame('http://127.0.0.1/app/items', $request->getUrl());
            $request->setUrl('/health');
            self::assertSame('http://127.0.0.1/health', $request->getUrl());
        } finally {
            $_SERVER = $server;
        }
    }

    public function testInvalidAndUnsupportedUrlsAreRejected(): void
    {
        $server = $_SERVER;
        unset($_SERVER['HTTP_HOST']);
        try {
            foreach (['', 'not-a-url', 'ftp://127.0.0.1/file', 'http://'] as $url) {
                $request = new Request($url);
                self::assertFalse($request->getUrlParams(), $url);
                self::assertNull($request->getUrlParam('conn'), $url);
            }
        } finally {
            $_SERVER = $server;
        }
    }

    public function testEmptyGetHasNoRequestBody(): void
    {
        $request = new Request('http://127.0.0.1/');
        self::assertSame('', $request->getBody());
        self::assertNull($request->getHeader('content-length'));
    }

    public function testRawBodiesAreByteExactForPostPutPatchAndCustomMethods(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'OPTIONS'] as $method) {
            $request = new Request('http://127.0.0.1/', $method);
            $body = "\x00hello\r\n";
            $request->setBody($body);
            self::assertSame($body, $request->getBody(), $method);
            self::assertSame(strlen($body), $request->getHeader('content-length'));
        }
    }

    public function testNullBodyRemovesLengthAndZeroIsPreserved(): void
    {
        $request = new Request('http://127.0.0.1/', 'POST');
        $request->setBody('0');
        self::assertSame('0', $request->getBody());
        self::assertSame(1, $request->getHeader('content-length'));
        $request->setBody(null);
        self::assertNull($request->getHeader('content-length'));
        self::assertSame('', $request->getBody());
        self::assertSame(0, $request->getHeader('content-length'));
    }

    public function testJsonBodyHasCorrectTypeAndLength(): void
    {
        $request = new Request('http://127.0.0.1/', 'PUT');
        $data = ['text' => '你好', 'bool' => false, 'zero' => 0];
        $request->setJsonBody($data);
        $body = $request->getBody();
        self::assertSame($data, json_decode($body, true));
        self::assertSame('application/json', $request->getHeader('content-type'));
        self::assertSame(strlen($body), $request->getHeader('content-length'));
    }

    public function testFormFieldsSwitchMethodAndEncodeNestedArrays(): void
    {
        $request = new Request('http://127.0.0.1/');
        $request->addPostField('name', 'a b&c');
        $request->addPostField('items', ['a' => ['id' => 42]]);
        $body = $request->getBody();
        parse_str($body, $fields);
        self::assertSame('POST', $request->getMethod());
        self::assertSame(['name' => 'a b&c', 'items' => ['a' => ['id' => '42']]], $fields);
        self::assertSame('application/x-www-form-urlencoded', $request->getHeader('content-type'));
        self::assertSame(strlen($body), $request->getHeader('content-length'));
    }

    public function testAddingFieldsInvalidatesCachedBody(): void
    {
        $request = new Request('http://127.0.0.1/');
        $request->addPostField('name', 'first');
        self::assertSame('name=first', $request->getBody());
        $request->addPostField('name', 'second');
        self::assertSame('name=second', $request->getBody());
    }

    public function testMultipartIncludesLocalAndVirtualFiles(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'httpclient-upload-');
        self::assertIsString($path);
        try {
            file_put_contents($path, "disk\x00bytes");
            $request = new Request('http://127.0.0.1/');
            $request->addPostField('name', 'value');
            $request->addPostFile('local', $path);
            $request->addPostFile('virtual', 'file.txt', "virtual\x00bytes");
            $body = $request->getBody();
            $type = $request->getHeader('content-type');
            self::assertMatchesRegularExpression('/^multipart\/form-data; boundary=[a-f0-9]+$/', $type);
            $boundary = substr($type, strpos($type, '=') + 1);
            self::assertStringContainsString('name="name"' . "\r\n\r\nvalue", $body);
            self::assertStringContainsString('filename="' . basename($path) . '"', $body);
            self::assertStringContainsString("disk\x00bytes", $body);
            self::assertStringContainsString('filename="file.txt"', $body);
            self::assertStringContainsString('Content-Type: text/plain', $body);
            self::assertStringContainsString("virtual\x00bytes", $body);
            self::assertStringEndsWith('--' . $boundary . "--\r\n", $body);
            self::assertSame(strlen($body), $request->getHeader('content-length'));
        } finally {
            unlink($path);
        }
    }

    public function testNewTargetRebuildsOnlyGeneratedHeaders(): void
    {
        $request = new Request('http://a:b@127.0.0.1:8101/');
        $request->getUrlParams();
        $request->setUrl('http://127.0.0.1:8102/');
        self::assertSame('tcp://127.0.0.1:8102', $request->getUrlParam('conn'));
        self::assertSame('127.0.0.1:8102', $request->getHeader('host'));
        self::assertNull($request->getHeader('authorization'));
        $request->setHeader(['host' => 'override.test', 'x-server-ip' => '::1']);
        self::assertSame('tcp://[::1]:8102', $request->getUrlParam('conn'));
        $request->setHeader('x-server-ip', null);
        self::assertSame('tcp://127.0.0.1:8102', $request->getUrlParam('conn'));
        $request->setUrl('http://127.0.0.1/');
        $request->getUrlParams();
        self::assertSame('override.test', $request->getHeader('host'));
        $request->clearHeader();
        $request->getUrlParams();
        self::assertSame('127.0.0.1', $request->getHeader('host'));
    }

    public function testInvalidJsonLeavesPreviousBodyIntact(): void
    {
        $request = new Request('http://127.0.0.1/', 'POST');
        foreach ([false, 0, null, []] as $value) {
            $request->setJsonBody($value);
            self::assertSame(json_encode($value), $request->getBody());
        }
        try {
            $request->setJsonBody([INF]);
            self::fail('Encoding failed silently');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('[]', $request->getBody());
            self::assertSame(2, $request->getHeader('content-length'));
        }
    }

    public function testMissingAndEmptyUploadsAreDifferent(): void
    {
        $r = new Request();
        try {
            $r->addPostFile('missing', __FILE__ . '.absent');
            self::fail('Missing upload was accepted');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('GET', $r->getMethod());
        }
        $path = tempnam(sys_get_temp_dir(), 'empty-upload');
        try {
            $r->addPostFile('disk', $path);
            $r->addPostFile('memory', 'empty.txt', '');
            self::assertSame(2, substr_count($r->getBody(), 'filename='));
        } finally {
            unlink($path);
        }
    }

    public function testReadingFormDoesNotChangeLaterMethodOrRawBody(): void
    {
        $r = new Request();
        $r->addPostField('a', 'b');
        self::assertSame('a=b', $r->getBody());
        $r->setMethod('GET');
        self::assertSame('', $r->getBody());
        self::assertNull($r->getHeader('content-length'));
        self::assertNull($r->getHeader('content-type'));
        $r->setMethod('POST');
        self::assertSame('a=b', $r->getBody());
        $r->setBody('plain');
        self::assertNull($r->getHeader('content-type'));
        $r->setHeader('content-type', 'text/plain');
        $r->setBody('0');
        self::assertSame('text/plain', $r->getHeader('content-type'));
    }

    public function testWebRelativeUrlUsesHttpsWhenEnabled(): void
    {
        $original = $_SERVER;
        try {
            $_SERVER['HTTP_HOST'] = 'example.test';
            $_SERVER['SCRIPT_NAME'] = '/app/index.php';
            $_SERVER['HTTPS'] = 'on';
            self::assertSame('https://example.test/app/item', (new Request('item'))->getUrl());
            $_SERVER['HTTPS'] = 'off';
            self::assertSame('http://example.test/item', (new Request('/item'))->getUrl());
        } finally {
            $_SERVER = $original;
        }
    }
}
