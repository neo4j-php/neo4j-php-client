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

namespace Laudis\Neo4j\Common;

use Laudis\Neo4j\Databags\DatabaseInfo;
use Laudis\Neo4j\Enum\AccessMode;
use Laudis\Neo4j\Enum\ConnectionProtocol;
use Psr\Http\Message\UriInterface;

final class ConnectionConfiguration
{
    /**
     * @param ''|'s'|'ssc' $encryptionLevel
     */
    public function __construct(
        private string $serverAgent,
        private readonly UriInterface $serverAddress,
        private readonly ConnectionProtocol $protocol,
        private readonly ?AccessMode $accessMode,
        private readonly ?DatabaseInfo $databaseInfo,
        private readonly string $encryptionLevel,
        private bool $boltUtcPatchNegotiated = false,
        /** @var array<string, string> */
        private readonly array $routingContext = [],
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function getRoutingContext(): array
    {
        return $this->routingContext;
    }

    public function getServerAgent(): string
    {
        return $this->serverAgent;
    }

    // We can only know the server agent once we have established a connection and gotten a re
    public function setServerAgent(string $serverAgent): void
    {
        $this->serverAgent = $serverAgent;
    }

    public function getServerAddress(): UriInterface
    {
        return $this->serverAddress;
    }

    public function getProtocol(): ConnectionProtocol
    {
        return $this->protocol;
    }

    public function getAccessMode(): ?AccessMode
    {
        return $this->accessMode;
    }

    public function getDatabaseInfo(): ?DatabaseInfo
    {
        return $this->databaseInfo;
    }

    /**
     * @return ''|'s'|'ssc'
     */
    public function getEncryptionLevel(): string
    {
        return $this->encryptionLevel;
    }

    public function isBoltUtcPatchNegotiated(): bool
    {
        return $this->boltUtcPatchNegotiated;
    }

    public function setBoltUtcPatchNegotiated(bool $boltUtcPatchNegotiated): void
    {
        $this->boltUtcPatchNegotiated = $boltUtcPatchNegotiated;
    }
}
