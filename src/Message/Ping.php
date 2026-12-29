<?php

/**
 * Copyright (C) 2014-2027 Textalk and contributors.
 * This file is part of Websocket PHP and is free software under the ISC License.
 */

namespace WebSocket\Message;

/**
 * WebSocket\Message\Ping class.
 * A Ping WebSocket message.
 */
class Ping extends Message implements ControlMessageInterface
{
    protected string $opcode = 'ping';
}
