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

namespace Laudis\Neo4j\Tests\Integration;

use Laudis\Neo4j\Contracts\SessionInterface;
use Laudis\Neo4j\Contracts\TransactionInterface;
use Laudis\Neo4j\DriverFactory;
use Laudis\Neo4j\Enum\ConnectionProtocol;
use Laudis\Neo4j\Exception\Neo4jException;
use Laudis\Neo4j\Http\HttpDriver;
use Laudis\Neo4j\Types\CypherList;
use Laudis\Neo4j\Types\CypherMap;
use Laudis\Neo4j\Types\Date;
use Laudis\Neo4j\Types\DateTimeZoneId;
use Laudis\Neo4j\Types\Duration;
use Laudis\Neo4j\Types\Node;
use Laudis\Neo4j\Types\Path;
use Laudis\Neo4j\Types\Relationship;
use Laudis\Neo4j\Types\WGS84Point;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real server through the Query API. Set HTTP_CONNECTION, e.g. http://neo4j:testtest@localhost:7474.
 */
final class HttpQueryApiIntegrationTest extends TestCase
{
    private HttpDriver $driver;
    private ?SessionInterface $session = null;

    protected function setUp(): void
    {
        $connection = $_ENV['HTTP_CONNECTION'] ?? getenv('HTTP_CONNECTION');
        if (!is_string($connection) || $connection === '') {
            self::markTestSkipped('HTTP_CONNECTION is not set');
        }

        $driver = DriverFactory::create($connection);
        self::assertInstanceOf(HttpDriver::class, $driver);
        $this->driver = $driver;
        $this->session = $driver->createSession();
        $this->session->run('MATCH (n:HttpQueryApiTest) DETACH DELETE n');
    }

    protected function tearDown(): void
    {
        $this->session?->run('MATCH (n:HttpQueryApiTest) DETACH DELETE n');
    }

    public function testConnectivity(): void
    {
        self::assertTrue($this->driver->verifyConnectivity());
        self::assertEquals(ConnectionProtocol::HTTP(), $this->driver->getServerInfo()->getProtocol());
        self::assertStringStartsWith('Neo4j/', $this->driver->getServerInfo()->getAgent());
    }

    public function testParameterRoundTrip(): void
    {
        $parameters = [
            'int' => 42,
            'float' => 1.25,
            'string' => 'héllo',
            'bool' => false,
            'null' => null,
            'list' => [1, 'two', [3]],
            'map' => ['nested' => ['deep' => true]],
            'date' => new Date(19724),
            'duration' => new Duration(14, 3, 4, 500_000_000),
            'point' => new WGS84Point(4.35, 50.85),
        ];

        $row = $this->session()->run('RETURN $int AS int, $float AS float, $string AS string, $bool AS bool, $null AS null, $list AS list, $map AS map, $date AS date, $duration AS duration, $point AS point', $parameters)->first();

        self::assertSame(42, $row->get('int'));
        self::assertSame(1.25, $row->get('float'));
        self::assertSame('héllo', $row->get('string'));
        self::assertFalse($row->get('bool'));
        self::assertNull($row->get('null'));
        self::assertInstanceOf(CypherList::class, $row->get('list'));
        self::assertSame([1, 'two', [3]], $row->getAsCypherList('list')->map(static fn ($x) => $x instanceof CypherList ? $x->toArray() : $x)->toArray());
        self::assertInstanceOf(CypherMap::class, $row->get('map'));
        self::assertEquals($parameters['date'], $row->get('date'));
        self::assertEquals($parameters['duration'], $row->get('duration'));
        self::assertEquals($parameters['point'], $row->get('point'));
    }

    public function testZonedDateTime(): void
    {
        $value = $this->session()->run("RETURN datetime('2024-07-01T12:00:00[Europe/Brussels]') AS dt")->first()->get('dt');

        self::assertInstanceOf(DateTimeZoneId::class, $value);
        self::assertSame('Europe/Brussels', $value->getTimezoneIdentifier());

        $echo = $this->session()->run('RETURN $dt = datetime(\'2024-07-01T12:00:00[Europe/Brussels]\') AS same', ['dt' => $value])->first()->get('same');
        self::assertTrue($echo);
    }

    public function testGraphTypes(): void
    {
        $row = $this->session()->run('CREATE p = (a:HttpQueryApiTest {name: "a"})-[r:KNOWS {since: 2020}]->(b:HttpQueryApiTest {name: "b"}) RETURN a, r, p')->first();

        $node = $row->get('a');
        $relationship = $row->get('r');
        $path = $row->get('p');
        self::assertInstanceOf(Node::class, $node);
        self::assertInstanceOf(Relationship::class, $relationship);
        self::assertInstanceOf(Path::class, $path);
        self::assertSame('a', $node->getProperty('name'));
        self::assertSame(2020, $relationship->getProperty('since'));
        self::assertSame($node->getElementId(), $relationship->getStartNodeElementId());
        self::assertCount(2, $path->getNodes());
        self::assertCount(1, $path->getRelationships());
    }

    public function testSummary(): void
    {
        $summary = $this->session()->run('CREATE (:HttpQueryApiTest), (:HttpQueryApiTest)')->getSummary();

        self::assertSame(2, $summary->getCounters()->nodesCreated());
        self::assertTrue($summary->getCounters()->containsUpdates());
        self::assertFalse($this->session()->getLastBookmark()->isEmpty());
    }

    public function testCommitAndRollback(): void
    {
        $tsx = $this->session()->beginTransaction();
        $tsx->run('CREATE (:HttpQueryApiTest)');
        $tsx->rollback();
        self::assertSame(0, $this->countTestNodes());

        $tsx = $this->session()->beginTransaction();
        $tsx->run('CREATE (:HttpQueryApiTest)');
        $tsx->run('CREATE (:HttpQueryApiTest)');
        $tsx->commit();
        self::assertSame(2, $this->countTestNodes());
    }

    public function testManagedTransaction(): void
    {
        $count = $this->session()->writeTransaction(static function (TransactionInterface $tsx): int {
            $tsx->run('CREATE (:HttpQueryApiTest)');

            return $tsx->run('MATCH (n:HttpQueryApiTest) RETURN count(n) AS c')->first()->getAsInt('c');
        });

        self::assertSame(1, $count);
        self::assertSame(1, $this->countTestNodes());
    }

    public function testFailedManagedTransactionRollsBack(): void
    {
        try {
            $this->session()->writeTransaction(static function (TransactionInterface $tsx): void {
                $tsx->run('CREATE (:HttpQueryApiTest)');
                $tsx->run('RETURN 1 +');
            });
            self::fail('Expected an exception');
        } catch (Neo4jException $e) {
            self::assertSame('Neo.ClientError.Statement.SyntaxError', $e->getNeo4jCode());
        }

        self::assertSame(0, $this->countTestNodes());
    }

    public function testExecuteQuery(): void
    {
        self::assertSame(3, $this->driver->executeQuery('RETURN 1 + 2 AS x')->first()->get('x'));
    }

    private function session(): SessionInterface
    {
        self::assertNotNull($this->session);

        return $this->session;
    }

    private function countTestNodes(): int
    {
        return $this->session()->run('MATCH (n:HttpQueryApiTest) RETURN count(n) AS c')->first()->getAsInt('c');
    }
}
