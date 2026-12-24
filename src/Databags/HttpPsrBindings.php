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

use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * The PSR-18 client and PSR-17 factories used by the HTTP (Query API) driver.
 *
 * Anything not provided is auto-discovered from the installed packages on first use.
 * TLS options, timeouts and proxies are configured on the client itself.
 */
final class HttpPsrBindings
{
    public function __construct(
        private ?ClientInterface $client = null,
        private ?RequestFactoryInterface $requestFactory = null,
        private ?StreamFactoryInterface $streamFactory = null,
    ) {
    }

    public static function default(): self
    {
        return new self();
    }

    public function getClient(): ClientInterface
    {
        return $this->client ??= Psr18ClientDiscovery::find();
    }

    public function withClient(?ClientInterface $client): self
    {
        $tbr = clone $this;
        $tbr->client = $client;

        return $tbr;
    }

    public function getRequestFactory(): RequestFactoryInterface
    {
        return $this->requestFactory ??= Psr17FactoryDiscovery::findRequestFactory();
    }

    public function withRequestFactory(?RequestFactoryInterface $requestFactory): self
    {
        $tbr = clone $this;
        $tbr->requestFactory = $requestFactory;

        return $tbr;
    }

    public function getStreamFactory(): StreamFactoryInterface
    {
        return $this->streamFactory ??= Psr17FactoryDiscovery::findStreamFactory();
    }

    public function withStreamFactory(?StreamFactoryInterface $streamFactory): self
    {
        $tbr = clone $this;
        $tbr->streamFactory = $streamFactory;

        return $tbr;
    }
}
