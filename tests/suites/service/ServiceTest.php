<?php

/**
 * Copyright (C) 2014-2026 Textalk and contributors.
 * This file is part of Websocket PHP and is free software under the ISC License.
 */

declare(strict_types=1);

namespace WebSocket\Test\Client;

use Error;
use PHPUnit\Framework\TestCase;
use Phrity\Net\Mock\{
    StreamCollection,
    StreamFactory,
};
use Phrity\Net\Mock\Stack\{
    ExpectSocketClientTrait,
    ExpectSocketStreamTrait,
    ExpectStreamCollectionTrait,
    ExpectStreamFactoryTrait,
    StackItem
};
use Phrity\Net\{
    StreamException,
    Uri,
};
use Phrity\Util\ErrorHandler;
use Psr\Http\Message\{
    RequestInterface,
    ResponseInterface,
};
use Stringable;
use WebSocket\{
    Client,
    Connection,
    Service,
};
use WebSocket\Exception\{
    BadOpcodeException,
    ConnectionClosedException,
    ClientException,
    CloseException,
    ReconnectException,
};
use WebSocket\Test\{
    CustomMessage,
    MockStreamTrait,
};
use WebSocket\Message\{
    Binary,
    Close,
    Message,
    Ping,
    Pong,
    Text
};
use WebSocket\Middleware\{
    CloseHandler,
    PingResponder,
};

class ServiceTest extends TestCase
{
    use ExpectSocketClientTrait;
    use ExpectSocketStreamTrait;
    use ExpectStreamCollectionTrait;
    use ExpectStreamFactoryTrait;
    use MockStreamTrait;

    public function setUp(): void
    {
        $this->setUpStack();
    }

    public function tearDown(): void
    {
        $this->tearDownStack();
    }

    public function testServiceClients(): void
    {
        $this->expectStreamFactory();
        $this->expectStreamFactoryCreateStreamCollection();
        $this->expectStreamCollection();
        $service = new Service(streamFactory: new StreamFactory());
        $service->addMiddleware(new CloseHandler());

        $this->assertInstanceOf(Service::class, $service);
        $this->assertInstanceOf(Stringable::class, $service);
        $this->assertFalse($service->isRunning());
        $this->assertEquals(0, $service->getClientCount());

        // Add first client
        $client1 = $service->addClient('ws://localhost:8000/my/mock/1');
        $this->assertInstanceOf(Client::class, $client1);
        $this->assertFalse($client1->isConnected());
        $this->assertEquals(1, $service->getClientCount());
        $client1->onHandshake(function ($client, $connection, $request, $response) use ($service, $client1) {
            echo " --- 1.onHandshake \n";
            $this->assertSame($client1, $client);
            $this->assertTrue($service->isRunning());
            $service->stop();
        });
        $client1->onClose(function ($client, $connection, $message) use ($client1, $service) {
            $this->assertSame($client1, $client);
            echo "--- 1.onClose $message \n";
            $service->stop();
        });
        $client1->onDisconnect(function ($client, $connection) {
            echo "--- 1.onDisconnect $connection \n";
            $client->stop();
        });
        $client1->onError(function ($client, $connection, $exception) {
            echo "--- 1.onError $connection $exception \n";
            $client->stop();
        });

        $this->expectWsClientConnect(local: '127.0.0.1:11111');
        $this->expectWsClientPerformHandshake(path: '/my/mock/1');
        $service->start();
echo "\nFIRST \n";
        // Add second client
        $client2 = $service->addClient('ws://localhost:8000/my/mock/2');
        $this->assertInstanceOf(Client::class, $client2);
        $this->assertFalse($client2->isConnected());
        $this->assertEquals(2, $service->getClientCount());
        $client2->onHandshake(function ($client, $connection, $request, $response) use ($service, $client2) {
            echo " --- 2 onHandshake \n";
            $this->assertSame($client2, $client);
            $this->assertTrue($service->isRunning());
            $service->stop();
        });
        $client2->onText(function ($client, $connection, $message) use ($client2) {
            $this->assertSame($client2, $client);
            echo "2 $message \n";
        });

        $this->expectSocketStreamIsConnected();
        $this->expectWsClientConnect(local: '127.0.0.1:22222');
        $this->expectWsClientPerformHandshake(path: '/my/mock/2');
        $service->start();
echo "\nSECOND \n";

        // Remove first client
        $this->expectSocketStreamIsConnected();
        $this->expectSocketStreamIsConnected();
        $this->expectSocketStreamWrite();
        $this->expectSocketStreamIsReadable();
        $this->expectSocketStreamCloseWrite();
        $this->expectSocketStreamGetMetadata();
        $service->removeClient($client1);

        $this->assertEquals(1, $service->getClientCount());
        $this->expectSocketStreamIsReadable();
        $this->assertTrue($client1->isReadable());
        $this->expectSocketStreamIsWritable();
        $this->assertFalse($client1->isWritable());

echo "\nCLOSE 1 \n\n";

        $this->expectSocketStreamIsConnected();
        $this->expectWsSelectConnections(['*/connection/127.0.0.1:11111/localhost:8000']);
        $this->expectSocketStreamRead()->addAssert(function (string $method, array $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('iAA=');
        });
        $this->expectSocketStreamIsWritable();
        $this->expectSocketStreamClose();
        $this->expectSocketStreamIsConnected();
        $this->expectStreamCollectionDetach();
        $this->expectSocketStreamIsConnected();
        $service->start();

        $this->assertEquals(1, $service->getClientCount());

echo "\nSHUTDOWN \n\n";

        $this->expectSocketStreamIsConnected();
        $this->expectSocketStreamIsConnected();
        $this->expectSocketStreamWrite();
        $this->expectSocketStreamIsReadable();
        $this->expectSocketStreamCloseWrite();
        $this->expectSocketStreamGetMetadata();
        $this->expectWsSelectConnections(['*/connection/127.0.0.1:22222/localhost:8000']);
        $this->expectSocketStreamRead()->addAssert(function (string $method, array $params) {
            $this->assertEquals(2, $params[0]);
        })->setReturn(function () {
            return base64_decode('iAA=');
        });
        $this->expectSocketStreamIsWritable();
        $this->expectSocketStreamClose();
        $this->expectSocketStreamIsConnected();
        $this->expectStreamCollectionDetach();
        $this->expectSocketStreamIsConnected();
        $service->shutdown();

echo "\nDONE \n";






    }
}
