<?php

/**
 * Copyright (C) 2014-2027 Textalk and contributors.
 * This file is part of Websocket PHP and is free software under the ISC License.
 */

declare(strict_types=1);

namespace WebSocket\Test\Frame;

use PHPUnit\Framework\TestCase;
use Phrity\Net\Mock\SocketStream;
use Phrity\Net\Mock\Stack\{
    ExpectContextTrait,
    ExpectSocketStreamTrait,
};
use RuntimeException;
use Stringable;
use WebSocket\Configuration;
use WebSocket\Exception\CloseException;
use WebSocket\Frame\{
    Frame,
    FrameHandler
};

/**
 * Test case for WebSocket\Frame\FrameHandler.
 */
class FrameHandlerTest extends TestCase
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
        ini_restore('memory_limit');
    }

    public function testPushUnmaskedFrame(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $handler = new FrameHandler($stream, false, false);
        $this->assertInstanceOf(FrameHandler::class, $handler);
        $this->assertInstanceOf(Stringable::class, $handler);

        $frame = new Frame(1, 'Text message', true);
        $this->expectSocketStreamWrite()->addAssert(function ($method, $params) {
            $this->assertEquals(14, strlen($params[0]));
            $this->assertEquals(base64_decode('gQxUZXh0IG1lc3NhZ2U='), $params[0]);
            $this->assertEquals('Text message', substr($params[0], 2));
        });
        $written = $handler->push($frame);
        $this->assertEquals(14, $written);
        $this->assertEquals('WebSocket\Frame\FrameHandler', "{$handler}");

        fclose($temp);
    }

    public function testPullUnmaskedFrame(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $handler = new FrameHandler($stream, false, false);
        $this->assertInstanceOf(FrameHandler::class, $handler);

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
        $frame = $handler->pull();
        $this->assertEquals('Text message', $frame->getPayload());
        $this->assertEquals(1, $frame->getOpcode());

        fclose($temp);
    }

    public function testPushMaskedFrame(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $handler = new FrameHandler($stream, true, false);
        $this->assertInstanceOf(FrameHandler::class, $handler);

        $frame = new Frame(1, 'Text message', true);
        $this->expectSocketStreamWrite()->addAssert(function ($method, $params) {
            $this->assertEquals(18, strlen($params[0]));
        });
        $written = $handler->push($frame);
        $this->assertEquals(18, $written);

        fclose($temp);
    }

    public function testPushMaskedFrameRandomMask(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $handler = new FrameHandler($stream, true, false);

        $masks = [];
        for ($i = 0; $i < 2; $i++) {
            $this->expectSocketStreamWrite()->addAssert(function ($method, $params) use (&$masks) {
                $mask = substr($params[0], 2, 4);
                $masked = substr($params[0], 6);
                // Payload unmasked with sent mask equals original
                $unmasked = '';
                for ($i = 0; $i < strlen($masked); $i++) {
                    $unmasked .= $masked[$i] ^ $mask[$i % 4];
                }
                $this->assertEquals('Text message', $unmasked);
                $masks[] = $mask;
            });
            $handler->push(new Frame(1, 'Text message', true));
        }
        // New random mask for each frame
        $this->assertNotEquals($masks[0], $masks[1]);

        fclose($temp);
    }

    public function testPullMaskedFrame(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $handler = new FrameHandler($stream, false, true);
        $this->assertInstanceOf(FrameHandler::class, $handler);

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
        $frame = $handler->pull();
        $this->assertEquals('Text message', $frame->getPayload());
        $this->assertEquals(1, $frame->getOpcode());

        fclose($temp);
    }

    public function testPushPayload128(): void
    {
        $temp = tmpfile();
        /** @var string $payload */
        $payload = file_get_contents(__DIR__ . '/../../mock/payload.128.txt');

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $handler = new FrameHandler($stream, false, false);
        $this->assertInstanceOf(FrameHandler::class, $handler);

        $frame = new Frame(1, $payload, true);
        $this->expectSocketStreamWrite()->addAssert(function ($method, $params) use ($payload) {
            $this->assertEquals(132, strlen($params[0]));
            $this->assertEquals(base64_decode('gX4='), substr($params[0], 0, 2));
            $this->assertEquals(base64_decode('AIA='), substr($params[0], 2, 2));
            $this->assertEquals($payload, substr($params[0], 4));
        });
        $written = $handler->push($frame);
        $this->assertEquals(132, $written);

        fclose($temp);
    }

    public function testPullPayload128(): void
    {
        $temp = tmpfile();
        $payload = file_get_contents(__DIR__ . '/../../mock/payload.128.txt');

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $handler = new FrameHandler($stream, false, false);
        $this->assertInstanceOf(FrameHandler::class, $handler);

        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('gX4=');
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('AIA=');
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(128, $params[0]);
        })->setReturn(function () use ($payload) {
            return $payload;
        });
        $frame = $handler->pull();
        $this->assertEquals($payload, $frame->getPayload());
        $this->assertEquals(128, $frame->getPayloadLength());
        $this->assertEquals(1, $frame->getOpcode());

        fclose($temp);
    }

    public function testPushPayload65536(): void
    {
        $temp = tmpfile();
        /** @var string $payload */
        $payload = file_get_contents(__DIR__ . '/../../mock/payload.65536.txt');

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $handler = new FrameHandler($stream, false, false);
        $this->assertInstanceOf(FrameHandler::class, $handler);

        $frame = new Frame(1, $payload, true);
        $this->expectSocketStreamWrite()->addAssert(function ($method, $params) use ($payload) {
            $this->assertEquals(65546, strlen($params[0]));
            $this->assertEquals(base64_decode('gX8='), substr($params[0], 0, 2));
            $this->assertEquals(base64_decode('AAAAAAABAAA='), substr($params[0], 2, 8));
            $this->assertEquals($payload, substr($params[0], 10));
        });
        $written = $handler->push($frame);
        $this->assertEquals(65546, $written);

        fclose($temp);
    }

    public function testPullPayload65536(): void
    {
        $temp = tmpfile();

        /** @var string $payload */
        $payload = file_get_contents(__DIR__ . '/../../mock/payload.65536.txt');

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $handler = new FrameHandler($stream, false, false);
        $this->assertInstanceOf(FrameHandler::class, $handler);

        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('gX8=');
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(8, $params[0]);
        })->setReturn(function () {
            return base64_decode('AAAAAAABAAA=');
        });
        $this->expectSocketStreamRead()->addAssert(function (string $method, array $params) {
            $this->assertEquals(8192, $params[0]);
        })->setReturn(function () use ($payload) {
            return substr($payload, 0, 8192);
        });
        $this->expectSocketStreamRead()->addAssert(function (string $method, array $params) {
            $this->assertEquals(8192, $params[0]);
        })->setReturn(function () use ($payload) {
            return substr($payload, 8192, 8192);
        });
        $this->expectSocketStreamRead()->addAssert(function (string $method, array $params) {
            $this->assertEquals(8192, $params[0]);
        })->setReturn(function () use ($payload) {
            return substr($payload, 16384, 8192);
        });
        $this->expectSocketStreamRead()->addAssert(function (string $method, array $params) {
            $this->assertEquals(8192, $params[0]);
        })->setReturn(function () use ($payload) {
            return substr($payload, 24576, 8192);
        });
        $this->expectSocketStreamRead()->addAssert(function (string $method, array $params) {
            $this->assertEquals(8192, $params[0]);
        })->setReturn(function () use ($payload) {
            return substr($payload, 32768, 8192);
        });
        $this->expectSocketStreamRead()->addAssert(function (string $method, array $params) {
            $this->assertEquals(8192, $params[0]);
        })->setReturn(function () use ($payload) {
            return substr($payload, 40960, 8192);
        });
        $this->expectSocketStreamRead()->addAssert(function (string $method, array $params) {
            $this->assertEquals(8192, $params[0]);
        })->setReturn(function () use ($payload) {
            return substr($payload, 49152, 8192);
        });
        $this->expectSocketStreamRead()->addAssert(function (string $method, array $params) {
            $this->assertEquals(8192, $params[0]);
        })->setReturn(function () use ($payload) {
            return substr($payload, 57344, 8192);
        });
        $frame = $handler->pull();
        $this->assertEquals($payload, $frame->getPayload());
        $this->assertEquals(65536, $frame->getPayloadLength());
        $this->assertEquals(1, $frame->getOpcode());

        fclose($temp);
    }

    public function testWriteError(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $handler = new FrameHandler($stream, false, false);
        $this->assertInstanceOf(FrameHandler::class, $handler);

        $frame = new Frame(1, 'Failed message', true);
        $this->expectSocketStreamWrite()->setReturn(function () {
            return 0;
        });
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(0);
        $this->expectExceptionMessage("Could only write 0 out of 16 bytes.");
        $handler->push($frame);

        fclose($temp);
    }

    public function testReadError(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $handler = new FrameHandler($stream, false, false);
        $this->assertInstanceOf(FrameHandler::class, $handler);

        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return '';
        });
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(0);
        $this->expectExceptionMessage("Empty read; connection dead?");
        $handler->pull();

        fclose($temp);
    }

    public function testReceivedFrameSizeError(): void
    {
        $temp = tmpfile();

        $configuration = new Configuration();
        $configuration->setMaxReceivedFrameSize(11);

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $handler = new FrameHandler($stream, false, false, $configuration);

        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('gQw=');
        });
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(0);
        $this->expectExceptionMessage("Frame larger than max received frame size configuration");
        $handler->pull();

        fclose($temp);
    }

    public function testReceivedFrameMemoryLimit(): void
    {
        ini_set('memory_limit', '64M');

        $temp = tmpfile();

        $configuration = new Configuration();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $handler = new FrameHandler($stream, false, false);

        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('gX8=');
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(8, $params[0]);
        })->setReturn(function () {
            return base64_decode('AAQAAAAAAAA=');
        });
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(0);
        $this->expectExceptionMessage("Can not read frame of 1125899906842624 bytes, would exhaust memory");
        $handler->pull();

        fclose($temp);
    }

    public function testPullMaskedFrameNotAllowed(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        // Client: push masked, must not receive masked frames
        $handler = new FrameHandler($stream, true, false);

        // Masked frame with 12 byte payload; whole frame is read before rejecting
        $this->expectSocketStreamRead()->setReturn(function () {
            return pack('CC', 0x81, 0x80 | 12);
        });
        $this->expectSocketStreamRead()->addAssert(function (string $method, array $params) {
            $this->assertEquals(4, $params[0]);
        })->setReturn(function () {
            return 'mask';
        });
        $this->expectSocketStreamRead()->addAssert(function (string $method, array $params) {
            $this->assertEquals(12, $params[0]);
        })->setReturn(function () {
            return str_repeat('x', 12);
        });
        try {
            $handler->pull();
            $this->fail('Expected CloseException');
        } catch (CloseException $e) {
            $this->assertEquals('Masking not allowed', $e->getMessage());
            $this->assertEquals(1002, $e->getCloseStatus());
        }

        fclose($temp);
    }

    public function testPullUnmaskedFrameNotAllowed(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        // Server: must receive masked frames
        $handler = new FrameHandler($stream, false, true);

        // Unmasked frame with 12 byte payload; whole frame is read before rejecting
        $this->expectSocketStreamRead()->setReturn(function () {
            return pack('CC', 0x81, 12);
        });
        $this->expectSocketStreamRead()->addAssert(function (string $method, array $params) {
            $this->assertEquals(12, $params[0]);
        })->setReturn(function () {
            return 'Some content';
        });
        try {
            $handler->pull();
            $this->fail('Expected CloseException');
        } catch (CloseException $e) {
            $this->assertEquals('Masking required', $e->getMessage());
            $this->assertEquals(1002, $e->getCloseStatus());
        }

        fclose($temp);
    }

    public function testMaskedFrameRoundTrip(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $pusher = new FrameHandler($stream, true, false);
        $puller = new FrameHandler($stream, false, true);

        // Payload length not multiple of mask length
        foreach (['', 'a', 'Hello', str_repeat('Payload ', 100) . 'end'] as $payload) {
            $data = '';
            $this->expectSocketStreamWrite()->addAssert(function ($method, $params) use (&$data) {
                $data = $params[0];
            });
            $pusher->push(new Frame(1, $payload, true));

            $offset = 0;
            $reads = strlen($payload) > 125 ? [2, 2, 4, strlen($payload)] : [2, 4, strlen($payload)];
            foreach (array_filter($reads) as $length) {
                $this->expectSocketStreamRead()->setReturn(function () use (&$data, &$offset, $length) {
                    $read = substr($data, $offset, $length);
                    $offset += $length;
                    return $read;
                });
            }
            $this->assertEquals($payload, $puller->pull()->getPayload());
        }

        fclose($temp);
    }

    public function testPushPartialWrite(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $handler = new FrameHandler($stream, false, false);

        // Stream accepts 5 bytes, then the remaining 9 bytes
        $this->expectSocketStreamWrite()->addAssert(function ($method, $params) {
            $this->assertEquals(base64_decode('gQxUZXh0IG1lc3NhZ2U='), $params[0]);
        })->setReturn(function () {
            return 5;
        });
        $this->expectSocketStreamWrite()->addAssert(function ($method, $params) {
            $this->assertEquals(' message', substr($params[0], 1));
            $this->assertEquals(9, strlen($params[0]));
        })->setReturn(function () {
            return 9;
        });
        $this->assertEquals(14, $handler->push(new Frame(1, 'Text message', true)));

        fclose($temp);
    }

    public function testPullZeroCharacterPayload(): void
    {
        $temp = tmpfile();

        $this->expectSocketStream();
        $this->expectSocketStreamGetMetadata();
        $this->expectContext();
        $stream = new SocketStream($temp);
        $handler = new FrameHandler($stream, false, false);

        $this->expectSocketStreamRead()->setReturn(function () {
            return "\x81\x01";
        });
        $this->expectSocketStreamRead()->addAssert(function ($method, $params) {
            $this->assertEquals(1, $params[0]);
        })->setReturn(function () {
            return '0';
        });
        $frame = $handler->pull();
        $this->assertSame('0', $frame->getPayload());

        fclose($temp);
    }
}
