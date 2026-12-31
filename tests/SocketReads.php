<?php

namespace hightman\http\tests;

/** Loopback TCP delivery can span several select cycles, even for small writes. */
trait SocketReads
{
    private function waitForRead($socket, float $deadline): void
    {
        $remaining = max(0, (int) (($deadline - microtime(true)) * 1000000));
        $read = [$socket];
        $write = $except = null;
        self::assertSame(1, stream_select($read, $write, $except, intdiv($remaining, 1000000), $remaining % 1000000),
            'Timed out waiting for loopback data');
    }

    private function readFrame($socket, ?int $length = null): string
    {
        $deadline = microtime(true) + 2;
        $data = '';
        do {
            $this->waitForRead($socket, $deadline);
            $part = fread($socket, $length === null ? 4096 : $length - strlen($data));
            self::assertNotFalse($part);
            self::assertNotSame('', $part, 'Peer closed before completing the frame');
            $data .= $part;
        } while ($length === null ? strpos($data, "\r\n\r\n") === false : strlen($data) < $length);
        return $data;
    }

    private function readProxyReply($connection): bool
    {
        $state = $connection->proxyState;
        $deadline = microtime(true) + 2;
        do {
            $this->waitForRead($connection->getSock(), $deadline);
            $ok = $connection->proxyRead();
        } while ($ok && $state === $connection->proxyState);
        return $ok;
    }
}
