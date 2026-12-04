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

use Laudis\Neo4j\Bolt\Session as BoltSession;
use Laudis\Neo4j\Contracts\UnmanagedTransactionInterface;
use Laudis\Neo4j\Databags\Neo4jError;
use Laudis\Neo4j\Databags\TransactionConfiguration;
use Laudis\Neo4j\Exception\Neo4jException;
use Laudis\Neo4j\Exception\TransactionException;
use Laudis\Neo4j\TestkitBackend\Contracts\RequestHandlerInterface;
use Laudis\Neo4j\TestkitBackend\Contracts\TestkitResponseInterface;
use Laudis\Neo4j\TestkitBackend\MainRepository;
use Laudis\Neo4j\TestkitBackend\Requests\RetryableNegativeRequest;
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

        if ($errorId instanceof Uuid) {
            $recorded = $this->repository->tryGetRecords($errorId);
            if ($recorded instanceof DriverErrorResponse) {
                $exception = $recorded->getException();
                if ($this->isRetryableError($exception)) {
                    // For TransientError, BoltUnmanagedTransaction::prepareForRetry() already
                    // reset the connection and transaction state for reuse on the same connection.
                    if (
                        $transactionId !== null
                        && $exception instanceof Neo4jException
                        && $exception->getClassification() === 'TransientError'
                    ) {
                        return new RetryableTryResponse($transactionId);
                    }

                    // For connection/routing errors, discard the broken transaction without rollback
                    // and open a fresh one.
                    if ($transactionId !== null) {
                        $this->repository->detachTransactionFromSession($sessionId);
                        $this->repository->removeTransaction($transactionId);
                    }

                    return $this->startRetryTransaction($sessionId);
                }

                $this->rollbackAndCleanup($sessionId, $transactionId);

                return $recorded;
            }
        }

        $this->rollbackAndCleanup($sessionId, $transactionId);

        if ($errorId === '') {
            return new FrontendErrorResponse('Client error');
        }

        return new DriverErrorResponse(
            $errorId instanceof Uuid ? $errorId : Uuid::v4(),
            new Neo4jException([Neo4jError::fromMessageAndCode('Neo.ClientError.General', 'Transaction failed')]),
        );
    }

    private function rollbackAndCleanup(Uuid $sessionId, ?Uuid $transactionId): void
    {
        if ($transactionId === null) {
            return;
        }

        $tsx = $this->repository->getTransaction($transactionId);
        if ($tsx instanceof UnmanagedTransactionInterface && !$tsx->isFinished()) {
            try {
                $tsx->rollback();
            } catch (Throwable) {
                // Preserve original error
            }
        }

        $this->repository->detachTransactionFromSession($sessionId);
        $this->repository->removeTransaction($transactionId);
    }

    private function isRetryableError(Neo4jException|TransactionException $e): bool
    {
        if ($e instanceof Neo4jException) {
            if ($e->getClassification() === 'TransientError') {
                return true;
            }

            $code = $e->getNeo4jCode();
            if ($code === 'Neo.ClientError.Cluster.NotALeader' || $code === 'Neo.ClientError.General.ConnectionError') {
                return true;
            }
        }

        $message = strtolower($e->getMessage());

        return str_contains($message, 'interrupted system call')
            || str_contains($message, 'broken pipe')
            || str_contains($message, 'connection reset')
            || str_contains($message, 'connection timeout')
            || str_contains($message, 'connection closed')
            || str_contains($message, 'connection refused')
            || str_contains($message, 'i/o error');
    }

    private function startRetryTransaction(Uuid $sessionId): RetryableTryResponse
    {
        $session = $this->repository->getSession($sessionId);
        $config = $this->repository->getSessionRetryConfig($sessionId) ?? TransactionConfiguration::default();
        $isWrite = $this->repository->isSessionRetryWrite($sessionId);

        if ($session instanceof BoltSession) {
            $tx = $isWrite
                ? $session->beginWriteTransaction($config)
                : $session->beginReadTransaction($config);
        } else {
            $tx = $session->beginTransaction(null, $config);
        }

        $newId = Uuid::v4();
        $this->repository->addTransaction($newId, $tx);
        $this->repository->bindTransactionToSession($sessionId, $newId);

        return new RetryableTryResponse($newId);
    }
}
