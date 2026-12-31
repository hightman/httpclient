<?php

namespace hightman\http\tests;

use hightman\http\Client;
use hightman\http\Connection;
use hightman\http\Processor;
use hightman\http\Request;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../SocketReads.php';

/** Inject a local stream pair without opening an external connection. */
final class StreamConnection extends Connection
{
    public function bufferedBytes(): int
    {
        return strlen((string) $this->outBuf);
    }

    public function __construct($stream, $arg = null)
    {
        parent::__construct('tcp://127.0.0.1:0');
        $this->sock = $stream;
        $this->arg = $arg;
        $this->outLen = 0;
        $this->flag = self::FLAG_OPENED | self::FLAG_BUSY;
        $this->addSockRef();
    }
}

final class ConnectionTest extends TestCase
{
    use SocketReads;

    private $connections = [];
    private $streams = [];
    private $settings = [];

    protected function setUp(): void
    {
        $this->settings = [Client::$maxBurst, Client::$maxIdleConnections, Client::$idleTimeout];
        Connection::useProxy(null);
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close(true);
        }
        foreach ($this->streams as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        [Client::$maxBurst, Client::$maxIdleConnections, Client::$idleTimeout] = $this->settings;
        Connection::useProxy(null);
    }

    private function pair($arg = null): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        foreach ($pair as $stream) {
            stream_set_blocking($stream, false);
            $this->streams[] = $stream;
        }
        $connection = new StreamConnection($pair[0], $arg);
        $this->connections[] = $connection;
        return [$connection, $pair[1]];
    }

    private function listen(): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($server, $error);
        $this->streams[] = $server;
        return [$server, 'tcp://' . stream_socket_get_name($server, false)];
    }

    private function accept($server)
    {
        $peer = stream_socket_accept($server, 2);
        self::assertIsResource($peer);
        stream_set_blocking($peer, false);
        $this->streams[] = $peer;
        return $peer;
    }

    public function testSocketReferenceAndExternalArgument(): void
    {
        $arg = new \stdClass();
        [$connection] = $this->pair($arg);
        $socket = $connection->getSock();
        self::assertSame($connection, Connection::findBySock($socket));
        self::assertSame($arg, $connection->getExArg());
        $connection->close(true);
        self::assertNull(Connection::findBySock($socket));
        self::assertNull($connection->getExArg());
        self::assertFalse($connection->getSock());
        $connection->close(true); // Closing an already closed stream is safe.
    }

    public function testBufferedWritesPreserveTheByteSequence(): void
    {
        [$connection, $peer] = $this->pair();
        self::assertFalse($connection->hasDataToWrite());
        $connection->addWriteData("a\x00b");
        $connection->addWriteData("\r\nc");
        self::assertTrue($connection->hasDataToWrite());
        self::assertSame(6, $connection->write());
        self::assertSame("a\x00b\r\nc", $this->readFrame($peer, 6));
        self::assertFalse($connection->hasDataToWrite());
        self::assertSame(0, $connection->write());
        self::assertSame(3, $connection->write('raw'));
        self::assertSame('raw', $this->readFrame($peer, 3));
    }

    public function testNonblockingReadPreservesBinaryAndEof(): void
    {
        [$connection, $peer] = $this->pair();
        self::assertNull($connection->read());
        fwrite($peer, "a\x00bc");
        self::assertSame("a\x00", $connection->read(2));
        self::assertSame('bc', $connection->read(2));
        fclose($peer);
        self::assertFalse($connection->read());
        self::assertStringContainsString('Connection closed', Connection::getLastError());
    }

    public function testFragmentedLineAndBlankLineAreDistinctFromNoData(): void
    {
        [$connection, $peer] = $this->pair();
        fwrite($peer, 'HTTP/1.1 200');
        self::assertNull($connection->getLine());
        fwrite($peer, " OK\r\n\r\n");
        self::assertSame('HTTP/1.1 200 OK', $connection->getLine());
        self::assertSame('', $connection->getLine());
        self::assertNull($connection->getLine());
    }

    public function testSocketActivityUpdatesProcessorTimestamp(): void
    {
        $processor = new Processor(new Client(), new Request('http://127.0.0.1/'));
        $processor->lastActivity = 0.0;
        [$connection, $peer] = $this->pair($processor);
        fwrite($peer, 'x');
        self::assertSame('x', $connection->read(1));
        self::assertGreaterThan(0.0, $processor->lastActivity);
        $processor->lastActivity = 0.0;
        self::assertSame(1, $connection->write('y'));
        self::assertGreaterThan(0.0, $processor->lastActivity);
    }

    public function testCloseWithPendingDataReallyClosesSocket(): void
    {
        [$connection] = $this->pair();
        $connection->addWriteData('not sent');
        $connection->close(false);
        self::assertFalse($connection->getSock());
        self::assertNull($connection->getExArg());
    }

    public function testInvalidConnectionStringSetsError(): void
    {
        self::assertFalse(Connection::connect(null));
        self::assertSame('Invalid URL', Connection::getLastError());
        self::assertFalse(Connection::connect(''));
        self::assertSame('Invalid URL', Connection::getLastError());
    }

    public function testPoolEnforcesBurstAndReusesReleasedConnection(): void
    {
        Client::$maxBurst = 1;
        Client::$maxIdleConnections = 2;
        Client::$idleTimeout = 30;
        [$server, $endpoint] = $this->listen();
        $first = Connection::connect($endpoint, 'first');
        self::assertInstanceOf(Connection::class, $first);
        $this->connections[] = $first;
        $this->accept($server);
        self::assertNull(Connection::connect($endpoint, 'queued'));
        $socket = $first->getSock();
        $first->close(false);
        self::assertNull($first->getExArg());
        $second = Connection::connect($endpoint, 'second');
        self::assertSame($first, $second);
        self::assertSame($socket, $second->getSock());
        self::assertSame('second', $second->getExArg());
    }

    public function testZeroIdleLimitClosesReleasedSocketImmediately(): void
    {
        Client::$maxIdleConnections = 0;
        [$server, $endpoint] = $this->listen();
        $connection = Connection::connect($endpoint);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connections[] = $connection;
        $this->accept($server);
        $socket = $connection->getSock();
        $connection->close(false);
        self::assertFalse(is_resource($socket));
        self::assertFalse($connection->getSock());
        self::assertNull(Connection::findBySock($socket));
    }

    public function testSocks5OfferedMethodIsEnforced(): void
    {
        [$server, $endpoint] = $this->listen();
        $proxy = substr($endpoint, strlen('tcp://'));
        Connection::useProxy('socks5://user:pass@' . $proxy);
        $connection = Connection::connect('tcp://192.0.2.10:80');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connections[] = $connection;
        $peer = $this->accept($server);
        self::assertTrue($connection->hasDataToWrite());
        self::assertSame(3, $connection->proxyWrite());
        self::assertSame("\x05\x01\x02", $this->readFrame($peer, 3));
        fwrite($peer, "\x05\x00");
        self::assertFalse($this->readProxyReply($connection));
        self::assertStringContainsString('rejected', Connection::getLastError());
    }

    public function testUseSocks5NullDisablesConfiguredProxy(): void
    {
        [$server, $endpoint] = $this->listen();
        Connection::useProxy('socks5://127.0.0.1:1');
        Connection::useSocks5(null);
        $connection = Connection::connect($endpoint);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connections[] = $connection;
        $this->accept($server);
        self::assertSame(0, $connection->proxyState);
    }
    public function testPerRequestProxyBypassUsesDirectRoute(): void
    {
        [$server, $endpoint] = $this->listen();
        Connection::useProxy('http://127.0.0.1:1');
        $request = new Request('http://' . substr($endpoint, strlen('tcp://')));
        $request->disableProxy = true;
        $processor = new Processor(new Client(), $request);
        $connection = Connection::connect($endpoint, $processor);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connections[] = $connection;
        $this->accept($server);
        self::assertSame(0, $connection->proxyState);
    }

    public function testLegacySocks5CredentialsRetainPercentSequences(): void
    {
        [$server, $endpoint] = $this->listen();
        [$host, $port] = explode(':', substr($endpoint, strlen('tcp://')));
        Connection::useSocks5($host, (int) $port, 'user@x', 'a%40b');
        $connection = Connection::connect('tcp://192.0.2.10:80');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connections[] = $connection;
        $peer = $this->accept($server);
        $connection->proxyWrite();
        self::assertSame("\x05\x01\x02", $this->readFrame($peer, 3));
        fwrite($peer, "\x05\x02");
        self::assertTrue($this->readProxyReply($connection));
        $expected = "\x01" . chr(6) . 'user@x' . chr(5) . 'a%40b';
        self::assertSame(strlen($expected), $connection->proxyWrite());
        self::assertSame($expected, $this->readFrame($peer, strlen($expected)));
    }

    public function testHttpConnectFormatsTargetAndBasicProxyAuthorization(): void
    {
        [$server, $endpoint] = $this->listen();
        Connection::useProxy('http://user:p%40ss@' . substr($endpoint, strlen('tcp://')));
        $connection = Connection::connect('tcp://192.0.2.10:8080');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connections[] = $connection;
        $peer = $this->accept($server);
        self::assertGreaterThan(0, $connection->proxyWrite());
        $raw = $this->readFrame($peer);
        self::assertStringStartsWith("CONNECT 192.0.2.10:8080 HTTP/1.1\r\n", $raw);
        self::assertStringContainsString("Proxy-Authorization: Basic " . base64_encode('user:p@ss') . "\r\n", $raw);
        self::assertStringEndsWith("\r\n\r\n", $raw);
    }

    public function testOversizedIncompleteHeaderLineIsRejected(): void
    {
        [$connection, $peer] = $this->pair();
        $part = str_repeat('x', 8192);
        for ($i = 0; $i < 8; ++$i) {
            self::assertSame(8192, fwrite($peer, $part));
            self::assertNull($connection->getLine());
        }
        self::assertSame(1, fwrite($peer, 'x'));
        self::assertFalse($connection->getLine());
        self::assertSame('HTTP header line too long', Connection::getLastError());
    }

    public function testReleaseDropsWriteBufferOnBothClosePaths(): void
    {
        foreach ([false, true] as $abort) {
            [$conn, $peer] = $this->pair();
            $conn->addWriteData('sent');
            if (!$abort) {
                self::assertSame(4, $conn->write());
            }
            $conn->close($abort);
            self::assertSame(0, $conn->bufferedBytes());
            self::assertSame(!$abort, is_resource($conn->getSock()));
        }
    }
}
