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

namespace Laudis\Neo4j\Databags;

use function call_user_func;

use Composer\InstalledVersions;

use function function_exists;

use InvalidArgumentException;

use function is_callable;

use Laudis\Neo4j\Common\Cache;
use Laudis\Neo4j\Common\MonotonicClock;
use Laudis\Neo4j\Common\Neo4jLogger;
use Laudis\Neo4j\Common\SemaphoreFactory;
use Laudis\Neo4j\Contracts\SemaphoreFactoryInterface;
use Laudis\Neo4j\Enum\SocketType;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\SimpleCache\CacheInterface;

use function sprintf;

/**
 * Configuration object for the driver.
 */
final class DriverConfiguration
{
    public const DEFAULT_USER_AGENT = 'neo4j-php-client/%s';
    public const DEFAULT_POOL_SIZE = 0x2F;
    public const DEFAULT_CACHE_IMPLEMENTATION = Cache::class;
    public const DEFAULT_ACQUIRE_CONNECTION_TIMEOUT = 2.0;
    public const DEFAULT_SOCKET_TIMEOUT = 30.0;
    /** Suggested idle seconds before a pooled connection is probed. The check is off unless set. */
    public const DEFAULT_CONNECTION_LIVENESS_CHECK_TIMEOUT = 60.0;
    /** @var callable():(CacheInterface|null)|CacheInterface|null */
    private $cache;
    /** @var callable():(SemaphoreFactoryInterface|null)|SemaphoreFactoryInterface|null */
    private $semaphoreFactory;
    private ?Neo4jLogger $logger;
    private ?SocketType $socketType;
    private ?MonotonicClock $clock;
    private ?HttpPsrBindings $httpPsrBindings = null;

    /**
     * @param callable():(CacheInterface|null)|CacheInterface|null                       $cache
     * @param callable():(SemaphoreFactoryInterface|null)|SemaphoreFactoryInterface|null $semaphore
     * @param string|null                                                                $logLevel   The log level to use. If null, LogLevel::INFO is used.
     * @param SocketType|null                                                            $socketType the socket type to use (SocketType::SOCKETS(), SocketType::STREAM(), or null for auto-detect)
     *
     * @psalm-external-mutation-free
     */
    public function __construct(
        private ?string $userAgent,
        private SslConfiguration $sslConfig,
        private ?int $maxPoolSize,
        CacheInterface|callable|null $cache,
        private ?float $acquireConnectionTimeout,
        callable|SemaphoreFactoryInterface|null $semaphore,
        ?string $logLevel,
        ?LoggerInterface $logger,
        ?SocketType $socketType = null,
        private ?float $socketTimeoutSeconds = null,
        private bool $telemetryEnabled = true,
        private ?float $connectionLivenessCheckTimeout = null,
        ?MonotonicClock $clock = null,
    ) {
        $this->cache = $cache;
        $this->semaphoreFactory = $semaphore;
        if ($logger !== null) {
            $this->logger = new Neo4jLogger($logLevel ?? LogLevel::INFO, $logger);
        } else {
            $this->logger = null;
        }
        $this->socketType = $socketType;
        $this->clock = $clock;
    }

    /**
     * @pure
     */
    public static function create(
        ?string $userAgent,
        SslConfiguration $sslConfig,
        int $maxPoolSize,
        CacheInterface $cache,
        float $acquireConnectionTimeout,
        SemaphoreFactoryInterface $semaphore,
        ?string $logLevel,
        ?LoggerInterface $logger,
        ?SocketType $socketType = null,
    ): self {
        return new self(
            $userAgent,
            $sslConfig,
            $maxPoolSize,
            $cache,
            $acquireConnectionTimeout,
            $semaphore,
            $logLevel,
            $logger,
            $socketType
        );
    }

    /**
     * Creates a default configuration with a user agent based on the driver version
     * auto-detected from the environment.
     *
     * @pure
     */
    public static function default(): self
    {
        return new self(
            null,
            SslConfiguration::default(),
            null,
            null,
            null,
            null,
            null,
            null
        );
    }

    /**
     * @psalm-mutation-free
     */
    public function getUserAgent(): string
    {
        if ($this->userAgent === null) {
            if (function_exists('InstalledVersions::getPrettyVersion')) {
                /** @psalm-suppress ImpureMethodCall */
                $version = InstalledVersions::getPrettyVersion('laudis/neo4j-php-client') ?? 'provided/replaced';
            } else {
                $version = '2';
            }

            return sprintf(self::DEFAULT_USER_AGENT, $version);
        }

        return $this->userAgent;
    }

    /**
     * Creates a new configuration with the provided user agent.
     *
     * @param string|null $userAgent
     *
     * @psalm-immutable
     */
    public function withUserAgent($userAgent): self
    {
        $tbr = clone $this;
        $tbr->userAgent = $userAgent;

        return $tbr;
    }

    /**
     * @psalm-immutable
     */
    public function withSslConfiguration(SslConfiguration $config): self
    {
        $tbr = clone $this;
        $tbr->sslConfig = $config;

        return $tbr;
    }

    /**
     * @psalm-immutable
     */
    public function getSslConfiguration(): SslConfiguration
    {
        return $this->sslConfig;
    }

    public function getMaxPoolSize(): int
    {
        return $this->maxPoolSize ?? self::DEFAULT_POOL_SIZE;
    }

    /**
     * @psalm-immutable
     */
    public function withMaxPoolSize(?int $maxPoolSize): self
    {
        $tbr = clone $this;
        $tbr->maxPoolSize = $maxPoolSize;

        return $tbr;
    }

    /**
     * @param callable():(CacheInterface|null)|CacheInterface|null $cache
     *
     * @psalm-immutable
     */
    public function withCache($cache): self
    {
        $tbr = clone $this;
        $tbr->cache = $cache;

        return $tbr;
    }

    public function getCache(): CacheInterface
    {
        $this->cache = (is_callable($this->cache)) ? call_user_func($this->cache) : $this->cache;

        return $this->cache ??= Cache::getInstance();
    }

    public function getSemaphoreFactory(): SemaphoreFactoryInterface
    {
        $this->semaphoreFactory = (is_callable($this->semaphoreFactory)) ? call_user_func(
            $this->semaphoreFactory
        ) : $this->semaphoreFactory;

        return $this->semaphoreFactory ??= SemaphoreFactory::getInstance();
    }

    /**
     * @psalm-immutable
     */
    public function getAcquireConnectionTimeout(): float
    {
        return $this->acquireConnectionTimeout ??= self::DEFAULT_ACQUIRE_CONNECTION_TIMEOUT;
    }

    /**
     * @psalm-immutable
     */
    public function withAcquireConnectionTimeout(?float $acquireConnectionTimeout): self
    {
        $tbr = clone $this;
        $tbr->acquireConnectionTimeout = $acquireConnectionTimeout;

        return $tbr;
    }

    /**
     * @param callable():(SemaphoreFactoryInterface|null)|SemaphoreFactoryInterface|null $factory
     *
     * @psalm-immutable
     */
    public function withSemaphoreFactory($factory): self
    {
        $tbr = clone $this;
        $tbr->semaphoreFactory = $factory;

        return $tbr;
    }

    /**
     * @psalm-immutable
     */
    public function getLogger(): ?Neo4jLogger
    {
        return $this->logger;
    }

    public function withLogger(?string $logLevel, ?LoggerInterface $logger): self
    {
        $tbr = clone $this;
        $tbr->logger = new Neo4jLogger($logLevel ?? LogLevel::INFO, $logger);

        return $tbr;
    }

    /**
     * @psalm-immutable
     */
    public function getSocketType(): ?SocketType
    {
        return $this->socketType;
    }

    /**
     * @psalm-immutable
     */
    public function withSocketType(?SocketType $socketType): self
    {
        $tbr = clone $this;
        $tbr->socketType = $socketType;

        return $tbr;
    }

    /**
     * Default socket/recv timeout in seconds when server does not provide connection.recv_timeout_seconds hint.
     *
     * @psalm-mutation-free
     */
    public function getSocketTimeoutSeconds(): float
    {
        return $this->socketTimeoutSeconds ?? self::DEFAULT_SOCKET_TIMEOUT;
    }

    /**
     * Returns the explicitly configured socket timeout, or null if not set.
     * Used to determine precedence: driver config overrides server hint.
     *
     * @psalm-mutation-free
     */
    public function getSocketTimeoutSecondsExplicit(): ?float
    {
        return $this->socketTimeoutSeconds;
    }

    /**
     * @psalm-immutable
     */
    public function withSocketTimeoutSeconds(?float $seconds): self
    {
        $tbr = clone $this;
        $tbr->socketTimeoutSeconds = $seconds;

        return $tbr;
    }

    public function isTelemetryEnabled(): bool
    {
        return $this->telemetryEnabled;
    }

    public function withTelemetryEnabled(bool $enabled = true): self
    {
        $tbr = clone $this;
        $tbr->telemetryEnabled = $enabled;

        return $tbr;
    }

    /**
     * Seconds a pooled connection may stay idle before a liveness probe (RESET) is required.
     *
     * Off by default (`null`), matching the official drivers.
     * Long-running PHP workers (Horizon, Octane, RoadRunner) should set this
     * (60 seconds is a reasonable starting point) so they do not reuse sockets
     * that Neo4j or a load balancer already closed.
     * Zero means every reused connection is probed.
     * Negative values are not allowed.
     *
     * @psalm-mutation-free
     */
    public function getConnectionLivenessCheckTimeout(): ?float
    {
        return $this->connectionLivenessCheckTimeout;
    }

    /**
     * @param float|null $seconds Idle threshold in seconds, null to disable, 0 to always probe
     *
     * @throws InvalidArgumentException When $seconds is negative
     *
     * @psalm-immutable
     */
    public function withConnectionLivenessCheckTimeout(?float $seconds): self
    {
        if ($seconds !== null && $seconds < 0) {
            throw new InvalidArgumentException('Connection liveness check timeout must be null or >= 0');
        }

        $tbr = clone $this;
        $tbr->connectionLivenessCheckTimeout = $seconds;

        return $tbr;
    }

    /**
     * Clock used to measure how long pooled connections have been idle.
     *
     * The same instance is shared by every connection created from this configuration.
     */
    public function getClock(): MonotonicClock
    {
        return $this->clock ??= new MonotonicClock();
    }

    /**
     * @psalm-immutable
     */
    public function withClock(MonotonicClock $clock): self
    {
        $tbr = clone $this;
        $tbr->clock = $clock;

        return $tbr;
    }

    /**
     * PSR-18 client and PSR-17 factories used by http:// and https:// drivers.
     */
    public function getHttpPsrBindings(): HttpPsrBindings
    {
        return $this->httpPsrBindings ??= HttpPsrBindings::default();
    }

    /**
     * @psalm-immutable
     */
    public function withHttpPsrBindings(?HttpPsrBindings $bindings): self
    {
        $tbr = clone $this;
        $tbr->httpPsrBindings = $bindings;

        return $tbr;
    }
}
