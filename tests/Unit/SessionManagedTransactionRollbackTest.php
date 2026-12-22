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

use Bolt\enum\Message;
use Bolt\enum\ServerState;
use Bolt\enum\Signature;
use Bolt\protocol\Response;
use Bolt\protocol\V5_4;
use Generator;
use Laudis\Neo4j\Bolt\BoltConnection;
use Laudis\Neo4j\Bolt\ConnectionPool;
use Laudis\Neo4j\Bolt\Session;
use Laudis\Neo4j\BoltFactory;
use Laudis\Neo4j\Common\Uri;
use Laudis\Neo4j\Contracts\AuthenticateInterface;
use Laudis\Neo4j\Contracts\SemaphoreInterface;
use Laudis\Neo4j\Databags\ConnectionRequestData;
use Laudis\Neo4j\Databags\Neo4jError;
use Laudis\Neo4j\Databags\SessionConfiguration;
use Laudis\Neo4j\Databags\SslConfiguration;
use Laudis\Neo4j\Enum\AccessMode;
use Laudis\Neo4j\Enum\ConnectionProtocol;
use Laudis\Neo4j\Enum\SslMode;
use Laudis\Neo4j\Exception\Neo4jException;
use Laudis\Neo4j\Formatter\SummarizedResultFormatter;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SessionManagedTransactionRollbackTest extends TestCase
{
    private MockObject&V5_4 $protocol;
    private MockObject&BoltConnection $connection;
    private Session $session;

    protected function setUp(): void
    {
        $this->protocol = $this->createMock(V5_4::class);
        $this->protocol->serverState = ServerState::READY;
        $this->protocol->method('rollback')->willReturnSelf();
        $this->protocol->method('commit')->willReturnSelf();

        $this->connection = $this->createMock(BoltConnection::class);
        $this->connection->method('isOpen')->willReturn(true);
        $this->connection->method('getServerState')->willReturn('READY');
        $this->connection->method('protocol')->willReturn($this->protocol);
        $this->connection->method('getProtocol')->willReturn(ConnectionProtocol::BOLT_V5());

        $factory = $this->createMock(BoltFactory::class);
        $factory->method('createConnection')->willReturn($this->connection);
        $factory->method('canReuseConnection')->willReturn(true);
        $factory->method('reuseConnection')->willReturnArgument(0);

        $semaphore = $this->createMock(SemaphoreInterface::class);
        $semaphore->method('wait')->willReturnCallback(static fn (): Generator => (static function () {
            yield from [];
        })());

        $pool = new ConnectionPool(
            $semaphore,
            $factory,
            new ConnectionRequestData(
                'localhost',
                Uri::create('bolt://localhost:7687'),
                $this->createMock(AuthenticateInterface::class),
                'test-user-agent',
                new SslConfiguration(SslMode::DISABLE(), false),
            ),
            null,
            1.0,
        );

        $this->session = new Session(
            SessionConfiguration::default(),
            $pool,
            SummarizedResultFormatter::create(),
        );
    }

    public function testWriteTransactionRollsBackOnClientExceptionAndRethrowsOriginal(): void
    {
        $this->connection->expects($this->once())->method('begin');
        $this->protocol->expects($this->once())->method('rollback')->willReturnSelf();
        $this->protocol->expects($this->never())->method('commit');
        $this->protocol->method('getResponse')->willReturn(
            new Response(Message::ROLLBACK, Signature::SUCCESS, []),
        );

        $original = new RuntimeException('Client callback failed', 42);
        try {
            $this->session->writeTransaction(static function () use ($original): void {
                throw $original;
            });
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        $this->assertSame($original, $caught);
        $this->assertSame('Client callback failed', $caught->getMessage());
        $this->assertSame(42, $caught->getCode());
    }

    public function testReadTransactionRollsBackOnClientExceptionAndRethrowsOriginal(): void
    {
        $this->connection->expects($this->once())->method('begin')->with(
            $this->anything(),
            $this->anything(),
            $this->anything(),
            $this->anything(),
            AccessMode::READ(),
        );
        $this->protocol->expects($this->once())->method('rollback')->willReturnSelf();
        $this->protocol->expects($this->never())->method('commit');
        $this->protocol->method('getResponse')->willReturn(
            new Response(Message::ROLLBACK, Signature::SUCCESS, []),
        );

        $original = new RuntimeException('Read callback failed');
        try {
            $this->session->readTransaction(static function () use ($original): void {
                throw $original;
            });
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        $this->assertSame($original, $caught);
    }

    public function testOriginalExceptionIsPreservedEvenIfRollbackFails(): void
    {
        $this->connection->expects($this->once())->method('begin');
        $this->protocol->expects($this->once())->method('rollback')->willThrowException(new RuntimeException('Rollback transport error'));
        $this->protocol->expects($this->never())->method('commit');

        $original = new RuntimeException('Original application error', 99);
        try {
            $this->session->writeTransaction(static function () use ($original): void {
                throw $original;
            });
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        $this->assertSame($original, $caught);
        $this->assertSame('Original application error', $caught->getMessage());
        $this->assertSame(99, $caught->getCode());
    }

    public function testNonRetryableNeo4jExceptionRollsBackActiveTransactionAndRethrows(): void
    {
        $this->connection->expects($this->once())->method('begin');
        $this->protocol->expects($this->once())->method('rollback')->willReturnSelf();
        $this->protocol->expects($this->never())->method('commit');
        $this->protocol->method('getResponse')->willReturn(
            new Response(Message::ROLLBACK, Signature::SUCCESS, []),
        );

        $neo4jException = new Neo4jException([
            Neo4jError::fromMessageAndCode('Neo.ClientError.Statement.SyntaxError', 'Invalid syntax'),
        ]);
        try {
            $this->session->writeTransaction(static function () use ($neo4jException): void {
                throw $neo4jException;
            });
        } catch (Neo4jException $e) {
            $caught = $e;
        }

        $this->assertSame($neo4jException, $caught);
    }
}
