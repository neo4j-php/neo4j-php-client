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

namespace Laudis\Neo4j\Tests\Unit;

use Bolt\error\ConnectException;
use Generator;
use Laudis\Neo4j\Bolt\TransactionRetryPolicy;
use Laudis\Neo4j\Databags\Neo4jError;
use Laudis\Neo4j\Exception\Neo4jException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class TransactionRetryPolicyTest extends TestCase
{
    /**
     * @dataProvider retryableProvider
     */
    public function testRetryableErrors(Throwable $e): void
    {
        $this->assertTrue(TransactionRetryPolicy::isRetryable($e));
    }

    /**
     * @dataProvider nonRetryableProvider
     */
    public function testNonRetryableErrors(Throwable $e): void
    {
        $this->assertFalse(TransactionRetryPolicy::isRetryable($e));
    }

    /**
     * @return Generator<string, array{Throwable}>
     */
    public static function retryableProvider(): Generator
    {
        yield 'transient error' => [self::neo4jException('Neo.TransientError.Transaction.DeadlockDetected')];
        yield 'not a leader' => [self::neo4jException('Neo.ClientError.Cluster.NotALeader')];
        yield 'bolt connect exception' => [new ConnectException('Connection refused')];
        yield 'broken pipe' => [new RuntimeException('Broken pipe')];
        yield 'connection reset' => [new RuntimeException('Connection reset by peer')];
        yield 'interrupted system call' => [new RuntimeException('Interrupted system call')];
    }

    /**
     * @return Generator<string, array{Throwable}>
     */
    public static function nonRetryableProvider(): Generator
    {
        yield 'syntax error' => [self::neo4jException('Neo.ClientError.Statement.SyntaxError')];
        yield 'database error' => [self::neo4jException('Neo.DatabaseError.General.UnknownError')];
        yield 'application exception' => [new RuntimeException('No thanks')];
    }

    public function testMaxAttemptsIsThree(): void
    {
        $this->assertSame(3, TransactionRetryPolicy::MAX_ATTEMPTS);
    }

    private static function neo4jException(string $code): Neo4jException
    {
        return new Neo4jException([Neo4jError::fromMessageAndCode($code, 'message')]);
    }
}
