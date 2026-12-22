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

use Laudis\Neo4j\Common\Uri;
use Laudis\Neo4j\Neo4j\RoutingContext;
use PHPUnit\Framework\TestCase;

final class RoutingContextTest extends TestCase
{
    public function testFromUriIncludesAddressAndQueryParameters(): void
    {
        $context = RoutingContext::fromUri(Uri::create('neo4j://testkit:9000?region=china&policy=my_policy'));

        $this->assertSame([
            'region' => 'china',
            'policy' => 'my_policy',
            'address' => 'testkit:9000',
        ], $context);
    }

    public function testFromUriUsesDefaultPortWhenMissing(): void
    {
        $context = RoutingContext::fromUri(Uri::create('neo4j://localhost'));

        $this->assertSame(['address' => 'localhost:7687'], $context);
    }

    public function testFromUriIgnoresAddressQueryParameter(): void
    {
        $context = RoutingContext::fromUri(Uri::create('neo4j://router:9000?address=ignored&region=eu'));

        $this->assertSame([
            'region' => 'eu',
            'address' => 'router:9000',
        ], $context);
    }
}
