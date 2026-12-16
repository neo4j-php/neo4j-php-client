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

namespace Laudis\Neo4j\TestkitBackend\Handlers;

use function get_debug_type;

use Laudis\Neo4j\Bolt\Session as BoltSession;
use Laudis\Neo4j\Bolt\TransactionRetryPolicy;
use Laudis\Neo4j\Contracts\UnmanagedTransactionInterface;
use Laudis\Neo4j\Databags\TransactionConfiguration;
use Laudis\Neo4j\Exception\Neo4jException;
use Laudis\Neo4j\TestkitBackend\Contracts\RequestHandlerInterface;
use Laudis\Neo4j\TestkitBackend\Contracts\TestkitResponseInterface;
use Laudis\Neo4j\TestkitBackend\MainRepository;
use Laudis\Neo4j\TestkitBackend\Requests\RetryableNegativeRequest;
use Laudis\Neo4j\TestkitBackend\Responses\BackendErrorResponse;
use Laudis\Neo4j\TestkitBackend\Responses\DriverErrorResponse;
use Laudis\Neo4j\TestkitBackend\Responses\FrontendErrorResponse;
use Laudis\Neo4j\TestkitBackend\Responses\RetryableTryResponse;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * @implements RequestHandlerInterface<RetryableNegativeRequest>
 */
final class RetryableNegative implements RequestHandlerInterface
{
    /**
     * Connection failures surface in the backend as a Neo4jException carrying this code,
     * which Session::retry() itself would not retry, but a TestKit retry has to.
     */
    private const CONNECTION_ERROR_CODE = 'Neo.ClientError.General.ConnectionError';

    public function __construct(
        private readonly MainRepository $repository,
    ) {
    }

    /**
     * @param RetryableNegativeRequest $request
     */
    public function handle($request): TestkitResponseInterface
    {
        $sessionId = $request->getSessionId();
        $transactionId = $this->repository->tryGetTsxIdFromSession($sessionId);
        $errorId = $request->getErrorId();

        // An empty error id means the error came from the client code, not from the driver.
        if ($errorId === '') {
            $this->giveUp($sessionId, $transactionId);

            return new FrontendErrorResponse('Client error');
        }

        $error = $errorId instanceof Uuid ? $this->repository->tryGetDriverError($errorId) : null;
        if ($error === null) {
            $this->giveUp($sessionId, $transactionId);

            return new BackendErrorResponse('No driver error was recorded for error id '.($errorId instanceof Uuid ? $errorId->toRfc4122() : (string) $errorId));
        }

        if ($this->shouldRetry($error)) {
            return $this->retry($sessionId, $transactionId, $error);
        }

        $this->giveUp($sessionId, $transactionId);

        return $error;
    }

    private function shouldRetry(DriverErrorResponse $error): bool
    {
        $exception = $error->getException();

        return TransactionRetryPolicy::isRetryable($exception)
            || ($exception instanceof Neo4jException && $exception->getNeo4jCode() === self::CONNECTION_ERROR_CODE);
    }

    private function retry(Uuid $sessionId, ?Uuid $transactionId, DriverErrorResponse $error): TestkitResponseInterface
    {
        // Same attempt limit as Session::retry(), so a persistent error cannot loop forever.
        if ($this->repository->incrementSessionRetryAttempts($sessionId) >= TransactionRetryPolicy::MAX_ATTEMPTS) {
            $this->giveUp($sessionId, $transactionId);

            return $error;
        }

        $exception = $error->getException();

        // For a TransientError, BoltUnmanagedTransaction::prepareForRetry() already reset
        // the connection and transaction state, so it can be reused as it is.
        if (
            $transactionId !== null
            && $exception instanceof Neo4jException
            && TransactionRetryPolicy::isTransientError($exception)
        ) {
            return new RetryableTryResponse($transactionId);
        }

        // For connection and routing errors the transaction is broken: drop it without
        // rolling back and open a fresh one.
        if ($transactionId !== null) {
            $this->repository->detachTransactionFromSession($sessionId);
            $this->repository->removeTransaction($transactionId);
        }

        return $this->startRetryTransaction($sessionId);
    }

    /**
     * Stops retrying: rolls back the open transaction (if any) and forgets the retry state.
     */
    private function giveUp(Uuid $sessionId, ?Uuid $transactionId): void
    {
        $this->repository->resetSessionRetryAttempts($sessionId);

        if ($transactionId === null) {
            return;
        }

        $tsx = $this->repository->getTransaction($transactionId);
        if ($tsx instanceof UnmanagedTransactionInterface && !$tsx->isFinished()) {
            try {
                $tsx->rollback();
            } catch (Throwable) {
                // Preserve the original error
            }
        }

        $this->repository->detachTransactionFromSession($sessionId);
        $this->repository->removeTransaction($transactionId);
    }

    private function startRetryTransaction(Uuid $sessionId): TestkitResponseInterface
    {
        $session = $this->repository->getSession($sessionId);
        if (!$session instanceof BoltSession) {
            return new BackendErrorResponse('Managed transactions require a Bolt session, got '.get_debug_type($session));
        }

        $config = $this->repository->getSessionRetryConfig($sessionId) ?? TransactionConfiguration::default();
        $tx = $this->repository->isSessionRetryWrite($sessionId)
            ? $session->beginWriteTransaction($config)
            : $session->beginReadTransaction($config);

        $newId = Uuid::v4();
        $this->repository->addTransaction($newId, $tx);
        $this->repository->bindTransactionToSession($sessionId, $newId);

        return new RetryableTryResponse($newId);
    }
}
