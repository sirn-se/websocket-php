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
    SocketServer,
    SocketStream,
    StreamCollection,
    StreamContainerInterface,
    StreamException,
    StreamFactory,
    StreamInterface,
    Uri
};
use Psr\Http\Message\{
    ResponseInterface,
    ServerRequestInterface,
};
use Psr\Log\{
    LoggerAwareInterface,
    LoggerInterface,
};
use Stringable;
use Throwable;
use WebSocket\Exception\{
    CloseException,
    ConnectionFailureException,
    ConnectionLevelInterface,
    ExceptionInterface,
    HandshakeException,
    MessageLevelInterface,
    ServerException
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
 * WebSocket\Service class.
 * Entry class for WebSocket service runner.
 */
class Service implements LoggerAwareInterface, Stringable
{
    use ConfigurationTrait;
    /** @use ListenerTrait<Server, Message> */
    use ListenerTrait;
    use SendMethodsTrait;
    use StringableTrait;

    private const SCOPE = 'service';

    // Internal resources
    private StreamFactory $streamFactory;
    private SocketServer|null $server = null;
    private Runner $runner;

    private bool $running = false;
    /** @var array<MiddlewareInterface> $middlewares */
    private array $middlewares = [];
    private HttpFactory $httpFactory;


    private array $clients = [];


    /* ---------- Magic methods ------------------------------------------------------------------------------------ */

    /**
     * @param Configuration|null $configuration
     * @param StreamFactory|null $streamFactory
     * @param HttpFactory|null $httpFactory
     * @param Runner|null $runner
     */
    public function __construct(
        Configuration|null $configuration = null,
        StreamFactory|null $streamFactory = null,
        HttpFactory|null $httpFactory = null,
        Runner|null $runner = null,
    ) {
        $this->streamFactory = $streamFactory ?? new StreamFactory();
        $this->httpFactory = $httpFactory ?? new DefaultHttpFactory();
        $this->initConfiguration($configuration);
        $this->runner = $runner ?? new Runner($this->streamFactory);
    }

    /**
     * Get string representation of instance.
     * @return string String representation
     */
    public function __toString(): string
    {
        return $this->stringable();
    }


    /* ---------- Service creators --------------------------------------------------------------------------------- */

    public function addClient(
        UriInterface|string $uri,
    ): Client {
        $client = new Client(
            $uri,
            $this->configuration,
            $this->streamFactory,
            $this->httpFactory,
            $this->runner,
        );
        $this->clients[] = $client;
        $this->configuration->getLogger()->info('[{scope}] Add {client} to service', [
            'scope' => self::SCOPE,
            'client' => $client->getIdentity(),
        ]);
        return $client;
    }

    public function removeClient(Client $client, bool $close = false): void
    {
        $index = array_search($client, $this->clients, true);
        unset($this->clients[$index]);
        if ($close && $client->isConnected()) {
            $client->close();
        }
        $this->configuration->getLogger()->info('[{scope}] Remove {client} from service', [
            'scope' => self::SCOPE,
            'client' => $client->getIdentity(),
        ]);
    }



    /* ---------- Configuration ------------------------------------------------------------------------------------ */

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
     * @param int<1, max> $frameSize Frame size in bytes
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


    /* ---------- Listener operations ------------------------------------------------------------------------------ */

    /**
     * Start service listener.
     * @throws Throwable On low level error
     */
    public function start(int|float|null $timeout = null): void
    {
echo "+++ start \n";
        // Check if running
        if ($this->running) {
            $this->configuration->getLogger()->warning("[{scope}] Service is already running", [
                'scope' => self::SCOPE,
            ]);
            return;
        }
        foreach ($this->clients as $client) {
            if (!$client->isConnected()) {
                $client->connect();
            }
        }

        $this->running = true;
        $this->configuration->getLogger()->info("[{scope}] Service is running", [
            'scope' => self::SCOPE,
        ]);

//        $connection = $this->connection();

        // Run handler
        while ($this->running) {
echo count($this->clients) ." +++ running \n";

            try {
                // Run attached handlers on selected streams
                $this->runner->handle($timeout ?? $this->configuration->getTimeout());
                $this->dispatch('tick', [$this]);

            } catch (Throwable $e) {
                $this->disconnect();
                $this->running = false;

                // Crash it
                $this->configuration->getLogger()->error("[{scope}] {message}", [
                    'scope' => self::SCOPE,
                    'exception' => $e,
                    'message' => $e->getMessage(),
                ]);
                throw $e;
            }
            gc_collect_cycles(); // Collect garbage
            if (empty($this->clients)) {
                $this->stop();
            }
        }
    }

    /**
     * Stop service listener (resumable).
     */
    public function stop(): void
    {
        $this->running = false;
        $this->configuration->getLogger()->info("[{scope}] Service is stopped", [
            'scope' => self::SCOPE,
        ]);
    }

    /**
     * If service is running (accepting connections and messages).
     * @return bool
     */
    public function isRunning(): bool
    {
        return $this->running;
    }


    /* ---------- Connection management ---------------------------------------------------------------------------- */

    /**
     * Orderly shutdown of server.
     * @param int<0, 4999> $closeStatus Default is 1001 "Going away"
     */
    public function shutdown(int $closeStatus = 1001): void
    {
        $this->configuration->getLogger()->info("[{scope}] Shutting down", [
            'scope' => self::SCOPE,
        ]);
        foreach ($this->clients as $client) {
            $this->removeClient($client, true);
        }
    }

    /**
     * Disconnect all connections and stop server.
     */
    public function disconnect(): void
    {
        $this->running = false;
        foreach ($this->clients as $client) {
            $client->disconnect();
        }
        $this->clients = [];
        $this->configuration->getLogger()->info("[{scope}] Service disconnected", [
            'scope' => self::SCOPE,
        ]);
    }


    /* ---------- Internal helper methods -------------------------------------------------------------------------- */
}
