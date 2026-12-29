<?php

/**
 * Copyright (C) 2014-2027 Textalk and contributors.
 * This file is part of Websocket PHP and is free software under the ISC License.
 */

namespace WebSocket\Message;

/**
 * WebSocket\Message\Pong class.
 * A Pong WebSocket message.
 */
class Pong extends Message implements ControlMessageInterface
{
    protected string $opcode = 'pong';
}
