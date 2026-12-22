<?php

declare(strict_types=1);

/*
 * This file is part of the Neo4j PHP Client and Driver package.
 *
 * (c) Nagels <https://nagels.tech>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Laudis\Neo4j\Bolt;

use Bolt\enum\ServerState;
use Bolt\enum\Signature;
use Bolt\error\BoltException;
use Bolt\error\ConnectException as BoltConnectException;
use Bolt\protocol\Response;
use Bolt\protocol\V4_4;
use Bolt\protocol\V5;
use Bolt\protocol\V5_1;
use Bolt\protocol\V5_2;
use Bolt\protocol\V5_3;
use Bolt\protocol\V5_4;
use Bolt\protocol\V5_6;
use Bolt\protocol\V5_7;
use Bolt\protocol\V5_8;
use Bolt\protocol\V6;
use Exception;
use Laudis\Neo4j\Bolt\Messages\BoltTelemetryMessage;
use Laudis\Neo4j\Common\ConnectionConfiguration;
use Laudis\Neo4j\Common\MonotonicClock;
use Laudis\Neo4j\Common\Neo4jLogger;
use Laudis\Neo4j\Contracts\AuthenticateInterface;
use Laudis\Neo4j\Contracts\ConnectionInterface;
use Laudis\Neo4j\Databags\BookmarkHolder;
use Laudis\Neo4j\Databags\DatabaseInfo;
use Laudis\Neo4j\Databags\DriverConfiguration;
use Laudis\Neo4j\Enum\AccessMode;
use Laudis\Neo4j\Enum\ConnectionProtocol;
use Laudis\Neo4j\Exception\Neo4jException;
use Laudis\Neo4j\Formatter\SummarizedResultFormatter;
use Psr\Http\Message\UriInterface;
use Psr\Log\LogLevel;
use Throwable;
use Traversable;
use WeakReference;

/**
 * @implements ConnectionInterface<array{0: V4_4|V5|V5_1|V5_2|V5_3|V5_4|V5_6|V5_7|V5_8|V6|null, 1: Connection}>
 *
 * @psalm-import-type BoltMeta from SummarizedResultFormatter
 */
class BoltConnection implements ConnectionInterface
{
    private BoltMessageFactory $messageFactory;

    /**
     * @note We are using references to "subscribed results" to maintain backwards compatibility and try and strike
     *       a balance between performance and ease of use.
     *       The connection will discard or pull the results depending on the server state transition. This way end
     *       users don't have to worry about consuming result sets, it will all happen behind te scenes. There are some
     *       edge cases where the result set will be pulled or discarded when it is not strictly necessary, and we
     *       should introduce a "manual" mode later down the road to allow the end users to optimise the result
     *       consumption themselves.
     *       A great moment to do this would be when neo4j 5 is released as it will presumably allow us to do more
     *       stuff with PULL and DISCARD messages.
     *
     * @var list<WeakReference<BoltResult>>
     */
    private array $subscribedResults = [];

    private ?float $recvTimeoutHint = null;

    private ?float $originalTimeout = null;

    private bool $clientTelemetryEnabled = true;

    private bool $serverTelemetryEnabled = false;

    /** @var array<int, true> */
    private array $sentTelemetryApis = [];

    private int $messagesInPipeline = 0;

    private float $lastUsedTimestamp = 0.0;

    private readonly MonotonicClock $clock;

    /**
     * @return array{0: V4_4|V5|V5_1|V5_2|V5_3|V5_4|V5_6|V5_7|V5_8|V6|null, 1: Connection}
     */
    public function getImplementation(): array
    {
        return [$this->boltProtocol, $this->connection];
    }

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private V4_4|V5|V5_1|V5_2|V5_3|V5_4|V5_6|V5_7|V5_8|V6|null $boltProtocol,
        private readonly Connection $connection,
        private readonly AuthenticateInterface $auth,
        private readonly string $userAgent,
        /** @psalm-readonly */
        private readonly ConnectionConfiguration $config,
        private readonly ?Neo4jLogger $logger,
        private readonly float $defaultRecvTimeout = DriverConfiguration::DEFAULT_SOCKET_TIMEOUT,
        ?MonotonicClock $clock = null,
    ) {
        $this->clock = $clock ?? new MonotonicClock();
        $this->messageFactory = new BoltMessageFactory($this, $this->logger);
    }

    public function getEncryptionLevel(): string
    {
        return $this->connection->getEncryptionLevel();
    }

    /**
     * @psalm-mutation-free
     */
    public function getServerAgent(): string
    {
        return $this->config->getServerAgent();
    }

    /**
     * @psalm-mutation-free
     */
    public function getServerVersion(): string
    {
        return explode('/', $this->getServerAgent())[1] ?? '';
    }

    /**
     * @psalm-mutation-free
     */
    public function getServerAddress(): UriInterface
    {
        return $this->config->getServerAddress();
    }

    /**
     * @psalm-mutation-free
     */
    public function getProtocol(): ConnectionProtocol
    {
        return $this->config->getProtocol();
    }

    /**
     * @psalm-mutation-free
     */
    public function isBoltUtcPatchNegotiated(): bool
    {
        return $this->config->isBoltUtcPatchNegotiated();
    }

    /**
     * @psalm-mutation-free
     *
     * @return array<string, string>
     */
    public function getRoutingContext(): array
    {
        return $this->config->getRoutingContext();
    }

    /**
     * @psalm-mutation-free
     */
    public function getAccessMode(): ?AccessMode
    {
        return $this->config->getAccessMode();
    }

    /**
     * @psalm-mutation-free
     */
    public function getDatabaseInfo(): ?DatabaseInfo
    {
        return $this->config->getDatabaseInfo();
    }

    public function getAuthentication(): AuthenticateInterface
    {
        return $this->auth;
    }

    public function isOpen(): bool
    {
        if (!isset($this->boltProtocol)) {
            return false;
        }

        return !in_array(
            $this->protocol()->serverState,
            [ServerState::DISCONNECTED, ServerState::DEFUNCT],
            true
        );
    }

    /**
     * Marks the connection as recently used (for pool liveness checks).
     */
    public function touch(): void
    {
        $this->lastUsedTimestamp = $this->clock->now();
    }

    /**
     * Seconds since the connection was last successfully used.
     */
    public function getIdleTimeSeconds(): float
    {
        return $this->clock->now() - $this->lastUsedTimestamp;
    }

    public function isStreaming(): bool
    {
        return in_array(
            $this->protocol()->serverState,
            [ServerState::STREAMING, ServerState::TX_STREAMING],
            true
        );
    }

    public function setTimeout(float $timeout): void
    {
        // Only set timeout if connection is still open
        // This prevents errors when trying to set timeout on a closed socket
        // Connection::setTimeout swallows errors on closed connections (cleanup scenario)
        if ($this->isOpen()) {
            $this->connection->setTimeout($timeout);
        }
    }

    public function getTimeout(): float
    {
        return $this->connection->getTimeout();
    }

    public function consumeResults(): void
    {
        $this->logger?->log(LogLevel::DEBUG, 'Consuming results');
        if (!$this->isStreaming()) {
            $this->subscribedResults = [];

            return;
        }

        foreach ($this->subscribedResults as $result) {
            $result->get()?->buffer();
        }

        $this->subscribedResults = [];
    }

    /**
     * Resets the connection.
     *
     * Any of the preconditioned states are: 'READY', 'STREAMING', 'TX_READY', 'TX_STREAMING', 'FAILED', 'INTERRUPTED'.
     * Sends signal: 'INTERRUPT'
     */
    public function reset(): void
    {
        $this->messageFactory->createResetMessage()->send();
        $response = $this->getProtocolResponseWithTimeout();
        $this->handleResponse($response);
        $this->subscribedResults = [];
    }

    /**
     * Begins a transaction.
     *
     * Any of the preconditioned states are: 'READY', 'INTERRUPTED'.
     *
     * @param iterable<string, scalar|array|null>|null $txMetaData
     */
    public function begin(?string $database, ?float $timeout, BookmarkHolder $holder, ?iterable $txMetaData, ?AccessMode $mode = null): void
    {
        $this->consumeResults(); // todo - move this before sending telemetry

        $extra = $this->buildRunExtra($database, $timeout, $holder, $mode, $txMetaData);
        $this->messageFactory->createBeginMessage($extra)->send();
        ++$this->messagesInPipeline;

        while ($this->messagesInPipeline > 0) {
            $response = $this->getProtocolResponseWithTimeout();
            --$this->messagesInPipeline;
            $this->handleResponse($response);
        }
    }

    /**
     * Discards a result.
     *
     * Any of the preconditioned states are: 'STREAMING', 'TX_STREAMING', 'FAILED', 'INTERRUPTED'.
     */
    public function discard(?int $qid): void
    {
        $extra = $this->buildResultExtra(null, $qid);

        $message = $this->messageFactory->createDiscardMessage($extra);
        $response = $message->send()->getResponse();
        $this->handleResponse($response);
    }

    /**
     * Runs a query/statement.
     *
     * Any of the preconditioned states are: 'STREAMING', 'TX_STREAMING', 'FAILED', 'INTERRUPTED'.
     *
     * @return BoltMeta
     */
    public function run(
        string $text,
        array $parameters,
        ?string $database,
        ?float $timeout,
        ?BookmarkHolder $holder,
        ?AccessMode $mode,
        ?iterable $tsxMetadata,
        TelemetryAPIEnum $api,
    ): array {
        $this->sendTelemetryIfNeeded($api);
        $extra = $this->buildRunExtra($database, $timeout, $holder, $mode, $tsxMetadata);
        $this->messageFactory->createRunMessage($text, $parameters, $extra)->send();
        ++$this->messagesInPipeline;

        do {
            $response = $this->getProtocolResponseWithTimeout();
            --$this->messagesInPipeline;
            $this->handleResponse($response);
        } while ($this->messagesInPipeline > 0);

        /** @var BoltMeta */
        return $response->content;
    }

    /**
     * Rolls back a transaction.
     *
     * Any of the preconditioned states are: 'TX_READY', 'INTERRUPTED'.
     */
    public function rollback(): void
    {
        $this->consumeResults();

        $message = $this->messageFactory->createRollbackMessage();
        $response = $message->send()->getResponse();
        $this->handleResponse($response);
    }

    public function protocol(): V4_4|V5|V5_1|V5_2|V5_3|V5_4|V5_6|V5_7|V5_8|V6
    {
        if (!isset($this->boltProtocol)) {
            throw new Exception('Connection is closed');
        }

        return $this->boltProtocol;
    }

    /**
     * Pulls a result set.
     *
     * Any of the preconditioned states are: 'TX_READY', 'INTERRUPTED'.
     */
    public function pull(?int $qid, ?int $fetchSize): PullResult
    {
        $extra = $this->buildResultExtra($fetchSize, $qid);

        /** @var list<array<array-key, mixed>> $tbr */
        $tbr = [];
        $message = $this->messageFactory->createPullMessage($extra);

        try {
            // Apply timeout before iterating to ensure disconnects are detected
            $this->applyRecvTimeoutTemporarily();

            // If no timeout hint is set, apply a default timeout to prevent hanging on disconnect.
            if ($this->originalTimeout === null && $this->recvTimeoutHint === null) {
                $this->originalTimeout = $this->connection->getTimeout();
                $this->connection->setTimeout($this->defaultRecvTimeout);
            }

            foreach ($message->send()->getResponses() as $response) {
                if ($response->signature === Signature::FAILURE) {
                    $this->logger?->log(LogLevel::ERROR, 'FAILURE', $response->content);
                    $this->subscribedResults = [];
                    $failure = Neo4jException::fromBoltResponse($response);
                    if ($tbr !== []) {
                        $this->reset();

                        return PullResult::withDeferredFailure($tbr, $failure);
                    }

                    throw $failure;
                }

                $tbr[] = $response->content;
            }

            $this->restoreOriginalTimeout();

            if ($tbr === []) {
                throw new Exception('PULL returned no responses');
            }

            return PullResult::complete($tbr);
        } catch (Throwable $e) {
            $this->restoreOriginalTimeout();
            // If we've received some records before the disconnect, return them so first next() succeeds.
            // Second next() must pull again and fail with a connection error (TestKit exit_after_record scripts).
            // Do not append []: BoltResult treats trailing empty SUCCESS as stream completion, so the iterator
            // would stop cleanly instead of surfacing the disconnect. A synthetic has_more:true means "not done".
            if ($tbr !== []) {
                $tbr[] = ['has_more' => true];

                return PullResult::complete($tbr);
            }
            throw $e;
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    public function close(): void
    {
        // Graceful cleanup: GOODBYE/DISCARD may fail if connection already broken.
        // Only catch network/connection failures - if connection is broken we can't send anyway.
        // Other exceptions (Neo4jException, TypeError, etc.) should propagate.
        try {
            if ($this->isOpen()) {
                if ($this->isStreaming()) {
                    $this->discardUnconsumedResults();
                }

                $message = $this->messageFactory->createGoodbyeMessage();
                $message->send();

                unset($this->boltProtocol); // has to be set to null as the sockets don't recover nicely contrary to what the underlying code might lead you to believe;
            }
        } catch (BoltConnectException $e) {
            $this->logger?->log(LogLevel::WARNING, 'Failed to close connection gracefully', [
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Invalidates the connection without sending GOODBYE message.
     *
     * This method closes the Bolt protocol and socket connection WITHOUT
     * sending a GOODBYE message, which is essential when handling timeout
     * exceptions or when the connection is already broken. Sending GOODBYE
     * on a broken connection can interfere with the server's expected
     * message sequence.
     */
    public function invalidate(): void
    {
        $this->subscribedResults = [];
        unset($this->boltProtocol);
        // Connection::disconnect() is already idempotent.
        $this->connection->disconnect();
    }

    private function buildRunExtra(?string $database, ?float $timeout, ?BookmarkHolder $holder, ?AccessMode $mode, ?iterable $metadata): array
    {
        $extra = [];
        if ($database !== null) {
            $extra['db'] = $database;
        }
        if ($timeout !== null) {
            $extra['tx_timeout'] = (int) ($timeout * 1000);
        }

        if ($holder && !$holder->getBookmark()->isEmpty()) {
            $extra['bookmarks'] = $holder->getBookmark()->values();
        }

        // Bolt defaults to write, so omit mode for write/null. Only send mode for
        // explicit read transactions (matches official drivers / TestKit stubs).
        // Previously this also sent mode: 'w' for writes; that was redundant.
        if ($mode !== null && AccessMode::READ() === $mode) {
            $extra['mode'] = 'r';
        }

        if ($metadata !== null) {
            $metadataArray = $metadata instanceof Traversable ? iterator_to_array($metadata) : $metadata;
            if (count($metadataArray) > 0) {
                $extra['tx_metadata'] = $metadataArray;
            }
        }

        return $extra;
    }

    private function buildResultExtra(?int $fetchSize, ?int $qid): array
    {
        $extra = [];
        if ($fetchSize !== null) {
            $extra['n'] = $fetchSize;
        }

        if ($qid !== null && $qid >= 0) {
            $extra['qid'] = $qid;
        }

        return $extra;
    }

    public function getServerState(): string
    {
        if (!isset($this->boltProtocol)) {
            return ServerState::DISCONNECTED->name;
        }

        return $this->protocol()->serverState->name;
    }

    public function subscribeResult(BoltResult $result): void
    {
        $this->subscribedResults[] = WeakReference::create($result);
    }

    public function getUserAgent(): string
    {
        return $this->userAgent;
    }

    public function handleResponse(Response $response): void
    {
        $this->assertNoFailure($response);

        $this->touch();
    }

    /**
     * Discard unconsumed results - sends DISCARD to server for each subscribed result.
     * Try-catch prevents DISCARD failures from breaking cleanup chain in Session.close().
     */
    public function discardUnconsumedResults(): void
    {
        if ($this->isOpen() && in_array($this->protocol()->serverState, [ServerState::STREAMING, ServerState::TX_STREAMING], true)) {
            $this->logger?->log(LogLevel::DEBUG, 'Discarding unconsumed results');

            $this->subscribedResults = array_values(array_filter(
                $this->subscribedResults,
                static fn (WeakReference $ref): bool => $ref->get() !== null
            ));

            if (!empty($this->subscribedResults)) {
                try {
                    $this->discard(null);
                    $this->logger?->log(LogLevel::DEBUG, 'Sent DISCARD ALL for unconsumed results');
                } catch (BoltConnectException $e) {
                    // Connection already broken - can't send DISCARD. Log and continue cleanup.
                    $this->logger?->log(LogLevel::ERROR, 'Failed to discard results', [
                        'exception' => $e->getMessage(),
                    ]);
                }
            }

            $this->subscribedResults = [];
        }
    }

    /**
     * Reads the next pipelined Bolt response with recv_timeout hint applied.
     */
    private function getProtocolResponseWithTimeout(): Response
    {
        $this->applyRecvTimeoutTemporarily();

        if ($this->recvTimeoutHint === null && $this->originalTimeout === null) {
            $this->setOriginalTimeout($this->getTimeout());
            $this->setTimeout($this->defaultRecvTimeout);
        }

        try {
            $response = $this->protocol()->getResponse();
        } catch (BoltException $e) {
            $this->restoreOriginalTimeout();
            $this->invalidate();

            throw $e;
        } catch (Throwable $e) {
            $this->restoreOriginalTimeout();
            if ($this->isTimeoutException($e) || $this->isSocketException($e)) {
                $this->invalidate();
            }

            throw $e;
        }

        $this->restoreOriginalTimeout();

        return $response;
    }

    private function isTimeoutException(Throwable $e): bool
    {
        $message = strtolower($e->getMessage());

        return str_contains($message, 'timeout') || str_contains($message, 'time out');
    }

    private function isSocketException(Throwable $e): bool
    {
        if ($e instanceof BoltException) {
            return true;
        }

        $message = strtolower($e->getMessage());

        return str_contains($message, 'broken pipe')
            || str_contains($message, 'connection reset')
            || str_contains($message, 'connection refused')
            || str_contains($message, 'connection closed')
            || str_contains($message, 'interrupted system call')
            || str_contains($message, 'i/o error')
            || str_contains($message, 'network read incomplete')
            || str_contains($message, 'network write incomplete')
            || str_contains($message, 'broken');
    }

    public function setRecvTimeoutHint(?float $timeout): void
    {
        $this->recvTimeoutHint = $timeout;
    }

    public function getRecvTimeoutHint(): ?float
    {
        return $this->recvTimeoutHint;
    }

    public function applyRecvTimeoutTemporarily(): void
    {
        if ($this->recvTimeoutHint !== null && $this->originalTimeout === null) {
            $this->originalTimeout = $this->connection->getTimeout();
            $this->connection->setTimeout($this->recvTimeoutHint);
        }
    }

    public function restoreOriginalTimeout(): void
    {
        if ($this->originalTimeout !== null) {
            $this->connection->setTimeout($this->originalTimeout);
            $this->originalTimeout = null;
        }
    }

    public function getOriginalTimeout(): ?float
    {
        return $this->originalTimeout;
    }

    public function getDefaultRecvTimeout(): float
    {
        return $this->defaultRecvTimeout;
    }

    public function setOriginalTimeout(?float $timeout): void
    {
        $this->originalTimeout = $timeout;
    }

    public function configureTelemetry(bool $clientTelemetryEnabled, bool $serverTelemetryEnabled): void
    {
        $this->clientTelemetryEnabled = $clientTelemetryEnabled;
        $this->serverTelemetryEnabled = $serverTelemetryEnabled;
    }

    public function sendTelemetryIfNeeded(TelemetryAPIEnum $api): void
    {
        if (!$this->clientTelemetryEnabled || !$this->serverTelemetryEnabled) {
            return;
        }

        if (array_key_exists($api->value, $this->sentTelemetryApis)) {
            return;
        }

        if (!$this->supportsTelemetry()) {
            return;
        }

        if (!in_array($this->protocol()->serverState, [ServerState::READY, ServerState::TX_READY])) {
            return;
        }

        $message = new BoltTelemetryMessage($this, $api, $this->logger);
        $message->send(); // telemetry messages don't wait for a response to reduce latency. We pipeline this message
        // with the message that triggered the telemetry (RUN & BEGIN)

        $this->sentTelemetryApis[$api->value] = true;
        ++$this->messagesInPipeline;
    }

    /**
     * TELEMETRY exists from Bolt 5.4 onward (V6_1 is covered because it extends V6).
     */
    public function supportsTelemetry(): bool
    {
        return $this->telemetryProtocol() !== null;
    }

    public function telemetryProtocol(): V5_4|V5_6|V5_7|V5_8|V6|null
    {
        $protocol = $this->boltProtocol;

        return $protocol instanceof V5_4
            || $protocol instanceof V5_6
            || $protocol instanceof V5_7
            || $protocol instanceof V5_8
            || $protocol instanceof V6
            ? $protocol
            : null;
    }

    private function assertNoFailure(Response $response): void
    {
        if ($response->signature === Signature::FAILURE) {
            $this->logger?->log(LogLevel::ERROR, 'FAILURE', $response->content);

            $this->subscribedResults = [];

            throw Neo4jException::fromBoltResponse($response);
        }
    }
}
