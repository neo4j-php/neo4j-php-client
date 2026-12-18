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
use Laudis\Neo4j\Basic\Driver;
use Laudis\Neo4j\Bolt\BoltConnection;
use Laudis\Neo4j\Bolt\BoltDriver;
use Laudis\Neo4j\Bolt\ConnectionPool;
use Laudis\Neo4j\Bolt\PullResult;
use Laudis\Neo4j\BoltFactory;
use Laudis\Neo4j\Common\Uri;
use Laudis\Neo4j\Contracts\AuthenticateInterface;
use Laudis\Neo4j\Contracts\DriverInterface;
use Laudis\Neo4j\Contracts\SemaphoreInterface;
use Laudis\Neo4j\Databags\ConnectionRequestData;
use Laudis\Neo4j\Databags\Neo4jError;
use Laudis\Neo4j\Databags\SessionConfiguration;
use Laudis\Neo4j\Databags\SslConfiguration;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Enum\AccessMode;
use Laudis\Neo4j\Enum\ConnectionProtocol;
use Laudis\Neo4j\Enum\SslMode;
use Laudis\Neo4j\Exception\Neo4jException;
use Laudis\Neo4j\Formatter\SummarizedResultFormatter;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DriverExecuteQueryTest extends TestCase
{
    public function testBasicDriverDelegatesExecuteQueryWithParametersAndConfig(): void
    {
        $summary = null;
        $expectedResult = new SummarizedResult($summary, []);
        $config = SessionConfiguration::default()
            ->withDatabase('custom-db')
            ->withAccessMode(AccessMode::READ());

        $innerDriver = $this->createMock(DriverInterface::class);
        $innerDriver->expects($this->once())
            ->method('executeQuery')
            ->with('RETURN $x AS x', ['x' => 42], $config)
            ->willReturn($expectedResult);

        $driver = new Driver($innerDriver);
        $result = $driver->executeQuery('RETURN $x AS x', ['x' => 42], $config);

        $this->assertSame($expectedResult, $result);
    }

    public function testBoltDriverExecuteQueryExecutesAndClosesSession(): void
    {
        $protocol = $this->createMock(V5_4::class);
        $protocol->serverState = ServerState::READY;
        $protocol->expects($this->once())->method('commit')->willReturnSelf();
        $protocol->method('getResponse')->willReturn(
            new Response(Message::COMMIT, Signature::SUCCESS, []),
        );

        $connection = $this->createMock(BoltConnection::class);
        $connection->method('isOpen')->willReturn(true);
        $connection->method('getServerState')->willReturn('READY');
        $connection->method('protocol')->willReturn($protocol);
        $connection->method('getProtocol')->willReturn(ConnectionProtocol::BOLT_V5());
        $connection->method('getServerAddress')->willReturn(Uri::create('bolt://localhost:7687'));
        $connection->method('getServerAgent')->willReturn('Neo4j/5.26.0');
        $connection->expects($this->once())->method('begin');
        $connection->expects($this->once())->method('run')->willReturn(['fields' => ['x'], 't_first' => 0]);
        $connection->expects($this->once())->method('pull')->willReturn(
            PullResult::complete([[42], ['has_more' => false]]),
        );
        // Session::close() calls discardUnconsumedResults() on used connections
        $connection->expects($this->once())->method('discardUnconsumedResults');

        $driver = new BoltDriver(
            Uri::create('bolt://localhost:7687'),
            $this->createPool($connection),
            SummarizedResultFormatter::create(),
        );

        $result = $driver->executeQuery(
            'RETURN $x AS x',
            ['x' => 42],
            SessionConfiguration::default()->withDatabase('neo4j'),
        );

        $this->assertCount(1, $result);
        $this->assertSame(42, $result->first()->get('x'));
    }

    public function testBoltDriverExecuteQueryClosesSessionOnException(): void
    {
        $protocol = $this->createMock(V5_4::class);
        $protocol->serverState = ServerState::READY;

        $connection = $this->createMock(BoltConnection::class);
        $connection->method('isOpen')->willReturn(true);
        $connection->method('getServerState')->willReturn('READY');
        $connection->method('protocol')->willReturn($protocol);
        $connection->method('getProtocol')->willReturn(ConnectionProtocol::BOLT_V5());
        $connection->method('begin')->willThrowException(new RuntimeException('Query failed'));
        $connection->expects($this->once())->method('discardUnconsumedResults');

        $driver = new BoltDriver(
            Uri::create('bolt://localhost:7687'),
            $this->createPool($connection),
            SummarizedResultFormatter::create(),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Query failed');

        $driver->executeQuery('RETURN 1');
    }

    public function testBoltDriverExecuteQueryRetriesOnTransientError(): void
    {
        $protocol = $this->createMock(V5_4::class);
        $protocol->serverState = ServerState::READY;
        $protocol->expects($this->once())->method('commit')->willReturnSelf();
        $protocol->method('getResponse')->willReturn(
            new Response(Message::COMMIT, Signature::SUCCESS, []),
        );

        $transientError = new Neo4jException([
            Neo4jError::fromMessageAndCode('Neo.TransientError.Transaction.DeadlockDetected', 'Deadlock detected'),
        ]);

        $attempts = 0;
        $connection = $this->createMock(BoltConnection::class);
        $connection->method('isOpen')->willReturn(true);
        $connection->method('getServerState')->willReturn('READY');
        $connection->method('protocol')->willReturn($protocol);
        $connection->method('getProtocol')->willReturn(ConnectionProtocol::BOLT_V5());
        $connection->method('getServerAddress')->willReturn(Uri::create('bolt://localhost:7687'));
        $connection->method('getServerAgent')->willReturn('Neo4j/5.26.0');
        $connection->expects($this->exactly(2))->method('begin');
        $connection->expects($this->exactly(2))->method('run')->willReturnCallback(static function () use (&$attempts, $transientError): array {
            ++$attempts;
            if ($attempts === 1) {
                throw $transientError;
            }

            return ['fields' => ['ok'], 't_first' => 0];
        });
        $connection->expects($this->once())->method('pull')->willReturn(
            PullResult::complete([[true], ['has_more' => false]]),
        );
        $connection->expects($this->once())->method('reset');
        $connection->expects($this->once())->method('discardUnconsumedResults');

        $driver = new BoltDriver(
            Uri::create('bolt://localhost:7687'),
            $this->createPool($connection),
            SummarizedResultFormatter::create(),
        );

        $result = $driver->executeQuery('RETURN true AS ok');

        $this->assertCount(1, $result);
        $this->assertTrue($result->first()->get('ok'));
    }

    private function createPool(BoltConnection $connection): ConnectionPool
    {
        $factory = $this->createMock(BoltFactory::class);
        $factory->method('createConnection')->willReturn($connection);
        $factory->method('canReuseConnection')->willReturn(true);
        $factory->method('reuseConnection')->willReturnArgument(0);

        $semaphore = $this->createMock(SemaphoreInterface::class);
        $semaphore->method('wait')->willReturnCallback(static fn (): Generator => (static function () {
            yield from [];
        })());

        return new ConnectionPool(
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
    }
}
