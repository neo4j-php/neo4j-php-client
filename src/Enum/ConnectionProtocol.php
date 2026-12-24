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

namespace Laudis\Neo4j\Enum;

use Bolt\protocol\V3;
use Bolt\protocol\V4;
use Bolt\protocol\V4_1;
use Bolt\protocol\V4_2;
use Bolt\protocol\V4_3;
use Bolt\protocol\V4_4;
use Bolt\protocol\V5;
use Bolt\protocol\V5_1;
use Bolt\protocol\V5_2;
use Bolt\protocol\V5_3;
use Bolt\protocol\V5_4;
use Bolt\protocol\V5_6;
use Bolt\protocol\V5_7;
use Bolt\protocol\V5_8;
use Bolt\protocol\V6;
use JsonSerializable;
use Laudis\TypedEnum\TypedEnum;

/**
 * Defines the protocol used in a connection.
 *
 * @method static ConnectionProtocol BOLT_V3()
 * @method static ConnectionProtocol BOLT_V40()
 * @method static ConnectionProtocol BOLT_V41()
 * @method static ConnectionProtocol BOLT_V42()
 * @method static ConnectionProtocol BOLT_V43()
 * @method static ConnectionProtocol BOLT_V44()
 * @method static ConnectionProtocol BOLT_V5()
 * @method static ConnectionProtocol BOLT_V5_1()
 * @method static ConnectionProtocol BOLT_V5_2()
 * @method static ConnectionProtocol BOLT_V5_3()
 * @method static ConnectionProtocol BOLT_V5_4()
 * @method static ConnectionProtocol BOLT_V5_6()
 * @method static ConnectionProtocol BOLT_V5_7()
 * @method static ConnectionProtocol BOLT_V5_8()
 * @method static ConnectionProtocol BOLT_V6()
 * @method static ConnectionProtocol BOLT_V6_1()
 * @method static ConnectionProtocol HTTP()
 *
 * @extends TypedEnum<string>
 *
 * @psalm-immutable
 *
 * @psalm-suppress MutableDependency
 */
final class ConnectionProtocol extends TypedEnum implements JsonSerializable
{
    private const BOLT_V3 = '3';
    private const BOLT_V40 = '4';
    private const BOLT_V41 = '4.1';
    private const BOLT_V42 = '4.2';
    private const BOLT_V43 = '4.3';
    private const BOLT_V44 = '4.4';
    private const BOLT_V5 = '5';
    private const BOLT_V5_1 = '5.1';
    private const BOLT_V5_2 = '5.2';
    private const BOLT_V5_3 = '5.3';
    private const BOLT_V5_4 = '5.4';
    private const BOLT_V5_6 = '5.6';
    private const BOLT_V5_7 = '5.7';
    private const BOLT_V5_8 = '5.8';
    private const BOLT_V6 = '6';
    private const BOLT_V6_1 = '6.1';
    private const HTTP = 'http';

    /**
     * @pure
     *
     * @psalm-suppress ImpureMethodCall
     */
    public static function determineBoltVersion(V3|V4|V4_1|V4_2|V4_3|V4_4|V5|V5_1|V5_2|V5_3|V5_4|V5_6|V5_7|V5_8|V6 $bolt): self
    {
        $version = self::resolve($bolt->getVersion());

        return $version[0] ?? self::BOLT_V44();
    }

    public function compare(ConnectionProtocol $protocol): int
    {
        $x = 0;
        $y = 0;

        /** @psalm-suppress ImpureMethodCall */
        foreach (array_values(self::getAllInstances()) as $index => $instance) {
            if ($instance === $this) {
                $x = $index;
            }

            if ($instance === $protocol) {
                $y = $index;
            }
        }

        return $x - $y;
    }

    public function jsonSerialize(): string
    {
        return $this->getValue();
    }
}
