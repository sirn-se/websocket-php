<?php

/**
 * Copyright (C) 2014-2026 Textalk and contributors.
 * This file is part of Websocket PHP and is free software under the ISC License.
 */

declare(strict_types=1);

namespace WebSocket\Test\Message;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phrity\Net\Mock\SocketStream;
use Phrity\Net\Mock\Stack\{
    ExpectContextTrait,
    ExpectSocketStreamTrait,
};
use RuntimeException;
use Stringable;
use WebSocket\Configuration;
use WebSocket\Exception\{
    BadOpcodeException,
    CloseException,
};
use WebSocket\Frame\{
    Frame,
    FrameHandler
};
use WebSocket\Message\{
    Message,
    Binary,
    Close,
    Ping,
    Pong,
    Text,
    MessageHandler
};

/**
 * Test case for WebSocket\Message\MessageHandler.
 */
class MessageHandlerTest extends TestCase
{
    use ExpectContextTrait;
    use ExpectSocketStreamTrait;

    public function setUp(): void
    {
        $this->setUpStack();
    }

    public function tearDown(): void
    {
        $this->tearDownStack();
    }

    public function testPushUnmasked(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $handler = new MessageHandler(new FrameHandler(new SocketStream($temp), false, false));
        $this->assertInstanceOf(MessageHandler::class, $handler);
        $this->assertInstanceOf(Stringable::class, $handler);
        $this->assertEquals('WebSocket\Message\MessageHandler', "{$handler}");

        $this->expectSocketStreamWrite()->addAssert(function ($method, $params) {
            $this->assertEquals(14, strlen($params[0]));
            $this->assertEquals(base64_decode('gQxUZXh0IG1lc3NhZ2U='), $params[0]);
            $this->assertEquals('Text message', substr($params[0], 2));
        });
        $message = new Text('Text message');
        $handler->push($message);

        fclose($temp);
    }

    public function testPullUnmasked(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $handler = new MessageHandler(new FrameHandler(new SocketStream($temp), false, false));
        $this->assertInstanceOf(MessageHandler::class, $handler);

        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('gQw=');
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(12, $params[0]);
        })->setReturn(function () {
            return 'Text message';
        });
        $message = $handler->pull();
        $this->assertEquals('Text message', $message->getContent());
        $this->assertEquals('text', $message->getOpcode());

        fclose($temp);
    }

    public function testPushMasked(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $handler = new MessageHandler(new FrameHandler(new SocketStream($temp), true, false));
        $this->assertInstanceOf(MessageHandler::class, $handler);

        $this->expectSocketStreamWrite()->addAssert(function ($method, $params) {
            $this->assertEquals(18, strlen($params[0]));
        });
        $message = new Text('Text message');
        $handler->push($message);

        fclose($temp);
    }

    public function testPullMasked(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $handler = new MessageHandler(new FrameHandler(new SocketStream($temp), false, true));
        $this->assertInstanceOf(MessageHandler::class, $handler);

        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('gYw=');
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(4, $params[0]);
        })->setReturn(function () {
            return base64_decode('kWqxiw==');
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(12, $params[0]);
        })->setReturn(function () {
            return base64_decode('xQ/J/7EH1PjiC9bu');
        });
        $message = $handler->pull();
        $this->assertEquals('Text message', $message->getContent());
        $this->assertEquals('text', $message->getOpcode());

        fclose($temp);
    }

    public function testPushFragmented(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $handler = new MessageHandler(new FrameHandler(new SocketStream($temp), false, false));
        $this->assertInstanceOf(MessageHandler::class, $handler);

        $this->expectSocketStreamWrite()->addAssert(function ($method, $params) {
            $this->assertEquals(7, strlen($params[0]));
            $this->assertEquals('Text ', substr($params[0], 2));
        });
        $this->expectSocketStreamWrite()->addAssert(function ($method, $params) {
            $this->assertEquals(7, strlen($params[0]));
            $this->assertEquals('messa', substr($params[0], 2));
        });
        $this->expectSocketStreamWrite()->addAssert(function ($method, $params) {
            $this->assertEquals(4, strlen($params[0]));
            $this->assertEquals('ge', substr($params[0], 2));
        });
        $message = new Text('Text message');
        $handler->push($message, 5);

        fclose($temp);
    }

    public function testPullFragmented(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $handler = new MessageHandler(new FrameHandler(new SocketStream($temp), false, false));
        $this->assertInstanceOf(MessageHandler::class, $handler);

        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('AQU=');
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(5, $params[0]);
        })->setReturn(function () {
            return base64_decode('VGV4dCA=');
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('AAU=');
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(5, $params[0]);
        })->setReturn(function () {
            return base64_decode('bWVzc2E=');
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('gAI=');
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('Z2U=');
        });
        $message = $handler->pull();
        $this->assertEquals('Text message', $message->getContent());
        $this->assertEquals('text', $message->getOpcode());

        fclose($temp);
    }

    public function testPullTypes(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $handler = new MessageHandler(new FrameHandler(new SocketStream($temp), false, false));
        $this->assertInstanceOf(MessageHandler::class, $handler);

        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('gQA=');
        });
        $message = $handler->pull();
        $this->assertInstanceOf(Text::class, $message);

        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('ggA=');
        });
        $message = $handler->pull();
        $this->assertInstanceOf(Binary::class, $message);

        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('iQA=');
        });
        $message = $handler->pull();
        $this->assertInstanceOf(Ping::class, $message);

        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('igA=');
        });
        $message = $handler->pull();
        $this->assertInstanceOf(Pong::class, $message);

        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('iAA=');
        });
        $message = $handler->pull();
        $this->assertInstanceOf(Close::class, $message);

        fclose($temp);
    }

    public function testPullInvalidTypeError(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $handler = new MessageHandler(new FrameHandler(new SocketStream($temp), false, false));
        $this->assertInstanceOf(MessageHandler::class, $handler);

        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('gwA=');
        });
        $this->expectException(BadOpcodeException::class);
        $this->expectExceptionMessage("Implementation class for opcode 3 not registered");
        $message = $handler->pull();

        fclose($temp);
    }

    public function testReceivedMessageSizeError(): void
    {
        $temp = tmpfile();

        $configuration = new Configuration();
        $configuration->setMaxReceivedMessageSize(8);

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $handler = new MessageHandler(new FrameHandler(new SocketStream($temp), false, false), $configuration);
        $this->assertInstanceOf(MessageHandler::class, $handler);

        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('AQU=');
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(5, $params[0]);
        })->setReturn(function () {
            return base64_decode('VGV4dCA=');
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('AAU=');
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(5, $params[0]);
        })->setReturn(function () {
            return base64_decode('bWVzc2E=');
        });
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Message larger than max received message size configuration");
        $message = $handler->pull();

        fclose($temp);
    }

    /**
     * @return array<string, array{string, int|null, string|null}>
     */
    public static function closePayloadDataProvider(): array
    {
        return [
            'empty' => ['', null, null],
            'normal' => [pack('n', 1000) . 'Bye', null, null],
            'iana registered' => [pack('n', 1012), null, null],
            'utf-8 reason' => [pack('n', 1001) . "G\u{00e5}r \u{2713}", null, null],
            'application min' => [pack('n', 3000), null, null],
            'private max' => [pack('n', 4999), null, null],
            'one byte' => ["\x03", 1002, 'Invalid close status 0'],
            'below range' => [pack('n', 999), 1002, 'Invalid close status 999'],
            'reserved 1004' => [pack('n', 1004), 1002, 'Invalid close status 1004'],
            'no status 1005' => [pack('n', 1005), 1002, 'Invalid close status 1005'],
            'abnormal 1006' => [pack('n', 1006), 1002, 'Invalid close status 1006'],
            'tls 1015' => [pack('n', 1015), 1002, 'Invalid close status 1015'],
            'unassigned 2000' => [pack('n', 2000), 1002, 'Invalid close status 2000'],
            'above range' => [pack('n', 5000), 1002, 'Invalid close status 5000'],
            'invalid utf-8' => [pack('n', 1000) . "\xc3\x28", 1007, 'Invalid UTF-8 in close reason'],
        ];
    }

    #[DataProvider('closePayloadDataProvider')]
    public function testPullClosePayload(string $payload, int|null $status, string|null $error): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $handler = new MessageHandler(new FrameHandler(new SocketStream($temp), false, false));

        $this->expectSocketStreamRead()->setReturn(function () use ($payload) {
            return pack('CC', 0x88, strlen($payload));
        });
        if ($payload !== '') {
            $this->expectSocketStreamRead()->setReturn(function () use ($payload) {
                return $payload;
            });
        }
        try {
            $message = $handler->pull();
            $this->assertNull($error);
            $this->assertInstanceOf(Close::class, $message);
        } catch (CloseException $e) {
            $this->assertEquals($error, $e->getMessage());
            $this->assertEquals($status, $e->getCloseStatus());
        }

        fclose($temp);
    }
}
