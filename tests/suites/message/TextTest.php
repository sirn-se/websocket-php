<?php

/**
 * Copyright (C) 2014-2026 Textalk and contributors.
 * This file is part of Websocket PHP and is free software under the ISC License.
 */

declare(strict_types=1);

namespace WebSocket\Test\Message;

use PHPUnit\Framework\TestCase;
use Stringable;
use WebSocket\Exception\CloseException;
use WebSocket\Frame\Frame;
use WebSocket\Message\{
    Text,
    Message
};

/**
 * Test case for WebSocket\Message\Text.
 */
class TextTest extends TestCase
{
    public function testTextMessage(): void
    {
        $message = new Text('Some content');
        $this->assertInstanceOf(Text::class, $message);
        $this->assertInstanceOf(Message::class, $message);
        $this->assertEquals('Some content', $message->getContent());
        $this->assertEquals('text', $message->getOpcode());
        $this->assertEquals(12, $message->getLength());
        $this->assertTrue($message->hasContent());
        $this->assertInstanceOf('DateTimeImmutable', $message->getTimestamp());
        $message->setContent('');
        $this->assertEquals(0, $message->getLength());
        $this->assertFalse($message->hasContent());
        $this->assertInstanceOf(Stringable::class, $message);
        $this->assertEquals('WebSocket\Message\Text', "{$message}");

        $frames = $message->getFrames();
        $this->assertCount(1, $frames);
        $this->assertContainsOnlyInstancesOf(Frame::class, $frames);
    }

    public function testTextPayload(): void
    {
        $message = new Text('Some content');
        $payload = $message->getPayload();
        $this->assertEquals('U29tZSBjb250ZW50', base64_encode($payload));
        $message = new Text();
        $message->setPayload($payload);
        $this->assertEquals('Some content', $message->getContent());
    }

    public function testCompress(): void
    {
        $message = new Text('Some content');
        $this->assertFalse($message->isCompressed());
        $message->setCompress(true);
        $this->assertTrue($message->isCompressed());
    }

    public function testValidate(): void
    {
        $message = new Text("K\u{00f6}tt \u{1F600}");
        $message->validate();
        // Compressed content is not validated
        $message = new Text("\xc3\x28");
        $message->setCompress(true);
        $message->validate();
        $message->setCompress(false);
        $this->expectException(CloseException::class);
        $this->expectExceptionMessage('Invalid UTF-8 in text message');
        $message->validate();
    }
}
