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
    private HttpFactory $httpFactory;
    private Runner $runner;

    private bool $running = false;
    /** @var array<MiddlewareInterface> $middlewares */
    private array $middlewares = [];
    /** @var array<Client> $clients */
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
        $this->initConfiguration($configuration);
        $this->streamFactory = $streamFactory ?? new StreamFactory();
        $this->httpFactory = $httpFactory ?? new DefaultHttpFactory();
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

    /**
     * Create client and add to service.
     */
    public function addClient(UriInterface|string $uri): Client
    {
        $client = new Client(
            $uri,
            $this->configuration,
            $this->streamFactory,
            $this->httpFactory,
            $this->runner,
        );
        foreach ($this->middlewares as $middleware) {
            $client->addMiddleware($middleware);
        }
        $this->clients[] = $client;
        $this->configuration->getLogger()->info('[{scope}] Added {client} to service', [
            'scope' => self::SCOPE,
            'client' => $client->getIdentity(),
        ]);
        return $client;
    }

    /**
     * Close client and remove from service.
     * @param int<0, 4999> $closeStatus Default is 1001 "Going away"
     */
    public function removeClient(Client $client, int $closeStatus = 1001): void
    {
echo "remove $client \n";
        $index = array_search($client, $this->clients, true);
        if ($index === false) {
            return;
        }
        unset($this->clients[$index]);
        if ($client->isConnected()) {
            $client->close($closeStatus);
        }
        $this->configuration->getLogger()->info('[{scope}] Removed {client} from service', [
            'scope' => self::SCOPE,
            'client' => $client->getIdentity(),
            'client' => $closeStatus,
        ]);
    }


    /* ---------- Configuration ------------------------------------------------------------------------------------ */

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
     * Add a middleware.
     * @param MiddlewareInterface $middleware
     * @return self
     */
    public function addMiddleware(MiddlewareInterface $middleware): self
    {
        $this->middlewares[] = $middleware;
        array_walk($this->clients, function (Client $client) use ($middleware) {
            $client->addMiddleware($middleware);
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

        $this->running = true;
        $this->configuration->getLogger()->info("[{scope}] Service is running", [
            'scope' => self::SCOPE,
        ]);

        foreach ($this->clients as $client) {
            if (!$client->isConnected()) {
echo " -- connect $client ".json_encode($this->isRunning())."\n";
                $client->connect();
echo " -- connected $client \n";
            }
        }



        // Run handler
        while ($this->running) {
echo count($this->clients) ." +++ running \n";

            try {
echo " -- handling \n";
                // Run attached handlers on selected streams
                $this->runner->handle($timeout ?? $this->configuration->getTimeout());
                $this->dispatch('tick', [$this]);
echo " -- handled \n";

            } catch (Throwable $e) {
echo " -- error \n";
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
echo "+++ stop \n";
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
            $this->removeClient($client, $closeStatus);
        }
        $this->start();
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

    public function getClientCount(): int
    {
        return count($this->clients);
    }
}
