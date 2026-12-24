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

namespace Laudis\Neo4j\Tests\Unit\Http;

use InvalidArgumentException;
use Laudis\Neo4j\Authentication\Authenticate;
use Laudis\Neo4j\Authentication\BasicAuth;
use Laudis\Neo4j\Contracts\TransactionInterface;
use Laudis\Neo4j\Databags\DriverConfiguration;
use Laudis\Neo4j\Databags\HttpPsrBindings;
use Laudis\Neo4j\Databags\SessionConfiguration;
use Laudis\Neo4j\Databags\TransactionConfiguration;
use Laudis\Neo4j\DriverFactory;
use Laudis\Neo4j\Enum\AccessMode;
use Laudis\Neo4j\Enum\ConnectionProtocol;
use Laudis\Neo4j\Exception\IncompleteCommitException;
use Laudis\Neo4j\Exception\Neo4jException;
use Laudis\Neo4j\Exception\TransactionException;
use Laudis\Neo4j\Http\HttpDriver;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use UnexpectedValueException;

final class HttpDriverTest extends TestCase
{
    /** @var list<RequestInterface> */
    private array $requests = [];
    /** @var list<ResponseInterface> */
    private array $responses = [];
    /** @var list<RequestInterface> */
    private array $discoveryRequests = [];
    private ResponseInterface $discovery;
    private int $networkFailures = 0;
    private bool $failCommit = false;

    protected function setUp(): void
    {
        $this->discovery = new Response(200, [], '{"neo4j_version":"5.26.0","neo4j_edition":"enterprise"}');
        $this->networkFailures = 0;
        $this->failCommit = false;
    }

    public function testFactoryCreatesHttpDriver(): void
    {
        self::assertInstanceOf(HttpDriver::class, DriverFactory::create('https://neo4j:secret@example.com', $this->configuration()));
    }

    public function testKerberosIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        HttpDriver::create('http://localhost', $this->configuration(), Authenticate::kerberos('token'));
    }

    public function testImplicitQuery(): void
    {
        $this->respond(202, [
            'data' => ['fields' => ['n'], 'values' => [[['$type' => 'Integer', '_value' => '1']], [['$type' => 'Integer', '_value' => '2']]]],
            'counters' => ['nodesCreated' => 3, 'containsUpdates' => true],
            'bookmarks' => ['bm1'],
        ]);

        $session = $this->driver('http://neo4j:secret@localhost:7474?database=movies')->createSession();
        $result = $session->run('UNWIND [1, 2] AS n RETURN n', ['x' => 1], TransactionConfiguration::create(2.5));

        self::assertSame([1, 2], $result->pluck('n')->toArray());
        self::assertSame(3, $result->getSummary()->getCounters()->nodesCreated());
        self::assertSame('movies', $result->getSummary()->getDatabaseInfo()->getName());
        self::assertSame('Neo4j/5.26.0', $result->getSummary()->getServerInfo()->getAgent());
        self::assertEquals(ConnectionProtocol::HTTP(), $result->getSummary()->getServerInfo()->getProtocol());
        self::assertSame(['bm1'], $session->getLastBookmark()->values());

        $request = $this->request(0);
        self::assertSame('POST', $request->getMethod());
        self::assertSame('http://localhost:7474/db/movies/query/v2', (string) $request->getUri());
        self::assertSame('application/vnd.neo4j.query', $request->getHeaderLine('Content-Type'));
        self::assertSame('Basic '.base64_encode('neo4j:secret'), $request->getHeaderLine('Authorization'));
        self::assertSame([
            'statement' => 'UNWIND [1, 2] AS n RETURN n',
            'parameters' => ['x' => ['$type' => 'Integer', '_value' => '1']],
            'includeCounters' => true,
            'maxExecutionTime' => 3,
        ], $this->body($request));
    }

    public function testBookmarksAndAccessModeAreSent(): void
    {
        $this->respond(202, ['data' => ['fields' => [], 'values' => []], 'bookmarks' => ['bm2']]);
        $this->respond(202, ['data' => ['fields' => [], 'values' => []]]);

        $session = $this->driver('http://localhost')->createSession(SessionConfiguration::default()->withAccessMode(AccessMode::READ()));
        $session->run('RETURN 1');
        $session->run('RETURN 2');

        self::assertArrayNotHasKey('bookmarks', $this->body($this->request(0)));
        self::assertSame('Read', $this->body($this->request(0))['accessMode'] ?? null);
        self::assertSame(['bm2'], $this->body($this->request(1))['bookmarks'] ?? null);
    }

    public function testServerErrorsBecomeNeo4jExceptions(): void
    {
        $this->respond(400, ['errors' => [['code' => 'Neo.ClientError.Statement.SyntaxError', 'message' => 'Invalid input']]]);

        try {
            $this->driver('http://localhost')->createSession()->run('RETURN');
            self::fail('Expected an exception');
        } catch (Neo4jException $e) {
            self::assertSame('Neo.ClientError.Statement.SyntaxError', $e->getNeo4jCode());
            self::assertSame('Invalid input', $e->getNeo4jMessage());
        }
    }

    public function testUnauthorizedWithoutBody(): void
    {
        $this->responses[] = new Response(401);

        $this->expectException(Neo4jException::class);
        $this->expectExceptionMessage('Neo.ClientError.Security.Unauthorized');
        $this->driver('http://localhost')->createSession()->run('RETURN 1');
    }

    public function testExplicitTransaction(): void
    {
        $this->respond(202, ['transaction' => ['id' => 'abc', 'expires' => '']], ['neo4j-cluster-affinity' => 'server-1']);
        $this->respond(202, ['data' => ['fields' => [], 'values' => []]]);
        $this->respond(202, ['data' => ['fields' => [], 'values' => []]]);
        $this->respond(202, ['bookmarks' => ['bm3']]);

        $session = $this->driver('http://localhost')->createSession();
        $tsx = $session->beginTransaction();
        $tsx->run('CREATE (n)');
        $tsx->run('CREATE (m)');
        $tsx->commit();

        self::assertTrue($tsx->isCommitted());
        self::assertSame(['bm3'], $session->getLastBookmark()->values());
        self::assertSame(['/db/neo4j/query/v2/tx', '/db/neo4j/query/v2/tx/abc', '/db/neo4j/query/v2/tx/abc', '/db/neo4j/query/v2/tx/abc/commit'], array_map(static fn (RequestInterface $r) => $r->getUri()->getPath(), array_slice($this->requests, 0, 4)));
        self::assertSame('', $this->request(0)->getHeaderLine('neo4j-cluster-affinity'));
        self::assertSame('server-1', $this->request(1)->getHeaderLine('neo4j-cluster-affinity'));
        self::assertSame('server-1', $this->request(2)->getHeaderLine('neo4j-cluster-affinity'));
        self::assertSame('server-1', $this->request(3)->getHeaderLine('neo4j-cluster-affinity'));

        $this->expectException(TransactionException::class);
        $tsx->run('RETURN 1');
    }

    public function testEmptyTransactionBeginsOnTheServer(): void
    {
        $this->respond(202, ['transaction' => ['id' => 'abc']]);
        $this->respond(202, ['bookmarks' => ['bm-empty']]);
        $this->respond(202, ['transaction' => ['id' => 'def']]);
        $this->responses[] = new Response(200);

        $session = $this->driver('http://localhost')->createSession();
        $session->beginTransaction()->commit();
        $session->beginTransaction()->rollback();

        self::assertSame(['bm-empty'], $session->getLastBookmark()->values());
        self::assertSame(['POST', 'POST', 'POST', 'DELETE'], array_map(static fn (RequestInterface $r) => $r->getMethod(), $this->requests));
        self::assertSame(['/db/neo4j/query/v2/tx', '/db/neo4j/query/v2/tx/abc/commit', '/db/neo4j/query/v2/tx', '/db/neo4j/query/v2/tx/def'], array_map(static fn (RequestInterface $r) => $r->getUri()->getPath(), $this->requests));
    }

    public function testRollback(): void
    {
        $this->respond(202, ['transaction' => ['id' => 'abc']]);
        $this->respond(202, ['data' => ['fields' => [], 'values' => []]]);
        $this->responses[] = new Response(200);

        $tsx = $this->driver('http://localhost')->createSession()->beginTransaction();
        $tsx->run('CREATE (n)');
        $tsx->rollback();

        self::assertTrue($tsx->isRolledBack());
        self::assertSame('DELETE', $this->request(2)->getMethod());
        self::assertSame('/db/neo4j/query/v2/tx/abc', $this->request(2)->getUri()->getPath());
    }

    public function testFailedStatementTerminatesTransaction(): void
    {
        $this->respond(202, ['transaction' => ['id' => 'abc']]);
        $this->respond(202, ['data' => ['fields' => [], 'values' => []]]);
        $this->respond(400, ['errors' => [['code' => 'Neo.ClientError.Statement.SyntaxError', 'message' => 'Invalid input']]]);

        $tsx = $this->driver('http://localhost')->createSession()->beginTransaction();
        $tsx->run('CREATE (n)');
        try {
            $tsx->run('RETURN');
        } catch (Neo4jException) {
        }

        self::assertTrue($tsx->isFinished());
        $tsx->rollback();
        self::assertCount(3, $this->requests);
    }

    public function testManagedTransactionRetriesTransientErrors(): void
    {
        $this->respond(202, ['transaction' => ['id' => 'fail']]);
        $this->respond(400, ['errors' => [['code' => 'Neo.TransientError.Transaction.DeadlockDetected', 'message' => 'Deadlock']]]);
        $this->respond(202, ['transaction' => ['id' => 'abc']]);
        $this->respond(202, ['data' => ['fields' => ['x'], 'values' => [[['$type' => 'Integer', '_value' => '7']]]]]);
        $this->respond(202, ['bookmarks' => ['bm4']]);

        $value = $this->driver('http://localhost')->createSession()->writeTransaction(
            static fn (TransactionInterface $tsx) => $tsx->run('RETURN 7 AS x')->first()->get('x')
        );

        self::assertSame(7, $value);
        self::assertCount(5, $this->requests);
    }

    public function testExecuteQueryUsesManagedTransaction(): void
    {
        $this->respond(202, ['transaction' => ['id' => 'abc']]);
        $this->respond(202, [
            'data' => ['fields' => ['x'], 'values' => [[['$type' => 'Integer', '_value' => '3']]]],
        ]);
        $this->respond(202, ['bookmarks' => ['bm5']]);

        $result = $this->driver('http://localhost')->createSession()->executeQuery('RETURN 1 + 2 AS x');

        self::assertSame(3, $result->first()->get('x'));
        self::assertSame(['/db/neo4j/query/v2/tx', '/db/neo4j/query/v2/tx/abc', '/db/neo4j/query/v2/tx/abc/commit'], array_map(static fn (RequestInterface $r) => $r->getUri()->getPath(), $this->requests));
    }

    public function testExecuteQueryRetriesTransientErrors(): void
    {
        $this->respond(202, ['transaction' => ['id' => 'fail']]);
        $this->respond(400, ['errors' => [['code' => 'Neo.TransientError.Transaction.DeadlockDetected', 'message' => 'Deadlock']]]);
        $this->respond(202, ['transaction' => ['id' => 'abc']]);
        $this->respond(202, [
            'data' => ['fields' => ['x'], 'values' => [[['$type' => 'Integer', '_value' => '3']]]],
        ]);
        $this->respond(202, ['bookmarks' => []]);

        $result = $this->driver('http://localhost')->createSession()->executeQuery('RETURN 3 AS x');

        self::assertSame(3, $result->first()->get('x'));
        self::assertCount(5, $this->requests);
        self::assertSame('/db/neo4j/query/v2/tx', $this->request(0)->getUri()->getPath());
        self::assertSame('/db/neo4j/query/v2/tx/fail', $this->request(1)->getUri()->getPath());
        self::assertSame('/db/neo4j/query/v2/tx', $this->request(2)->getUri()->getPath());
        self::assertSame('/db/neo4j/query/v2/tx/abc/commit', $this->request(4)->getUri()->getPath());
    }

    public function testRunDoesNotRetryConnectionErrors(): void
    {
        $this->networkFailures = 1;
        $this->respond(202, ['data' => ['fields' => ['n'], 'values' => [[['$type' => 'Integer', '_value' => '1']]]]]);

        try {
            $this->driver('http://localhost')->createSession()->run('RETURN 1 AS n');
            self::fail('Expected a connection error');
        } catch (TestNetworkException) {
        }

        self::assertCount(1, $this->requests);
    }

    public function testIncompleteCommitIsNotRetried(): void
    {
        $this->respond(202, ['transaction' => ['id' => 'abc']]);
        $this->respond(202, ['data' => ['fields' => [], 'values' => []]]);
        $this->failCommit = true;

        try {
            $this->driver('http://localhost')->createSession()->writeTransaction(
                static fn (TransactionInterface $tsx) => $tsx->run('CREATE (n)')
            );
            self::fail('Expected an incomplete commit');
        } catch (IncompleteCommitException) {
        }

        self::assertCount(3, $this->requests);
        self::assertSame('/db/neo4j/query/v2/tx/abc/commit', $this->request(2)->getUri()->getPath());
    }

    public function testTransactionMetadataIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Transaction metadata is not supported by the Query API driver.');

        $this->driver('http://localhost')->createSession()->run('RETURN 1', [], TransactionConfiguration::create(null, ['app' => 'test']));
    }

    public function testRedirectsAreRefused(): void
    {
        $this->responses[] = new Response(302, ['Location' => 'http://example.com/elsewhere']);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Query API refused a redirect');
        $this->driver('http://localhost')->createSession()->run('RETURN 1');
    }

    public function testBasicAuthRejectsColonInUsername(): void
    {
        $auth = new BasicAuth('neo:4j', 'secret', null);

        $this->expectException(InvalidArgumentException::class);
        $request = new Request('GET', 'http://localhost');
        $auth->authenticateHttp($request, $request->getUri(), 'php');
    }

    public function testVerifyConnectivity(): void
    {
        $driver = $this->driver('https://example.com');

        self::assertTrue($driver->verifyConnectivity());
        self::assertSame('Neo4j/5.26.0', $driver->getServerInfo()->getAgent());
        self::assertCount(1, $this->discoveryRequests);
        self::assertSame('https://example.com:7473/', (string) $this->discoveryRequest(0)->getUri());
        self::assertSame('', $this->discoveryRequest(0)->getHeaderLine('Authorization'));
    }

    public function testVerifyConnectivityFails(): void
    {
        $this->discovery = new Response(503);

        self::assertFalse($this->driver('http://localhost')->verifyConnectivity());
    }

    public function testAuraUsesPort443(): void
    {
        $this->driver('https://abcd1234.databases.neo4j.io')->verifyConnectivity();

        self::assertSame('https://abcd1234.databases.neo4j.io:443/', (string) $this->discoveryRequest(0)->getUri());
    }

    private function driver(string $uri): HttpDriver
    {
        return HttpDriver::create($uri, $this->configuration());
    }

    private function configuration(): DriverConfiguration
    {
        $factory = new Psr17Factory();
        $client = new class($this->requests, $this->responses, $this->discoveryRequests, $this->discovery, $this->networkFailures, $this->failCommit) implements ClientInterface {
            /**
             * @param list<RequestInterface>  $requests
             * @param list<ResponseInterface> $responses
             * @param list<RequestInterface>  $discoveryRequests
             */
            public function __construct(
                private array &$requests,
                private array &$responses,
                private array &$discoveryRequests,
                private ResponseInterface &$discovery,
                private int &$networkFailures,
                private bool &$failCommit,
            ) {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                if ($request->getMethod() === 'GET' && $request->getUri()->getPath() === '/') {
                    $this->discoveryRequests[] = $request;

                    return $this->discovery;
                }

                $this->requests[] = $request;
                if ($this->failCommit && str_ends_with($request->getUri()->getPath(), '/commit')) {
                    throw new TestNetworkException($request);
                }
                if ($this->networkFailures > 0) {
                    --$this->networkFailures;

                    throw new TestNetworkException($request);
                }

                return array_shift($this->responses) ?? new Response(500);
            }
        };

        return DriverConfiguration::default()->withHttpPsrBindings(new HttpPsrBindings($client, $factory, $factory));
    }

    /**
     * @param array<string, string> $headers
     */
    private function respond(int $status, array $body, array $headers = []): void
    {
        $this->responses[] = new Response($status, ['Content-Type' => 'application/vnd.neo4j.query'] + $headers, json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function request(int $index): RequestInterface
    {
        $request = $this->requests[$index] ?? null;
        self::assertNotNull($request, 'No request sent at index '.$index);

        return $request;
    }

    private function discoveryRequest(int $index): RequestInterface
    {
        $request = $this->discoveryRequests[$index] ?? null;
        self::assertNotNull($request, 'No discovery request sent at index '.$index);

        return $request;
    }

    private function body(RequestInterface $request): array
    {
        return json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}

final class TestNetworkException extends RuntimeException implements NetworkExceptionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
    ) {
        parent::__construct('connection reset');
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
