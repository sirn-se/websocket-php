<?php

/**
 * Copyright (C) 2014-2026 Textalk and contributors.
 * This file is part of Websocket PHP and is free software under the ISC License.
 */

namespace WebSocket;

use InvalidArgumentException;
use Phrity\Http\HttpFactory;
use Phrity\Net\{
    Context,
    StreamCollection,
    StreamFactory,
    Uri
};
use Psr\Http\Message\{
    RequestInterface,
    ResponseInterface,
    UriInterface,
};
use Psr\Log\{
    LoggerAwareInterface,
    LoggerInterface,
};
use Stringable;
use Throwable;
use WebSocket\Exception\{
    BadUriException,
    ClientException,
    CloseException,
    ConnectionLevelInterface,
    ExceptionInterface,
    HandshakeException,
    MessageLevelInterface,
    ReconnectException,
};
use WebSocket\Http\DefaultHttpFactory;
use WebSocket\Message\Message;
use WebSocket\Middleware\MiddlewareInterface;
use WebSocket\Runtime\{
    Connections,
    IdentityInterface,
    Runner,
};
use WebSocket\Trait\{
    ConfigurationTrait,
    ListenerTrait,
    SendMethodsTrait,
    StringableTrait
};

/**
 * WebSocket\Client class.
 * Entry class for WebSocket client.
 */
class Client implements IdentityInterface, LoggerAwareInterface, Stringable
{
    use ConfigurationTrait;
    /** @use ListenerTrait<Client, Message> */
    use ListenerTrait;
    use SendMethodsTrait;
    use StringableTrait;

    private const SCOPE = 'client';

    // Settings
    /** @var array<string, string> $headers */
    private array $headers = [];

    // Internal resources
    private StreamFactory $streamFactory;
    private Uri $socketUri;
    private Connections $connections;
    /** @var array<MiddlewareInterface> $middlewares */
    private array $middlewares = [];
    private Runner $runner;
    private bool $running = false;
    private HttpFactory $httpFactory;
    /** @var non-empty-string $identity */
    private string $identity = 'client/<unconnected>';


    /* ---------- Magic methods ------------------------------------------------------------------------------------ */

    /**
     * @param UriInterface|string $uri A ws/wss-URI
     * @param Configuration|null $configuration
     * @param StreamFactory|null $streamFactory
     * @param Runner|null $runner
     */
    public function __construct(
        UriInterface|string $uri,
        Configuration|null $configuration = null,
        StreamFactory|null $streamFactory = null,
        HttpFactory|null $httpFactory = null,
        Runner|null $runner = null,
    ) {
        $this->socketUri = $this->parseUri($uri);
        $this->streamFactory = $streamFactory ?? new StreamFactory();
        $this->httpFactory = $httpFactory ?? new DefaultHttpFactory();
        $this->identity = "client/{$this->socketUri->getHost()}";
        $this->initConfiguration($configuration);
        $this->runner = $runner ?? new Runner($this->streamFactory);

        $this->connections = new Connections(true, false, $this->httpFactory, $this->configuration);
    }

    /**
     * Get string representation of instance.
     * @return string String representation
     */
    public function __toString(): string
    {
        return $this->stringable('%s', $this->connections->isEmpty() ? 'closed' : $this->socketUri->__toString());
    }


    /* ---------- Configuration ------------------------------------------------------------------------------------ */

    public function getIdentity(): string
    {
        return $this->identity;
    }

    /**
     * Set HTTP factory to use.
     * @param HttpFactory $httpFactory
     * @return self
     */
    public function setHttpFactory(HttpFactory $httpFactory): self
    {
        $this->httpFactory = $httpFactory;
        return $this;
    }

    /**
     * Set logger.
     * @param LoggerInterface $logger Logger implementation
     * @deprecated Will be removed in future version, set on Configuration instead
     */
    public function setLogger(LoggerInterface $logger): void
    {
        $this->configuration->setLogger($logger);
    }

    /**
     * Set timeout.
     * @param int<0, max>|float $timeout Timeout in seconds
     * @return self
     * @throws InvalidArgumentException If invalid timeout provided
     * @deprecated Will be removed in future version, set on Configuration instead
     */
    public function setTimeout(int|float $timeout): self
    {
        $this->configuration->setTimeout($timeout);
        return $this;
    }

    /**
     * Get timeout.
     * @return int<0, max>|float Timeout in seconds
     * @deprecated Will be removed in future version, get from Configuration instead
     */
    public function getTimeout(): int|float
    {
        return $this->configuration->getTimeout();
    }

    /**
     * Set frame size.
     * @param int<1, max> $frameSize Max frame payload size in bytes
     * @return self
     * @throws InvalidArgumentException If invalid frameSize provided
     * @deprecated Will be removed in future version, set on Configuration instead
     */
    public function setFrameSize(int $frameSize): self
    {
        $this->configuration->setFrameSize($frameSize);
        return $this;
    }

    /**
     * Get frame size.
     * @return int Frame size in bytes
     * @deprecated Will be removed in future version, get from Configuration instead
     */
    public function getFrameSize(): int
    {
        return $this->configuration->getFrameSize();
    }

    /**
     * Set connection persistence.
     * @param bool $persistent True for persistent connection.
     * @deprecated Will be removed in future version, set on Configuration instead
     * @return self
     */
    public function setPersistent(bool $persistent): self
    {
        $this->configuration->setPersistent($persistent);
        return $this;
    }

    /**
     * Set stream context.
     * @param Context $context Context
     * @see https://www.php.net/manual/en/context.php
     * @return self
     * @deprecated Will be removed in future version, set on Configuration instead
     */
    public function setContext(Context $context): self
    {
        $this->configuration->setContext($context);
        return $this;
    }

    /**
     * Get current stream context.
     * @return Context
     * @deprecated Will be removed in future version, get from Configuration instead
     */
    public function getContext(): Context
    {
        return $this->configuration->getContext();
    }

    /**
     * Add header for handshake.
     * @param string $name Header name
     * @param string $content Header content
     * @return self
     */
    public function addHeader(string $name, string $content): self
    {
        $this->headers[$name] = $content;
        return $this;
    }

    /**
     * Add a middleware.
     * @param MiddlewareInterface $middleware
     * @return self
     */
    public function addMiddleware(MiddlewareInterface $middleware): self
    {
        $this->middlewares[] = $middleware;
        $this->connections->walk(function (Connection $connection) use ($middleware) {
            $connection->addMiddleware($middleware);
        });
        return $this;
    }


    /* ---------- Messaging operations ----------------------------------------------------------------------------- */

    /**
     * Send message.
     * @template T of Message
     * @param T $message
     * @return T
     */
    public function send(Message $message): Message
    {
        return $this->connection()->pushMessage($message);
    }

    /**
     * Receive message.
     * Note that this operation will block reading.
     * @return Message
     */
    public function receive(): Message
    {
        return $this->connection()->pullMessage();
    }


    /* ---------- Listener operations ------------------------------------------------------------------------------ */

    /**
     * Start client listener.
     * @throws ExceptionInterface On high level error
     * @throws Throwable On low level error
     */
    public function start(int|float|null $timeout = null): void
    {
echo "---- start \n";
        // Check if running
        if ($this->running) {
            $this->configuration->getLogger()->warning("[{scope}] Client is already running", [
                'scope' => self::SCOPE,
                'client' => $this->identity,
            ]);
            return;
        }
        $this->running = true;
        $reconnect = false;
        $this->configuration->getLogger()->info("[{scope}] Client is running", [
            'scope' => self::SCOPE,
            'client' => $this->identity,
        ]);

        $connection = $this->connection();

        // Run handler
        while ($this->running) {
echo "---- running \n";
            try {
                // Run attached handlers on selected streams
                $this->runner->handle($timeout ?? $this->configuration->getTimeout());
/*
                if (!$connection->isConnected()) {
                    $this->running = false;
                }

                $connection->tick();
                $this->dispatch('tick', [$this]);
*/



            } catch (Throwable $e) {
                $this->disconnect();
                $this->running = false;
echo " # start 1 \n";
                // Crash it
                $this->configuration->getLogger()->error("[{scope}] {message}", [
                    'scope' => self::SCOPE,
                    'client' => $this->identity,
                    'connection' => $connection->getIdentity(),
                    'exception' => $e,
                    'message' => $e->getMessage(),
                ]);
                throw $e;
            }
            gc_collect_cycles(); // Collect garbage

            if ($reconnect && !$connection->isConnected()) {
                $reconnect = false;
                $this->running = true;
            }
        }
    }

    /**
     * Stop client listener (resumable).
     */
    public function stop(): void
    {
echo "---- stop \n";
        $this->running = false;
        $this->configuration->getLogger()->info("[{scope}] Client is stopped", [
            'scope' => self::SCOPE,
            'client' => $this->identity,
        ]);
    }

    /**
     * If client is running (accepting messages).
     * @return bool
     */
    public function isRunning(): bool
    {
        return $this->running;
    }


    /* ---------- Connection management ---------------------------------------------------------------------------- */

    /**
     * If Client has active connection.
     * @return bool True if active connection.
     */
    public function isConnected(): bool
    {
        $connection = $this->connections->first();
        return $connection && $connection->isConnected();
    }

    /**
     * If Client is readable.
     * @return bool
     */
    public function isReadable(): bool
    {
        $connection = $this->connections->first();
        return $connection && $connection->isReadable();
    }

    /**
     * If Client is writable.
     * @return bool
     */
    public function isWritable(): bool
    {
        $connection = $this->connections->first();
        return $connection && $connection->isWritable();
    }

    /**
     * Connect to server and perform upgrade.
     * @throws ClientException On failed connection
     */
private $reconnect = false;
    public function connect(): void
    {
echo "---- connect \n";
        $this->disconnect();
        $this->connections->reset();

        $hostUri = (new Uri())
            ->withScheme(match ($this->socketUri->getScheme()) {
                'ws', 'http' => 'tcp',
                'wss', 'https' => 'ssl',
                default => throw new ClientException('Invalid scheme on {uri}', uri: $this->socketUri)
            })
            ->withHost($this->socketUri->getHost(Uri::IDN_ENCODE))
            ->withPort($this->socketUri->getPort(Uri::REQUIRE_PORT));

        $stream = null;

        try {
            $client = $this->streamFactory->createSocketClient($hostUri, $this->configuration->getContext());
            $client->setPersistent($this->configuration->isPersistent());
            $client->setTimeout($this->configuration->getTimeout());
            $stream = $client->connect();
        } catch (Throwable $e) {
            $this->configuration->getLogger()->error("[{scope}] {message}", [
                'scope' => self::SCOPE,
                'client' => $this->identity,
                'exception' => $e,
                'message' => $e->getMessage(),
            ]);
            throw new ClientException('Could not connect to {uri}', previous: $e, uri: $hostUri);
        }
        $connection = $this->connections->create($stream, $hostUri->getScheme() === 'ssl');
        $this->connections->attach($connection);

        $this->runner->attach($connection, function (Runner $runner, Connection $connection) {
echo "---- onSelect \n";
            try {
                try {
                    // Read from connection
                    $message = $connection->pullMessage();
                    $this->dispatch($message->getOpcode(), [$this, $connection, $message]);
                    $this->dispatch('message', [$this, $connection, $message]);

                } catch (MessageLevelInterface $e) {
                    // Error, but keep connection open
                    $this->configuration->getLogger()->error("[{scope}] {message}", [
                        'scope' => self::SCOPE,
                        'client' => $this->identity,
                        'connection' => $connection->getIdentity(),
                        'exception' => $e,
                        'message' => $e->getMessage(),
                    ]);
                    $this->dispatch('error', [$this, $connection, $e]);
                } catch (ConnectionLevelInterface $e) {
                    // Error, disconnect connection
                    $this->disconnect();
                    $this->configuration->getLogger()->error("[{scope}] {message}", [
                        'scope' => self::SCOPE,
                        'client' => $this->identity,
                        'connection' => $connection->getIdentity(),
                        'exception' => $e,
                        'message' => $e->getMessage(),
                    ]);
                    $this->dispatch('error', [$this, $connection, $e]);
                }

                if (!$connection->isConnected()) {
                    $this->disconnect();
                    $this->running = false;
echo " # onselect 1 \n";
                }
                $connection->tick();
                $this->dispatch('tick', [$this]);
            } catch (CloseException $e) {
                // Close connection
                $connection->close($e->getCloseStatus(), $e->getMessage());
                $this->configuration->getLogger()->error("[{scope}] {message}", [
                    'scope' => self::SCOPE,
                    'client' => $this->identity,
                    'connection' => $connection->getIdentity(),
                    'exception' => $e,
                    'message' => $e->getMessage(),
                ]);
                $this->dispatch('error', [$this, $connection, $e]);
            } catch (ReconnectException $e) {
echo "--- ReconnectException \n";
                // Reconnect connection
                $this->reconnect = true;
                if ($uri = $e->getUri()) {
                    $this->socketUri = $uri;
                }
                $connection->close();
                $this->configuration->getLogger()->error("[{scope}] {message}", [
                    'scope' => self::SCOPE,
                    'client' => $this->identity,
                    'connection' => $connection->getIdentity(),
                    'exception' => $e,
                    'message' => $e->getMessage(),
                ]);
                $this->dispatch('error', [$this, $connection, $e]);
echo "--- ReconnectException done \n";
            } catch (ExceptionInterface $e) {
                $this->disconnect();
                $this->running = false;
echo " # onselect 2 \n";

                // Low-level error
                $this->configuration->getLogger()->error("[{scope}] {message}", [
                    'scope' => self::SCOPE,
                    'client' => $this->identity,
                    'connection' => $connection->getIdentity(),
                    'exception' => $e,
                    'message' => $e->getMessage(),
                ]);
                $this->dispatch('error', [$this, null, $e]);
            }
var_dump($this->reconnect);
            if ($this->reconnect && !$connection->isConnected()) {
echo "--- reconnect \n";
                $this->reconnect = false;
//                $this->running = true;
                var_dump($this->running);
            }
echo "---- onSelect done \n";
        }, $connection->getIdentity());

        foreach ($this->middlewares as $middleware) {
            $connection->addMiddleware($middleware);
        }

        if (!$this->isConnected()) {
            $this->configuration->getLogger()->error("[{scope}] Invalid stream on {uri}", [
                'scope' => self::SCOPE,
                'client' => $this->identity,
                'connection' => $connection->getIdentity(),
                'uri' => $hostUri,
            ]);
            throw new ClientException('Invalid stream on {uri}', uri: $hostUri);
        }
        try {
            if (!$this->configuration->isPersistent() || $stream->tell() == 0) {
                /** @throws ReconnectException */
                $response = $this->performHandshake($this->socketUri, $connection);
            }
        } catch (ReconnectException $e) {
            $this->configuration->getLogger()->info("[{scope}] {message}", [
                'scope' => self::SCOPE,
                'client' => $this->identity,
                'connection' => $connection->getIdentity(),
                'exception' => $e,
                'message' => $e->getMessage(),
            ]);
            if ($uri = $e->getUri()) {
                $this->socketUri = $uri;
            }
            $this->connect();
            return;
        }
        $this->configuration->getLogger()->info("[{scope}] Client connected to {uri}", [
            'scope' => self::SCOPE,
            'client' => $this->identity,
            'connection' => $connection->getIdentity(),
            'uri' => $this->socketUri,
        ]);
        $this->dispatch('handshake', [
            $this,
            $connection,
            $connection->getHandshakeRequest(),
            $connection->getHandshakeResponse(),
        ]);
        $this->dispatch('connect', [$this, $connection, $connection->getHandshakeResponse()]);
    }

    /**
     * Disconnect from server.
     */
    public function disconnect(): void
    {
        $connection = $this->connections->first();
        if ($connection === null) {
            return;
        }
        $this->runner->detach($connection->getIdentity());
        $this->connections->detach($connection->getIdentity());
        if ($connection->isConnected()) {
            $connection->disconnect();
        }
        $this->configuration->getLogger()->info("[{scope}] Client disconnected", [
            'scope' => self::SCOPE,
            'client' => $this->identity,
            'connection' => $connection->getIdentity(),
        ]);
        $this->dispatch('disconnect', [$this, $connection]);
    }


    /* ---------- Connection wrapper methods ----------------------------------------------------------------------- */

    /**
     * Get name of local socket, or null if not connected.
     * @return string|null
     */
    public function getName(): string|null
    {
        $connection = $this->connections->first();
        return $connection && $this->isConnected() ? $connection->getName() : null;
    }

    /**
     * Get name of remote socket, or null if not connected.
     * @return string|null
     */
    public function getRemoteName(): string|null
    {
        $connection = $this->connections->first();
        return $connection && $this->isConnected() ? $connection->getRemoteName() : null;
    }

    /**
     * Get Response for handshake procedure.
     * @return ResponseInterface|null Handshake.
     */
    public function getHandshakeResponse(): ResponseInterface|null
    {
        $connection = $this->connections->first();
        return $connection ? $connection->getHandshakeResponse() : null;
    }


    /* ---------- Internal helper methods -------------------------------------------------------------------------- */

    /**
     * Perform upgrade handshake on new connections.
     * @throws HandshakeException On failed handshake
     */
    protected function performHandshake(Uri $uri, Connection $connection): ResponseInterface
    {
        // Generate the WebSocket key.
        $key = $this->generateKey();

        $request = $this->httpFactory->createRequest('GET', $uri);

        $request = $request
            ->withHeader('User-Agent', 'websocket-client-php')
            ->withHeader('Connection', 'Upgrade')
            ->withHeader('Upgrade', 'websocket')
            ->withHeader('Sec-WebSocket-Key', $key)
            ->withHeader('Sec-WebSocket-Version', '13');

        // Handle basic authentication.
        if ($userinfo = $uri->getUserInfo(Uri::URI_DECODE)) {
            $request = $request->withHeader('Authorization', 'Basic ' . base64_encode($userinfo));
        }

        // Add and override with headers.
        foreach ($this->headers as $name => $content) {
            $request = $request->withHeader($name, $content);
        }

        try {
            /** @var RequestInterface */
            $request = $connection->pushHttp($request);
            /** @var ResponseInterface */
            $response = $connection->pullHttp();
            if ($response->getStatusCode() != 101) {
                throw new HandshakeException(
                    'Invalid status code {response.statusCode}',
                    request: $request,
                    response: $response,
                );
            }

            $upgradeHeader = trim($response->getHeaderLine('Upgrade'));
            if (strtolower($upgradeHeader) != 'websocket') {
                throw new HandshakeException(
                    'Connection to {request.uri} failed: Invalid Upgrade header "{header}"',
                    request: $request,
                    response: $response,
                    header: $upgradeHeader,
                );
            }
            $connectionHeader = trim($response->getHeaderLine('Connection'));
            if (!str_contains(strtolower($connectionHeader), 'upgrade')) {
                throw new HandshakeException(
                    'Connection to {request.uri} failed: Invalid Connection header "{header}"',
                    request: $request,
                    response: $response,
                    header: $connectionHeader,
                );
            }

            if (empty($response->getHeaderLine('Sec-WebSocket-Accept'))) {
                throw new HandshakeException(
                    'Connection to {request.uri} failed: Invalid upgrade response',
                    request: $request,
                    response: $response,
                );
            }

            $responseKey = trim($response->getHeaderLine('Sec-WebSocket-Accept'));
            $expectedKey = base64_encode(
                pack('H*', sha1($key . Constant::GUID))
            );

            if ($responseKey !== $expectedKey) {
                throw new HandshakeException(
                    'Server sent bad upgrade response',
                    request: $request,
                    response: $response,
                );
            }
        } catch (HandshakeException $e) {
            $this->configuration->getLogger()->error("[{scope}] {message}", [
                'scope' => self::SCOPE,
                'client' => $this->identity,
                'connection' => $connection->getIdentity(),
                'exception' => $e,
                'message' => $e->getMessage(),
            ]);
            throw $e;
        }

        $this->configuration->getLogger()->debug("[{scope}] Handshake on {path}", [
            'scope' => self::SCOPE,
            'client' => $this->identity,
            'connection' => $connection->getIdentity(),
            'path' => $uri->getPath(),
        ]);

        $connection->setHandshakeRequest($request);
        $connection->setHandshakeResponse($response);

        return $response;
    }

    /**
     * Generate a random string for WebSocket key.
     * @return string Random string
     */
    protected function generateKey(): string
    {
        // Randomly selected 16-byte value (RFC 6455, section 4.1)
        return base64_encode(random_bytes(16));
    }

    /**
     * Ensure URI instance to use in client.
     * @param UriInterface|string $uri A ws/wss-URI
     * @return Uri
     * @throws BadUriException On invalid URI
     */
    protected function parseUri(UriInterface|string $uri): Uri
    {
        try {
            if ($uri instanceof Uri) {
                $uriInstance = $uri;
            } elseif ($uri instanceof UriInterface) {
                $uriInstance = new Uri("{$uri}");
            } else {
                $uriInstance = new Uri($uri);
            }
        } catch (InvalidArgumentException $e) {
            throw new BadUriException('Invalid URI: "{uri}" provided', uri: $uri);
        }

        if (!in_array($uriInstance->getScheme(), ['ws', 'wss'])) {
            throw new BadUriException('Invalid URI scheme: "{uri.scheme}", must be "ws" or "wss"', uri: $uriInstance);
        }
        if (!$uriInstance->getHost()) {
            throw new BadUriException('Invalid URI host: "{uri.host}"', uri: $uriInstance);
        }
        return $uriInstance->withPath($uriInstance->getPath(), Uri::ABSOLUTE_PATH | Uri::NORMALIZE_PATH);
    }

    protected function connection(): Connection
    {
        if (!$this->isConnected()) {
            $this->connect();
        }
        /** @var Connection $connection */
        $connection = $this->connections->first();
        return $connection;
    }
}
