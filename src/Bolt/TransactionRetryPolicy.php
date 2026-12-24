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

use Bolt\error\ConnectException as BoltConnectException;
use Laudis\Neo4j\Exception\IncompleteCommitException;
use Laudis\Neo4j\Exception\Neo4jException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;
use Throwable;

/**
 * Single source of truth for deciding whether a failed managed transaction should be retried.
 *
 * @internal
 */
final class TransactionRetryPolicy
{
    /**
     * Maximum number of attempts for a managed transaction (the first attempt included).
     */
    public const MAX_ATTEMPTS = 3;

    private function __construct()
    {
    }

    /**
     * The server asked the client to retry later.
     */
    public static function isTransientError(Neo4jException $e): bool
    {
        return $e->getClassification() === 'TransientError';
    }

    /**
     * The server is no longer the leader: a routing error, the connection itself is fine.
     */
    public static function isNotALeader(Neo4jException $e): bool
    {
        return $e->getTitle() === 'NotALeader' || $e->getNeo4jCode() === 'Neo.ClientError.Cluster.NotALeader';
    }

    /**
     * Check if the exception is a connection-related error (network/socket/timeout).
     * NotALeader is a routing error, not a connection error - the connection is fine.
     */
    public static function isConnectionError(Throwable $e): bool
    {
        if ($e instanceof IncompleteCommitException) {
            return false;
        }

        if ($e instanceof BoltConnectException || $e instanceof NetworkExceptionInterface) {
            return true;
        }

        // PSR-18 clients such as Buzz report transport failures as NetworkExceptionInterface.
        // Other client errors that are not request errors are treated the same way.
        if ($e instanceof ClientExceptionInterface && !$e instanceof RequestExceptionInterface) {
            return true;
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

    /**
     * Whether a failed managed transaction may be attempted again.
     */
    public static function isRetryable(Throwable $e): bool
    {
        if ($e instanceof IncompleteCommitException) {
            return false;
        }

        if ($e instanceof Neo4jException && (self::isTransientError($e) || self::isNotALeader($e))) {
            return true;
        }

        return self::isConnectionError($e);
    }
}
