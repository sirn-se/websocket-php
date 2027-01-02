<?php

/**
 * Copyright (C) 2014-2027 Textalk and contributors.
 * This file is part of Websocket PHP and is free software under the ISC License.
 */

declare(strict_types=1);

namespace WebSocket\Test\Connection;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Phrity\Net\Context;
use Phrity\Net\Mock\SocketStream;
use Phrity\Net\Mock\Stack\{
    ExpectContextTrait,
    ExpectSocketStreamTrait,
};
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Stringable;
use WebSocket\{
    Configuration,
    Connection,
};
use WebSocket\Exception\{
    BadOpcodeException,
    BadUriException,
    CloseException,
    ConnectionClosedException,
    ConnectionFailureException,
    ConnectionTimeoutException,
    ExceptionInterface,
};
use WebSocket\Message\{
    Ping,
    Text
};
use WebSocket\Middleware\Callback;

/**
 * Test case for WebSocket\Connection: Connection.
 */
class ConnectionTest extends TestCase
{
    use ExpectContextTrait;
    use ExpectSocketStreamTrait;

    private Psr17Factory $psrFactory;

    public function setUp(): void
    {
        $this->setUpStack();
        $this->psrFactory = new Psr17Factory();
    }

    public function tearDown(): void
    {
        $this->tearDownStack();
    }

    public function testCreate(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);

        $this->expectSocketStreamGetLocalName();
        $this->expectSocketStreamGetRemoteName();
        $this->expectSocketStreamSetTimeout();
        $connection = new Connection($stream, false, false);
        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertInstanceOf(Stringable::class, $connection);

        $this->expectSocketStreamIsConnected();
        $this->assertTrue($connection->isConnected());

        $this->assertEquals('<unknown>', $connection->getName());
        $this->assertEquals('<unknown>', $connection->getRemoteName());
        $this->assertEquals('WebSocket\Connection(<unknown>:<unknown>)', "{$connection}");
        $this->assertEquals('*/connection/<unknown>/<unknown>', $connection->getIdentity());
        $connection->tick();
        $connection->setMeta('test.meta.1', 'meta.data.1');
        $connection->setMeta('test.meta.2', 'meta.data.2');
        $this->assertEquals('meta.data.1', $connection->getMeta('test.meta.1'));
        $this->assertEquals('meta.data.2', $connection->getMeta('test.meta.2'));

        $this->assertSame($connection, $connection->addMiddleware(new Callback()));

        $this->expectSocketStreamIsReadable();
        $this->assertTrue($connection->isReadable());

        $this->expectSocketStreamIsWritable();
        $this->assertTrue($connection->isWritable());

        $this->expectSocketStreamCloseRead();
        $this->expectSocketStreamGetMetadata();
        $this->assertSame($connection, $connection->closeRead());

        $this->expectSocketStreamCloseWrite();
        $this->expectSocketStreamClose();
        $this->assertSame($connection, $connection->closeWrite());

        $this->expectSocketStreamClose();
        $this->expectSocketStreamIsConnected();
        $this->assertSame($connection, $connection->disconnect());

        $this->assertFalse($connection->isConnected());

        $this->expectSocketStreamGetContext();
        $this->assertInstanceOf(Context::class, $connection->getContext());
    }

    public function testHttpMessages(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);

        $this->expectSocketStreamGetLocalName();
        $this->expectSocketStreamGetRemoteName();
        $this->expectSocketStreamSetTimeout();
        $connection = new Connection($stream, false, false);
        $request = $this->psrFactory->createRequest('GET', 'ws://test.com/path');
        $connection->setHandshakeRequest($request);
        $this->assertSame($request, $connection->getHandshakeRequest());

        $this->expectSocketStreamWrite()->addAssert(function ($method, $params) {
            $this->assertEquals("GET /path HTTP/1.1\r\nHost: test.com\r\n\r\n", $params[0]);
        });
        $connection->pushHttp($request);

        $this->expectSocketStreamReadLine()->setReturn(function () {
            return "HTTP/1.1 200 OK\r\n";
        });
        $this->expectSocketStreamReadLine()->setReturn(function () {
            return "Host: test.com\r\n";
        });
        $this->expectSocketStreamReadLine()->setReturn(function () {
            return "\r\n";
        });
        $response = $connection->pullHttp();
        $this->assertInstanceOf(ResponseInterface::class, $response);

        $connection->setHandshakeResponse($response);
        $this->assertSame($response, $connection->getHandshakeResponse());

        $this->expectSocketStreamClose();
        $this->assertSame($connection, $connection->disconnect());
    }

    public function testWebSocketMessages(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);

        $this->expectSocketStreamGetLocalName();
        $this->expectSocketStreamGetRemoteName();
        $this->expectSocketStreamSetTimeout();
        $connection = new Connection($stream, false, false);
        $message = new Text('Test message');

        $this->expectSocketStreamWrite()->addAssert(function ($method, $params) {
            $this->assertEquals(base64_decode('gQxUZXN0IG1lc3NhZ2U'), $params[0]);
        });
        $message = $connection->send($message);
        $this->assertInstanceOf(Text::class, $message);

        $this->expectSocketStreamRead()->setReturn(function () {
            return base64_decode('gQw=');
        });
        $this->expectSocketStreamRead()->setReturn(function () {
            return 'Test message';
        });
        $message = $connection->pullMessage();
        $this->assertInstanceOf(Text::class, $message);

        $this->expectSocketStreamClose();
        $this->assertSame($connection, $connection->disconnect());
    }

    public function testSendHttpError(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);

        $this->expectSocketStreamGetLocalName();
        $this->expectSocketStreamGetRemoteName();
        $this->expectSocketStreamSetTimeout();
        $connection = new Connection($stream, false, false);

        $this->expectSocketStreamWrite()->setReturn(function () {
            throw new ConnectionClosedException();
        });
        $this->expectException(ConnectionClosedException::class);
        $this->expectExceptionMessage('Connection has unexpectedly closed');
        $connection->pushHttp($this->psrFactory->createRequest('GET', '/'));
    }

    public function testPullHttpError(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);

        $this->expectSocketStreamGetLocalName();
        $this->expectSocketStreamGetRemoteName();
        $this->expectSocketStreamSetTimeout();
        $connection = new Connection($stream, false, false);

        $this->expectSocketStreamReadLine()->setReturn(function () {
            throw new ConnectionClosedException();
        });
        $this->expectException(ConnectionClosedException::class);
        $this->expectExceptionMessage('Connection has unexpectedly closed');
        $connection->pullHttp();
    }

    public function testSendMessageError(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);

        $this->expectSocketStreamGetLocalName();
        $this->expectSocketStreamGetRemoteName();
        $this->expectSocketStreamSetTimeout();
        $connection = new Connection($stream, false, false);

        $this->expectSocketStreamWrite()->setReturn(function () {
            throw new ConnectionClosedException();
        });
        $this->expectException(ConnectionClosedException::class);
        $this->expectExceptionMessage('Connection has unexpectedly closed');
        $connection->send(new Text('Connection error'));
    }

    public function testPullMessageError(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);

        $this->expectSocketStreamGetLocalName();
        $this->expectSocketStreamGetRemoteName();
        $this->expectSocketStreamSetTimeout();
        $connection = new Connection($stream, false, false);

        $this->expectSocketStreamRead()->setReturn(function () {
            throw new ConnectionClosedException();
        });
        $this->expectException(ConnectionClosedException::class);
        $this->expectExceptionMessage('Connection has unexpectedly closed');
        $connection->pullMessage();
    }

    public function testTextUtf8Validation(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);

        $this->expectSocketStreamGetLocalName();
        $this->expectSocketStreamGetRemoteName();
        $this->expectSocketStreamSetTimeout();
        $connection = new Connection($stream, false, false);

        // Valid multi-byte UTF-8 text
        $valid = "K\u{00f6}tt \u{1F600}";
        $this->expectSocketStreamRead()->setReturn(function () use ($valid) {
            return pack('CC', 0x81, strlen($valid));
        });
        $this->expectSocketStreamRead()->setReturn(function () use ($valid) {
            return $valid;
        });
        $this->assertEquals($valid, $connection->pullMessage()->getContent());

        // Invalid UTF-8 text
        $this->expectSocketStreamRead()->setReturn(function () {
            return pack('CC', 0x81, 2);
        });
        $this->expectSocketStreamRead()->setReturn(function () {
            return "\xc3\x28";
        });
        try {
            $connection->pullMessage();
            $this->fail('Expected CloseException');
        } catch (CloseException $e) {
            $this->assertEquals('Invalid UTF-8 in text message', $e->getMessage());
            $this->assertEquals(1007, $e->getCloseStatus());
        }

        fclose($temp);
    }

    public function testConvertedExceptionHasPrevious(): void
    {
        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream(tmpfile());
        $this->expectSocketStreamGetLocalName();
        $this->expectSocketStreamGetRemoteName();
        $this->expectSocketStreamSetTimeout();
        $connection = new Connection($stream, false, false);

        $expected = [
            ConnectionTimeoutException::class => ['timed_out' => true],
            ConnectionClosedException::class => ['eof' => true],
            ConnectionFailureException::class => [],
        ];
        foreach ($expected as $class => $metadata) {
            $cause = new RuntimeException('Original error');
            $this->expectSocketStreamRead()->setReturn(function () use ($cause) {
                throw $cause;
            });
            $this->expectSocketStreamIsConnected()->setReturn(function () {
                return true;
            });
            $this->expectSocketStreamGetMetadata()->setReturn(function () use ($metadata) {
                return $metadata;
            });
            try {
                $connection->pullMessage();
                $this->fail("Expected {$class}");
            } catch (ExceptionInterface $e) {
                $this->assertInstanceOf($class, $e);
                $this->assertSame($cause, $e->getPrevious());
            }
        }
    }
}
