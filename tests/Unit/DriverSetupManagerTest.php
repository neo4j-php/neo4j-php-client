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

use Laudis\Neo4j\Authentication\Authenticate;
use Laudis\Neo4j\ClientBuilder;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DriverSetupManagerTest extends TestCase
{
    public function testFailedGetDriverDoesNotDrainConfiguredUris(): void
    {
        $client = ClientBuilder::create()
            ->withDriver('default', 'bolt://127.0.0.1:17999', Authenticate::basic('neo4j', 'password'))
            ->withDefaultDriver('default')
            ->build();

        self::assertFalse($client->verifyConnectivity());
        self::assertFalse($client->verifyConnectivity());

        try {
            $client->run('RETURN 1');
            self::fail('Expected a connection failure');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('bolt://127.0.0.1:17999', $e->getMessage());
        }
    }

    public function testHttpClientVerifyConnectivityReturnsFalse(): void
    {
        $client = ClientBuilder::create()
            ->withDriver('default', 'http://neo4j:password@127.0.0.1:17999', Authenticate::basic('neo4j', 'password'))
            ->withDefaultDriver('default')
            ->build();

        self::assertFalse($client->verifyConnectivity());
    }
}
