<?php

/**
 * Copyright (C) 2014-2027 Textalk and contributors.
 * This file is part of Websocket PHP and is free software under the ISC License.
 */

namespace WebSocket\Message;

use WebSocket\Exception\CloseException;

/**
 * WebSocket\Message\Close class.
 * A Close WebSocket message.
 */
class Close extends Message implements ControlMessageInterface
{
    protected string $opcode = 'close';
    /** @var int<1000, 4999>|0 $status */
    protected int $status = 1000;

    /**
     * @param int<1000, 4999>|0 $status
     */
    public function __construct(int $status = 1000, string $content = '')
    {
        $this->status = $status;
        parent::__construct($content);
    }

    /**
     * @return int<1000, 4999>|0
     */
    public function getCloseStatus(): int
    {
        return $this->status;
    }

    /**
     * @param int<1000, 4999> $status
     */
    public function setCloseStatus(int $status): void
    {
        $this->status = $status;
    }

    public function getPayload(): string
    {
        return pack("n", $this->status) . $this->content;
    }

    public function setPayload(string $payload = ''): void
    {
        $this->content = '';
        if (strlen($payload) === 1) {
            $this->status = 0; // Truncated status code, rejected by validate()
        } elseif (strlen($payload) > 1) {
            $this->status = current(unpack('n', $payload) ?: []);
        }
        if (strlen($payload) > 2) {
            $this->content = substr($payload, 2);
        }
    }

    /**
     * Validate close status and reason (RFC 6455, section 5.5.1 and 7.4)
     * @throws CloseException On invalid close status or reason
     */
    public function validate(): void
    {
        // Defined by RFC 6455 or registered by IANA, and not reserved for local use (1005, 1006, 1015)
        $valid = in_array($this->status, [1000, 1001, 1002, 1003, 1007, 1008, 1009, 1010, 1011, 1012, 1013, 1014])
            || ($this->status >= 3000 && $this->status <= 4999);
        if (!$valid) {
            throw new CloseException("Invalid close status {$this->status}", status: 1002);
        }
        if (preg_match('//u', $this->content) !== 1) {
            throw new CloseException('Invalid UTF-8 in close reason', status: 1007);
        }
    }
}
