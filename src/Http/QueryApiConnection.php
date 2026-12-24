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

use function is_array;
use function is_string;
use function json_decode;
use function json_encode;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;

use JsonException;
use Laudis\Neo4j\Common\Neo4jLogger;
use Laudis\Neo4j\Contracts\HttpAuthenticateInterface;
use Laudis\Neo4j\Databags\HttpPsrBindings;
use Laudis\Neo4j\Databags\Neo4jError;
use Laudis\Neo4j\Databags\ServerInfo;
use Laudis\Neo4j\Enum\ConnectionProtocol;
use Laudis\Neo4j\Exception\Neo4jException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LogLevel;

use function rawurlencode;
use function rtrim;
use function sprintf;

use stdClass;

use function str_ends_with;

use UnexpectedValueException;

/**
 * Sends requests to the Neo4j Query API (v2) of a single server.
 *
 * @see https://neo4j.com/docs/query-api/current/
 */
final class QueryApiConnection
{
    /**
     * Typed JSON media type. The unversioned variant is understood by every server that has the Query API.
     */
    public const MEDIA_TYPE = 'application/vnd.neo4j.query';
    public const CLUSTER_AFFINITY_HEADER = 'neo4j-cluster-affinity';

    private const DEFAULT_HTTP_PORT = 7474;
    private const DEFAULT_HTTPS_PORT = 7473;
    private const AURA_HOST_SUFFIX = '.neo4j.io';
    private const UNKNOWN_ERROR = 'Neo.DatabaseError.General.UnknownError';

    private ?ServerInfo $serverInfo = null;

    public function __construct(
        private readonly UriInterface $baseUri,
        private readonly HttpPsrBindings $bindings,
        private readonly HttpAuthenticateInterface $auth,
        private readonly string $userAgent,
        private readonly ?Neo4jLogger $logger,
    ) {
    }

    /**
     * Strips credentials, query and fragment from the configured uri and fills in the default port.
     *
     * Self-managed servers listen on 7474 (http) and 7473 (https); Aura only serves HTTPS on 443.
     */
    public static function normalizeBaseUri(UriInterface $uri): UriInterface
    {
        $scheme = $uri->getScheme();
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new InvalidArgumentException('The Query API requires an http or https uri, got: '.$scheme);
        }

        $base = $uri->withUserInfo('')->withQuery('')->withFragment('')->withPath(rtrim($uri->getPath(), '/'));
        if ($base->getPort() !== null) {
            return $base;
        }

        if ($scheme === 'http') {
            return $base->withPort(self::DEFAULT_HTTP_PORT);
        }

        return $base->withPort(str_ends_with($uri->getHost(), self::AURA_HOST_SUFFIX) ? 443 : self::DEFAULT_HTTPS_PORT);
    }

    public function getBaseUri(): UriInterface
    {
        return $this->baseUri;
    }

    public function getLogger(): ?Neo4jLogger
    {
        return $this->logger;
    }

    public static function queryPath(string $database): string
    {
        return '/db/'.rawurlencode($database).'/query/v2';
    }

    public static function transactionPath(string $database, ?string $transactionId = null, bool $commit = false): string
    {
        $path = self::queryPath($database).'/tx';
        if ($transactionId !== null) {
            $path .= '/'.rawurlencode($transactionId);
        }

        return $commit ? $path.'/commit' : $path;
    }

    /**
     * @param array<string, mixed>|stdClass|null $body
     *
     * @throws Neo4jException           when the server reports errors
     * @throws ClientExceptionInterface when the request could not be sent
     */
    public function request(string $method, string $path, array|stdClass|null $body = null, ?string $clusterAffinity = null): QueryApiResponse
    {
        $request = $this->bindings->getRequestFactory()
            ->createRequest($method, $this->baseUri->withPath($this->baseUri->getPath().$path))
            ->withHeader('Accept', self::MEDIA_TYPE)
            // Without a content type the server answers with an UnknownError, even for requests without a body.
            ->withHeader('Content-Type', self::MEDIA_TYPE);
        $request = $this->auth->authenticateHttp($request, $this->baseUri, $this->userAgent);

        if ($body !== null) {
            $request = $request
                ->withBody($this->bindings->getStreamFactory()->createStream(
                    json_encode($body === [] ? new stdClass() : $body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)
                ));
        }

        if ($clusterAffinity !== null) {
            $request = $request->withHeader(self::CLUSTER_AFFINITY_HEADER, $clusterAffinity);
        }

        $this->logger?->log(LogLevel::DEBUG, 'Query API request', ['method' => $method, 'path' => $path]);
        $response = $this->bindings->getClient()->sendRequest($request);

        $affinity = $response->getHeaderLine(self::CLUSTER_AFFINITY_HEADER);

        return new QueryApiResponse($this->interpret($response), $affinity === '' ? null : $affinity);
    }

    /**
     * Fetches the discovery document from the server root (unauthenticated).
     *
     * @throws ClientExceptionInterface
     *
     * @return array<string, mixed>
     */
    public function discover(): array
    {
        $request = $this->bindings->getRequestFactory()
            ->createRequest('GET', $this->baseUri->withPath($this->baseUri->getPath().'/'))
            ->withHeader('Accept', 'application/json')
            ->withHeader('User-Agent', $this->userAgent);

        return $this->interpret($this->bindings->getClient()->sendRequest($request));
    }

    /**
     * Server information from the discovery endpoint, fetched once per connection.
     */
    public function fetchServerInfo(): ServerInfo
    {
        if ($this->serverInfo === null) {
            $version = $this->discover()['neo4j_version'] ?? null;
            $agent = is_string($version) && $version !== '' ? 'Neo4j/'.$version : 'Neo4j';
            $this->serverInfo = new ServerInfo($this->baseUri, ConnectionProtocol::HTTP(), $agent);
        }

        return $this->serverInfo;
    }

    /**
     * Like {@see fetchServerInfo()}, but never fails: result summaries should not break on a missing discovery endpoint.
     */
    public function getServerInfo(): ServerInfo
    {
        try {
            return $this->fetchServerInfo();
        } catch (ClientExceptionInterface|Neo4jException|UnexpectedValueException $e) {
            $this->logger?->log(LogLevel::DEBUG, 'Could not read Query API discovery document', ['exception' => $e]);

            return new ServerInfo($this->baseUri, ConnectionProtocol::HTTP(), 'Neo4j');
        }
    }

    /**
     * Turns the response into its decoded body, throwing on errors.
     *
     * The Query API reports query failures with an `errors` list, using 202 on some versions and 4xx on others.
     *
     * @throws Neo4jException
     *
     * @return array<string, mixed>
     */
    private function interpret(ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        $contents = (string) $response->getBody();

        $body = [];
        if ($contents !== '') {
            try {
                $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new UnexpectedValueException(sprintf('Query API returned an invalid response (HTTP %d)', $status), 0, $e);
            }
            if (!is_array($decoded)) {
                throw new UnexpectedValueException(sprintf('Query API returned an invalid response (HTTP %d)', $status));
            }
            /** @var array<string, mixed> $body */
            $body = $decoded;
        }

        $errors = $body['errors'] ?? [];
        if (is_array($errors) && $errors !== []) {
            throw new Neo4jException(array_values(array_map(self::toError(...), $errors)));
        }

        if ($status === 401) {
            throw new Neo4jException([Neo4jError::fromMessageAndCode('Neo.ClientError.Security.Unauthorized', $response->getReasonPhrase())]);
        }

        if ($status >= 300 && $status < 400) {
            throw new UnexpectedValueException(sprintf('Query API refused a redirect (HTTP %d)', $status));
        }

        if ($status >= 400) {
            throw new UnexpectedValueException(sprintf('Query API request failed with HTTP %d %s', $status, $response->getReasonPhrase()));
        }

        return $body;
    }

    private static function toError(mixed $error): Neo4jError
    {
        $error = is_array($error) ? $error : [];
        $code = $error['code'] ?? null;
        $code = is_string($code) ? $code : self::UNKNOWN_ERROR;
        $message = $error['message'] ?? null;
        $message = is_string($message) ? $message : null;

        try {
            return Neo4jError::fromMessageAndCode($code, $message);
        } catch (InvalidArgumentException) {
            return Neo4jError::fromMessageAndCode(self::UNKNOWN_ERROR, $message ?? $code);
        }
    }
}
