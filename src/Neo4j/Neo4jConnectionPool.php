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

namespace Laudis\Neo4j\Neo4j;

use Bolt\error\ConnectException;

use function count;

use Exception;
use Generator;

use function implode;
use function is_string;

use Laudis\Neo4j\Bolt\BoltConnection;
use Laudis\Neo4j\Bolt\ConnectionPool;
use Laudis\Neo4j\BoltFactory;
use Laudis\Neo4j\Common\Cache;
use Laudis\Neo4j\Common\GeneratorHelper;
use Laudis\Neo4j\Common\Neo4jLogger;
use Laudis\Neo4j\Common\Uri;
use Laudis\Neo4j\Contracts\AddressResolverInterface;
use Laudis\Neo4j\Contracts\AuthenticateInterface;
use Laudis\Neo4j\Contracts\ConnectionInterface;
use Laudis\Neo4j\Contracts\ConnectionPoolInterface;
use Laudis\Neo4j\Contracts\DriverInterface;
use Laudis\Neo4j\Contracts\SemaphoreInterface;
use Laudis\Neo4j\Databags\ConnectionRequestData;
use Laudis\Neo4j\Databags\DriverConfiguration;
use Laudis\Neo4j\Databags\SessionConfiguration;
use Laudis\Neo4j\Enum\AccessMode;
use Laudis\Neo4j\Enum\RoutingRoles;
use Psr\Http\Message\UriInterface;
use Psr\Log\LogLevel;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;

use function shuffle;
use function sprintf;
use function str_replace;
use function time;

/**
 * Connection pool for with auto client-side routing.
 *
 * @psalm-import-type BasicDriver from DriverInterface
 *
 * @implements ConnectionPoolInterface<BoltConnection>
 */
/** @implements ConnectionPoolInterface<BoltConnection> */
final class Neo4jConnectionPool implements ConnectionPoolInterface
{
    /** @var array<string, ConnectionPool> */
    private static array $pools = [];

    /** @var array<string, string> */
    private readonly array $routingContext;

    public function __construct(
        private readonly SemaphoreInterface $semaphore,
        private readonly BoltFactory $factory,
        private readonly ConnectionRequestData $data,
        private readonly CacheInterface $cache,
        private readonly AddressResolverInterface $resolver,
        private readonly ?Neo4jLogger $logger,
        private readonly float $acquireConnectionTimeout,
        private readonly ?float $connectionLivenessCheckTimeout = null,
    ) {
        $this->routingContext = $data->getRoutingContext() !== []
            ? $data->getRoutingContext()
            : RoutingContext::fromUri($data->getUri());
    }

    public static function create(
        UriInterface $uri,
        AuthenticateInterface $auth,
        DriverConfiguration $conf,
        AddressResolverInterface $resolver,
        SemaphoreInterface $semaphore,
    ): self {
        return new self(
            $semaphore,
            BoltFactory::create($conf->getLogger(), null, $conf->getClock()),
            new ConnectionRequestData(
                $uri->getHost(),
                $uri,
                $auth,
                $conf->getUserAgent(),
                $conf->getSslConfiguration(),
                $conf->getSocketTimeoutSecondsExplicit(),
                $conf->isTelemetryEnabled(),
                RoutingContext::fromUri($uri),
            ),
            Cache::getInstance(),
            $resolver,
            $conf->getLogger(),
            $conf->getAcquireConnectionTimeout(),
            $conf->getConnectionLivenessCheckTimeout(),
        );
    }

    public function createOrGetPool(string $hostname, UriInterface $uri): ConnectionPool
    {
        $data = new ConnectionRequestData(
            $hostname,
            $uri,
            $this->data->getAuth(),
            $this->data->getUserAgent(),
            $this->data->getSslConfig(),
            $this->data->getSocketTimeoutSeconds(),
            $this->data->isTelemetryEnabled(),
            $this->routingContext,
        );

        $key = $this->createKey($data);
        if (!array_key_exists($key, self::$pools)) {
            self::$pools[$key] = new ConnectionPool(
                $this->semaphore,
                $this->factory,
                $data,
                $this->logger,
                $this->acquireConnectionTimeout,
                $this->connectionLivenessCheckTimeout,
            );
        }

        return self::$pools[$key];
    }

    /**
     * @throws Exception
     *
     * @return Generator<int, float, bool, BoltConnection>
     */
    public function acquire(SessionConfiguration $config): Generator
    {
        $key = $this->createKey($this->data, $config);

        /** @var RoutingTable|null $table */
        $table = $this->cache->get($key);
        $triedAddresses = [];

        $latestError = null;

        // Fetch when there is no cached table, or when the session has not named a
        // database yet (home-database resolution). Session pins the resolved name after
        // the first acquire, so later acquires in that session reuse the cache. A new
        // session with database === null still contacts the router: that refreshes home
        // DB (e.g. after re-auth) and runs the pool liveness probe (RESET) on the router
        // connection — required by TestKit TestLivenessCheckRouting.
        if ($table === null || $config->getDatabase() === null) {
            $this->getLogger()?->log(LogLevel::DEBUG, 'Fetching routing table', [
                'database' => $config->getDatabase(),
            ]);

            $addresses = $this->getAddresses($this->data->getUri()->getHost());
            foreach ($addresses as $address) {
                $triedAddresses[] = $address;

                $pool = $this->createOrGetPool(
                    $this->data->getUri()->getHost(),
                    $this->data->getUri()->withHost($address)
                );
                try {
                    /**
                     * @var BoltConnection $connection
                     *
                     * @psalm-suppress UnnecessaryVarAnnotation
                     */
                    // Acquire with a database-agnostic config so the router connection can be
                    // reused for later ROUTEs regardless of the requesting session database.
                    // forRouting skips access-mode/database reuse checks: ROUTE is not bound
                    // to the session that opened the socket, and TestKit contact-point stubs
                    // accept only one connection.
                    $routerSessionConfig = SessionConfiguration::default();
                    if ($config->getAccessMode() !== null) {
                        $routerSessionConfig = $routerSessionConfig->withAccessMode($config->getAccessMode());
                    }
                    $connection = GeneratorHelper::getReturnFromGenerator($pool->acquire($routerSessionConfig, true));
                    $table = $this->routingTable($connection, $config);

                    $this->getLogger()?->log(LogLevel::DEBUG, 'Successfully fetched routing table', [
                        'ttl' => $table->getTtl(),
                        'database' => $table->getDatabase(),
                        'leaders' => $table->getWithRole(RoutingRoles::LEADER()),
                        'followers' => $table->getWithRole(RoutingRoles::FOLLOWER()),
                        'routers' => $table->getWithRole(RoutingRoles::ROUTE()),
                    ]);
                } catch (ConnectException $e) {
                    $this->getLogger()?->log(LogLevel::WARNING, 'Failed to connect to address', [
                        'address' => $address,
                        'error' => $e->getMessage(),
                    ]);
                    $latestError = $e;
                    continue; // We continue if something is wrong with the current server
                }

                $this->cache->set($key, $table, $table->getTtl());
                $resolvedDatabase = $table->getDatabase();
                if ($config->getDatabase() === null && $resolvedDatabase !== null) {
                    $resolvedKey = $this->createKey($this->data, $config->withDatabase($resolvedDatabase));
                    $this->cache->set($resolvedKey, $table, $table->getTtl());
                }
                break;
            }
        }

        if ($table === null) {
            throw new RuntimeException(sprintf('Cannot connect to host: "%s". Hosts tried: "%s"', $this->data->getUri()->getHost(), implode('", "', $triedAddresses)), previous: $latestError);
        }

        return $this->acquireFromRoutingTable($table, $config);
    }

    /**
     * Connect to a cluster member for the session access mode, trying every
     * advertised address. TestKit routing tables list extra readers/writers
     * that are not started; official drivers fail over to the reachable one.
     *
     * @return Generator<int, float, bool, BoltConnection>
     */
    private function acquireFromRoutingTable(RoutingTable $table, SessionConfiguration $config): Generator
    {
        $addresses = $this->serversForMode($table, $config->getAccessMode());
        shuffle($addresses);

        $triedAddresses = [];
        $latestError = null;

        foreach ($addresses as $address) {
            $triedAddresses[] = $address;
            $server = Uri::create($address);
            if ($server->getScheme() === '') {
                $server = $server->withScheme($this->data->getUri()->getScheme());
            }

            $this->getLogger()?->log(LogLevel::DEBUG, 'Acquiring connection from server', [
                'server' => (string) $server,
                'access_mode' => $config->getAccessMode()?->getValue(),
            ]);

            try {
                $generator = $this->createOrGetPool($this->data->getUri()->getHost(), $server)->acquire($config);
                while ($generator->valid()) {
                    /** @var float $waitTime */
                    $waitTime = $generator->current();
                    /** @var bool|null $resume */
                    $resume = yield $waitTime;
                    if ($resume === false) {
                        $generator->send(false);

                        break;
                    }
                    $generator->next();
                }

                return $generator->getReturn();
            } catch (ConnectException $e) {
                $this->getLogger()?->log(LogLevel::WARNING, 'Failed to connect to routed server', [
                    'address' => $address,
                    'error' => $e->getMessage(),
                ]);
                $this->removeFailedServer($config, $address);
                $latestError = $e;
            }
        }

        throw new RuntimeException(sprintf('Cannot connect to host: "%s". Hosts tried: "%s"', $this->data->getUri()->getHost(), implode('", "', $triedAddresses)), previous: $latestError);
    }

    public function getLogger(): ?Neo4jLogger
    {
        return $this->logger;
    }

    /**
     * Get the current routing table from cache for the given session configuration.
     *
     * @return RoutingTable|null The cached routing table, or null if not yet initialized
     */
    public function getRoutingTable(SessionConfiguration $config): ?RoutingTable
    {
        $key = $this->createKey($this->data, $config);
        /** @var RoutingTable|null $table */
        $table = $this->cache->get($key);

        return $table;
    }

    /**
     * Clear the cached routing table for the given session configuration.
     * This forces a new routing table to be fetched on the next acquire() call.
     */
    public function clearRoutingTable(SessionConfiguration $config): void
    {
        $key = $this->createKey($this->data, $config);
        $deleted = $this->cache->delete($key);

        $this->getLogger()?->log(LogLevel::INFO, 'Cleared routing table from cache', [
            'key' => $key,
            'deleted' => $deleted,
        ]);
    }

    /**
     * Remove a failed server from the routing table.
     * This removes the server from all roles (leader, follower, router) and updates the cache.
     *
     * @param SessionConfiguration $config        The session configuration
     * @param string               $serverAddress The address of the failed server (e.g., "172.18.0.3:9010")
     */
    public function removeFailedServer(SessionConfiguration $config, string $serverAddress): void
    {
        $key = $this->createKey($this->data, $config);
        /** @var RoutingTable|null $table */
        $table = $this->cache->get($key);

        if ($table !== null) {
            $this->getLogger()?->log(LogLevel::WARNING, 'Removing failed server from routing table', [
                'server' => $serverAddress,
            ]);

            // Remove the server and update cache
            $updatedTable = $table->removeServer($serverAddress);

            // Only update cache if the table actually changed
            if ($updatedTable !== $table) {
                $this->cache->set($key, $updatedTable, $updatedTable->getTtl());

                $this->getLogger()?->log(LogLevel::INFO, 'Updated routing table after removing failed server', [
                    'server' => $serverAddress,
                    'remaining_leaders' => $updatedTable->getWithRole(RoutingRoles::LEADER()),
                    'remaining_followers' => $updatedTable->getWithRole(RoutingRoles::FOLLOWER()),
                    'remaining_routers' => $updatedTable->getWithRole(RoutingRoles::ROUTE()),
                ]);
            }
        }
    }

    /**
     * Check if a server exists in the routing table.
     *
     * @param SessionConfiguration $config        The session configuration
     * @param string               $serverAddress The address of the server to check
     *
     * @return bool True if the server exists in the routing table, false otherwise
     */
    public function hasServer(SessionConfiguration $config, string $serverAddress): bool
    {
        $table = $this->getRoutingTable($config);

        if ($table === null) {
            return false;
        }

        return $table->hasServer($serverAddress);
    }

    /**
     * @throws Exception
     *
     * @return list<string>
     */
    private function serversForMode(RoutingTable $table, ?AccessMode $mode): array
    {
        if ($mode === null || AccessMode::WRITE() === $mode) {
            $servers = $table->getWithRole(RoutingRoles::LEADER());
        } else {
            $servers = $table->getWithRole(RoutingRoles::FOLLOWER());
        }

        if (count($servers) === 0) {
            throw new RuntimeException(sprintf('No servers available for access mode: %s', $mode?->getValue() ?? 'WRITE'));
        }

        return $servers;
    }

    /**
     * @throws Exception
     */
    private function routingTable(BoltConnection $connection, SessionConfiguration $config): RoutingTable
    {
        $bolt = $connection->protocol();

        $routeExtra = $this->buildRouteExtra($config);
        $bookmarks = array_values(array_unique($config->getRoutingBookmarks()));
        $this->getLogger()?->log(LogLevel::DEBUG, 'ROUTE', [
            'db' => $routeExtra['db'] ?? null,
            'bookmarks' => $bookmarks,
        ]);
        // Bolt ROUTE is: routing map, bookmarks list, extra map (db/imp_user only).
        $response = $bolt->route($this->routingContext, $bookmarks, $routeExtra)->getResponse();
        $connection->handleResponse($response);

        /** @var array{rt?: array{servers: list<array{addresses: list<string>, role:string}>, ttl: int, db?: string}} $route */
        $route = $response->content;
        if (!array_key_exists('rt', $route)) {
            throw new RuntimeException('Routing table missing from ROUTE response');
        }

        ['servers' => $servers, 'ttl' => $ttl] = $route['rt'];
        $ttl += time();
        $database = $route['rt']['db'] ?? null;
        if (!is_string($database) || $database === '') {
            $database = null;
        }

        return new RoutingTable($servers, $ttl, $database);
    }

    /**
     * @return array{db?: string}
     */
    private function buildRouteExtra(SessionConfiguration $config): array
    {
        $extra = [];
        $database = $config->getDatabase();
        if ($database !== null) {
            $extra['db'] = $database;
        }

        return $extra;
    }

    public function release(ConnectionInterface $connection): void
    {
        $this->createOrGetPool($connection->getServerAddress()->getHost(), $connection->getServerAddress())->release(
            $connection
        );
    }

    private function createKey(ConnectionRequestData $data, ?SessionConfiguration $config = null): string
    {
        $uri = $data->getUri();

        $key = implode(
            ':',
            array_filter(
                [
                    $data->getUserAgent(),
                    $uri->getHost(),
                    $config?->getDatabase(),
                    $uri->getPort() ?? '7687',
                ]
            )
        );

        return str_replace([
            '{',
            '}',
            '(',
            ')',
            '/',
            '\\',
            '@',
            ':',
        ], '|', $key);
    }

    private function closeBoltPools(): void
    {
        $this->getLogger()?->log(LogLevel::DEBUG, 'Closing bolt connection pools');

        foreach (self::$pools as $pool) {
            $pool->close();
        }
        self::$pools = [];
    }

    public function close(): void
    {
        $this->getLogger()?->log(LogLevel::INFO, 'Closing all connection pools');

        $this->closeBoltPools();
        $this->cache->clear();
    }

    /**
     * @return Generator<string>
     */
    private function getAddresses(string $host): Generator
    {
        // Prefer the DNS name for TLS (Aura rejects IP-only peer names).
        yield $host;

        $resolved = gethostbyname($host);
        if ($resolved !== $host) {
            yield $resolved;
        }

        yield from $this->resolver->getAddresses($host);
    }
}
