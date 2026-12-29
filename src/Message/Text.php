<?php

/**
 * Copyright (C) 2014-2027 Textalk and contributors.
 * This file is part of Websocket PHP and is free software under the ISC License.
 */

namespace WebSocket\Message;

use WebSocket\Exception\CloseException;

/**
 * WebSocket\Message\Text class.
 * A Text WebSocket message.
 */
class Text extends Message implements ContentMessageInterface
{
    protected string $opcode = 'text';

    public function isCompressed(): bool
    {
        return $this->compress;
    }

    public function setCompress(bool $compress): void
    {
        $this->compress = $compress;
    }

    /**
     * Validate text encoding (RFC 6455, section 8.1)
     * Compressed content is validated once decompressed.
     * @throws CloseException On invalid UTF-8
     */
    public function validate(): void
    {
        if (!$this->compress && preg_match('//u', $this->content) !== 1) {
            throw new CloseException('Invalid UTF-8 in text message', status: 1007);
        }
    }
}
