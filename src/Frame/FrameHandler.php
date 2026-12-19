<?php

/**
 * Copyright (C) 2014-2026 Textalk and contributors.
 * This file is part of Websocket PHP and is free software under the ISC License.
 */

namespace WebSocket\Frame;

use Phrity\Net\SocketStream;
use RuntimeException;
use Stringable;
use WebSocket\Configuration;
use WebSocket\Exception\CloseException;
use WebSocket\Trait\{
    ConfigurationTrait,
    StringableTrait
};

/**
 * WebSocket\Frame\FrameHandler class.
 * Reads and writes Frames on stream.
 */
class FrameHandler implements Stringable
{
    use ConfigurationTrait;
    use StringableTrait;

    private const SCOPE = 'frame-handler';

    private SocketStream $stream;
    private bool $pushMasked;
    private bool $pullMaskedRequired;

    public function __construct(
        SocketStream $stream,
        bool $pushMasked,
        bool $pullMaskedRequired,
        Configuration|null $configuration = null,
    ) {
        $this->stream = $stream;
        $this->pushMasked = $pushMasked;
        $this->pullMaskedRequired = $pullMaskedRequired;
        $this->initConfiguration($configuration);
    }

    /**
     * Pull frame from stream
     * @throws CloseException
     */
    public function pull(): Frame
    {
        // Read the frame "header" first, two bytes.
        $data = $this->read(2);
        list ($byte1, $byte2) = array_values($this->unpack('C*', $data));
        $final = (bool)($byte1 & 0b10000000); // Final fragment marker.
        $rsv1 = (bool)($byte1 & 0b01000000);
        $rsv2 = (bool)($byte1 & 0b00100000);
        $rsv3 = (bool)($byte1 & 0b00010000);

        // Parse opcode
        $opcode = $byte1 & 0b00001111;

        // Masking bit
        $masked = (bool)($byte2 & 0b10000000);

        $payload = '';

        // Payload length
        $payloadLength = $byte2 & 0b01111111;

        if ($payloadLength > 125) {
            if ($payloadLength === 126) {
                $data = $this->read(2); // 126: Payload length is a 16-bit unsigned int
                /** @var int $payloadLength */
                $payloadLength = current($this->unpack('n', $data));
            } else {
                $data = $this->read(8); // 127: Payload length is a 64-bit unsigned int
                /** @var int $payloadLength */
                $payloadLength = current($this->unpack('J', $data));
            }
        }

        // Get masking key.
        if ($masked) {
            $maskingKey = $this->read(4);
        }

        if ($this->configuration->getMaxReceivedFrameSize() !== null) {
            if ($this->configuration->getMaxReceivedFrameSize() < $payloadLength) {
                throw new RuntimeException("Frame larger than max received frame size configuration");
            }
        }

        if (!$this->canAssignMemory($payloadLength)) {
            throw new RuntimeException("Can not read frame of {$payloadLength} bytes, would exhaust memory ");
        }

        // Get the actual payload, if any (might not be for e.g. close frames).
        if ($payloadLength > 0) {
            $data = $this->read($payloadLength);
            if ($masked) {
                // Unmask payload; string XOR is truncated to shortest operand
                $payload = $data ^ str_repeat($maskingKey, intdiv($payloadLength + 3, 4));
            } else {
                $payload = $data;
            }
        }

        // Verify masking (RFC 6455, section 5.1)
        // Not before the whole frame is read, as the close procedure continues reading the stream
        if ($this->pullMaskedRequired && !$masked) {
            $this->configuration->getLogger()->error("[{scope}] Masking required, but frame was unmasked", [
                'scope' => self::SCOPE,
                'opcode' => $opcode,
            ]);
            throw new CloseException('Masking required', status: 1002);
        }
        if ($this->pushMasked && $masked) {
            // Side that masks (client) must not receive masked frames
            $this->configuration->getLogger()->error("[{scope}] Masking not allowed, but frame was masked", [
                'scope' => self::SCOPE,
                'opcode' => $opcode,
            ]);
            throw new CloseException('Masking not allowed', status: 1002);
        }

        $frame = new Frame($opcode, $payload, $final, $rsv1, $rsv2, $rsv3);
        $this->configuration->getLogger()->debug("[{scope}] Pulled '{opcode}' frame", [
            'scope' => self::SCOPE,
            'opcode' => $frame->getOpcode(),
            'final' => $frame->isFinal(),
            'content-length' => $frame->getPayloadLength(),
        ]);
        return $frame;
    }

    // Push frame to stream
    public function push(Frame $frame): int
    {
        $payload = $frame->getPayload();
        $payloadLength = $frame->getPayloadLength();

        $data = '';
        $byte1 = $frame->isFinal() ? 0b10000000 : 0b00000000; // Final fragment marker.
        $byte1 |= $frame->getRsv1() ? 0b01000000 : 0b00000000; // RSV1 bit.
        $byte1 |= $frame->getRsv2() ? 0b00100000 : 0b00000000; // RSV2 bit.
        $byte1 |= $frame->getRsv3() ? 0b00010000 : 0b00000000; // RSV3 bit.
        $byte1 |= $frame->getOpcode(); // Set opcode.
        $data .= pack('C', $byte1);

        $byte2 = $this->pushMasked ? 0b10000000 : 0b00000000; // Masking bit marker.

        // 7 bits of payload length
        if ($payloadLength > 65535) {
            $data .= pack('C', $byte2 | 0b01111111);
            $data .= pack('J', $payloadLength);
        } elseif ($payloadLength > 125) {
            $data .= pack('C', $byte2 | 0b01111110);
            $data .= pack('n', $payloadLength);
        } else {
            $data .= pack('C', $byte2 | $payloadLength);
        }

        // Handle masking.
        if ($this->pushMasked) {
            // Generate a random mask; must be unpredictable (RFC 6455, section 5.3).
            $mask = random_bytes(4);
            $data .= $mask;

            // Append masked payload to frame; string XOR is truncated to shortest operand
            $data .= $payload ^ str_repeat($mask, intdiv($payloadLength + 3, 4));
        } else {
            // Append payload as-is to frame.
            $data .= $payload;
        }

        // Write to stream.
        $written = $this->write($data);

        $this->configuration->getLogger()->debug("[{scope}] Pushed '{opcode}' frame", [
            'scope' => self::SCOPE,
            'opcode' => $frame->getOpcode(),
            'final' => $frame->isFinal(),
            'content-length' => $frame->getPayloadLength(),
        ]);
        return $written;
    }

    /**
     * Secured read op
     * @param int<1, max> $length
     * @throws RuntimeException
     */
    private function read(int $length): string
    {
        $data = '';
        $read = 0;
        while ($read < $length) {
            /** @var int<1, max> $readLength */
            $readLength = min($length - $read, 8192);
            $got = $this->stream->read($readLength);
            if (empty($got)) {
                throw new RuntimeException('Empty read; connection dead?');
            }
            $data .= $got;
            $read = strlen($data);
        }
        return $data;
    }

    /**
     * Secured write op
     * @throws RuntimeException
     */
    private function write(string $data): int
    {
        $length = strlen($data);
        $written = 0;
        // Stream may accept fewer bytes than provided; continue with remaining data
        while ($written < $length) {
            $result = $this->stream->write(substr($data, $written));
            if ($result < 1) {
                throw new RuntimeException("Could only write {$written} out of {$length} bytes.");
            }
            $written += $result;
        }
        return $written;
    }

    /** @return array<int> */
    private function unpack(string $format, string $string): array
    {
        /** @var array<int> $result */
        $result = unpack($format, $string);
        return $result;
    }

    private function canAssignMemory(int $bytes): bool
    {
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        $usage = memory_get_usage(true);
        return $limit < 0 || ($limit - $usage) >= $bytes;
    }
}
