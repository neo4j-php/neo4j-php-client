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

use function explode;

use Psr\Http\Message\UriInterface;

use function urldecode;

/**
 * Builds the Bolt routing map from a neo4j:// contact-point URI.
 *
 * Query parameters (region, policy, …) are copied as-is. The `address` key is
 * always the original URI host and port so routers see the contact point.
 *
 * @psalm-immutable
 */
final class RoutingContext
{
    public const DEFAULT_BOLT_PORT = 7687;

    /**
     * @return array<string, string>
     */
    public static function fromUri(UriInterface $uri): array
    {
        $context = [];
        $query = $uri->getQuery();
        if ($query !== '') {
            foreach (explode('&', $query) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $parts = explode('=', $pair, 2);
                $key = urldecode($parts[0]);
                if ($key === '' || $key === 'address') {
                    continue;
                }
                $context[$key] = urldecode($parts[1] ?? '');
            }
        }

        $port = $uri->getPort() ?? self::DEFAULT_BOLT_PORT;
        $context['address'] = $uri->getHost().':'.$port;

        return $context;
    }
}
