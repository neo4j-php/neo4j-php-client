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

namespace Laudis\Neo4j\Http;

use InvalidArgumentException;

use function is_string;

use Laudis\Neo4j\Authentication\Authenticate;
use Laudis\Neo4j\Common\Uri;
use Laudis\Neo4j\Contracts\AuthenticateInterface;
use Laudis\Neo4j\Contracts\DriverInterface;
use Laudis\Neo4j\Contracts\HttpAuthenticateInterface;
use Laudis\Neo4j\Contracts\SessionInterface;
use Laudis\Neo4j\Databags\DriverConfiguration;
use Laudis\Neo4j\Databags\ServerInfo;
use Laudis\Neo4j\Databags\SessionConfiguration;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Formatter\SummarizedResultFormatter;
use Psr\Http\Message\UriInterface;
use Psr\Log\LogLevel;
use Throwable;

/**
 * Driver for the Neo4j Query API (HTTP).
 *
 * Every request is a self-contained HTTP call, so there are no connections to pool or close.
 *
 * @see https://neo4j.com/docs/query-api/current/
 */
final class HttpDriver implements DriverInterface
{
    public function __construct(
        private readonly UriInterface $uri,
        private readonly QueryApiConnection $connection,
        private readonly QueryApiResultFormatter $formatter,
    ) {
    }

    public static function create(string|UriInterface $uri, ?DriverConfiguration $configuration = null, ?AuthenticateInterface $authenticate = null, ?SummarizedResultFormatter $formatter = null): self
    {
        if (is_string($uri)) {
            $uri = Uri::create($uri);
        }

        $configuration ??= DriverConfiguration::default();
        $authenticate ??= Authenticate::fromUrl($uri, $configuration->getLogger());
        if (!$authenticate instanceof HttpAuthenticateInterface) {
            throw new InvalidArgumentException(sprintf('%s is not supported by the HTTP driver', $authenticate::class));
        }

        $connection = new QueryApiConnection(
            QueryApiConnection::normalizeBaseUri($uri),
            $configuration->getHttpPsrBindings(),
            $authenticate,
            $configuration->getUserAgent(),
            $configuration->getLogger(),
        );

        return new self($uri, $connection, QueryApiResultFormatter::create($formatter));
    }

    /**
     * @psalm-mutation-free
     */
    public function createSession(?SessionConfiguration $config = null): SessionInterface
    {
        $sessionConfig = SessionConfiguration::fromUri($this->uri, $this->connection->getLogger());
        if ($config !== null) {
            $sessionConfig = $sessionConfig->merge($config);
        }

        return new HttpSession($sessionConfig, $this->connection, $this->formatter);
    }

    public function verifyConnectivity(?SessionConfiguration $config = null): bool
    {
        try {
            $this->connection->fetchServerInfo();
        } catch (Throwable $e) {
            $this->connection->getLogger()?->log(LogLevel::WARNING, 'Could not connect to server on URI '.$this->connection->getBaseUri()->__toString(), ['error' => $e]);

            return false;
        }

        return true;
    }

    public function getServerInfo(?SessionConfiguration $config = null): ServerInfo
    {
        return $this->connection->fetchServerInfo();
    }

    public function executeQuery(string $cypher, array $parameters = [], ?SessionConfiguration $config = null): SummarizedResult
    {
        $session = $this->createSession($config);

        try {
            return $session->executeQuery($cypher, $parameters);
        } finally {
            $session->close();
        }
    }

    public function closeConnections(): void
    {
    }
}
