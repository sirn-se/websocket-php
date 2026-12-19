<?php

/**
 * Copyright (C) 2014-2026 Textalk and contributors.
 * This file is part of Websocket PHP and is free software under the ISC License.
 */

namespace WebSocket\Message;

use RuntimeException;
use Stringable;
use WebSocket\Configuration;
use WebSocket\Exception\CloseException;
use WebSocket\Frame\{
    Frame,
    FrameHandler,
};
use WebSocket\Trait\{
    ConfigurationTrait,
    StringableTrait,
};

/**
 * WebSocket\Message\MessageHandler class.
 * Message/Frame handling.
 */
class MessageHandler implements Stringable
{
    use ConfigurationTrait;
    use StringableTrait;

    private const DEFAULT_SIZE = 4096;
    private const SCOPE = 'message-handler';

    private FrameHandler $frameHandler;
    /** @var array<Frame> $frameBuffer */
    private array $frameBuffer = [];

    public function __construct(FrameHandler $frameHandler, Configuration|null $configuration = null)
    {
        $this->frameHandler = $frameHandler;
        $this->initConfiguration($configuration);
    }

    /**
     * Push message
     * @template T of Message
     * @param T $message
     * @param int<1, max> $size
     * @return T
     */
    public function push(Message $message, int $size = self::DEFAULT_SIZE): Message
    {
        $frames = $message->getFrames($size, $this->configuration->getOpcodeRegistry());
        foreach ($frames as $frame) {
            $this->frameHandler->push($frame);
        }
        $this->configuration->getLogger()->info("[{scope}] Pushed {message}", [
            'scope' => self::SCOPE,
            'message' => $message,
            'opcode' => $message->getOpcode(),
            'content-length' => $message->getLength(),
            'frames' => count($frames),
        ]);
        return $message;
    }

    /**
     * Pull message
     * @throws CloseException On invalid message
     */
    public function pull(): Message
    {
        do {
            $frame = $this->frameHandler->pull();
            if ($this->configuration->getMaxReceivedMessageSize() !== null) {
                $messageSize = array_reduce($this->frameBuffer, function (int $carry, Frame $frame) {
                    return $carry + $frame->getPayloadlength();
                }, $frame->getPayloadlength());
                if ($this->configuration->getMaxReceivedMessageSize() < $messageSize) {
                    throw new RuntimeException("Message larger than max received message size configuration");
                }
            }
            if ($frame->isFinal()) {
                if ($frame->isContinuation()) {
                    $frames = array_merge($this->frameBuffer, [$frame]);
                    $this->frameBuffer = []; // Clear buffer
                } else {
                    $frames = [$frame];
                }
                return $this->createMessage($frames);
            }
            // Non-final frame - add to buffer for continuous reading
            $this->frameBuffer[] = $frame;
        } while (true);
    }

    /**
     * @param non-empty-array<Frame> $frames
     */
    private function createMessage(array $frames): Message
    {
        /** @var int<1, 15> $opcode */
        $opcode = $frames[0]->getOpcode();
        $message = $this->configuration->getOpcodeRegistry()->createMessage($opcode);

        $payload = array_reduce($frames, function (string $carry, Frame $item) {
            return $carry . $item->getPayload();
        }, '');
        $message->setPayload($payload);
        $message->setCompress($frames[0]->getRsv1() ?? false);
        // Validated before middlewares, so invalid close is not echoed by CloseHandler
        $message->validate();
        $this->configuration->getLogger()->info("[{scope}] Pulled {message}", [
            'scope' => self::SCOPE,
            'message' => $message,
            'opcode' => $message->getOpcode(),
            'content-length' => $message->getLength(),
            'frames' => count($frames),
        ]);
        return $message;
    }
}
