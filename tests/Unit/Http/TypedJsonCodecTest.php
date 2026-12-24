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

namespace Laudis\Neo4j\Tests\Unit\Http;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Laudis\Neo4j\Http\TypedJsonCodec;
use Laudis\Neo4j\Types\CartesianPoint;
use Laudis\Neo4j\Types\CypherList;
use Laudis\Neo4j\Types\CypherMap;
use Laudis\Neo4j\Types\Date;
use Laudis\Neo4j\Types\DateTime;
use Laudis\Neo4j\Types\DateTimeZoneId;
use Laudis\Neo4j\Types\Duration;
use Laudis\Neo4j\Types\LocalDateTime;
use Laudis\Neo4j\Types\LocalTime;
use Laudis\Neo4j\Types\Node;
use Laudis\Neo4j\Types\Path;
use Laudis\Neo4j\Types\Relationship;
use Laudis\Neo4j\Types\Time;
use Laudis\Neo4j\Types\WGS843DPoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class TypedJsonCodecTest extends TestCase
{
    private TypedJsonCodec $codec;

    protected function setUp(): void
    {
        $this->codec = new TypedJsonCodec();
    }

    /**
     * @return iterable<string, array{mixed, array{'$type': string, '_value': mixed}}>
     */
    public static function encodings(): iterable
    {
        yield 'null' => [null, ['$type' => 'Null', '_value' => null]];
        yield 'bool' => [true, ['$type' => 'Boolean', '_value' => true]];
        yield 'int' => [42, ['$type' => 'Integer', '_value' => '42']];
        yield 'float' => [1.5, ['$type' => 'Float', '_value' => '1.5']];
        yield 'nan' => [NAN, ['$type' => 'Float', '_value' => 'NaN']];
        yield 'string' => ['abc', ['$type' => 'String', '_value' => 'abc']];
        yield 'date' => [new Date(19724), ['$type' => 'Date', '_value' => '2024-01-02']];
        yield 'local time' => [new LocalTime(3_723_000_000_001), ['$type' => 'LocalTime', '_value' => '01:02:03.000000001']];
        yield 'time' => [new Time(3_723_000_000_000, 3600), ['$type' => 'Time', '_value' => '01:02:03+01:00']];
        yield 'local date time' => [new LocalDateTime(1_704_164_645, 500_000_000), ['$type' => 'LocalDateTime', '_value' => '2024-01-02T03:04:05.5']];
        yield 'date time' => [new DateTime(1_704_157_445, 0, 7200, false), ['$type' => 'OffsetDateTime', '_value' => '2024-01-02T03:04:05+02:00']];
        yield 'duration' => [new Duration(14, 3, 4, 500_000_000), ['$type' => 'Duration', '_value' => 'P14M3DT4.5S']];
        yield 'point' => [new CartesianPoint(1.0, 2.5), ['$type' => 'Point', '_value' => 'SRID=7203;POINT (1.0 2.5)']];
    }

    #[DataProvider('encodings')]
    public function testEncode(mixed $value, array $expected): void
    {
        self::assertEquals($expected, $this->codec->encode($value));
    }

    #[DataProvider('encodings')]
    public function testRoundTrip(mixed $value, array $encoded): void
    {
        $decoded = $this->codec->decode($encoded);

        if (is_float($value) && is_nan($value)) {
            self::assertIsFloat($decoded);
            self::assertNan($decoded);

            return;
        }

        self::assertEquals($value, $decoded);
    }

    public function testEncodeCollections(): void
    {
        $parameters = $this->codec->encodeParameters(['list' => [1, 'a'], 'map' => ['k' => false], 'empty' => new CypherMap()]);

        self::assertEquals(['$type' => 'List', '_value' => [
            ['$type' => 'Integer', '_value' => '1'],
            ['$type' => 'String', '_value' => 'a'],
        ]], $parameters->list);
        self::assertEquals(['$type' => 'Map', '_value' => (object) ['k' => ['$type' => 'Boolean', '_value' => false]]], $parameters->map);
        self::assertSame('{"$type":"Map","_value":{}}', json_encode($parameters->empty));
    }

    public function testEncodeNativeDateTime(): void
    {
        $zoned = new DateTimeImmutable('2024-07-01 12:00:00', new DateTimeZone('Europe/Brussels'));
        self::assertEquals(['$type' => 'ZonedDateTime', '_value' => '2024-07-01T12:00:00+02:00[Europe/Brussels]'], $this->codec->encode($zoned));

        $offset = new DateTimeImmutable('2024-07-01T12:00:00-05:30');
        self::assertEquals(['$type' => 'OffsetDateTime', '_value' => '2024-07-01T12:00:00-05:30'], $this->codec->encode($offset));
    }

    public function testEncodeGraphTypesFails(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->codec->encode(new Node(1, new CypherList(), new CypherMap(), null));
    }

    public function testDecodeZonedDateTime(): void
    {
        $decoded = $this->codec->decode(['$type' => 'ZonedDateTime', '_value' => '2024-07-01T12:00:00+02:00[Europe/Brussels]']);

        self::assertInstanceOf(DateTimeZoneId::class, $decoded);
        self::assertSame('Europe/Brussels', $decoded->getTimezoneIdentifier());
        self::assertSame(1_719_828_000, $decoded->getSeconds());
    }

    public function testDecodeDurationWithAllUnits(): void
    {
        $decoded = $this->codec->decode(['$type' => 'Duration', '_value' => 'P1Y2M1W3DT4H5M-0.5S']);

        self::assertEquals(new Duration(14, 10, 4 * 3600 + 5 * 60 - 1, 500_000_000), $decoded);
    }

    public function testDecodeWgs843DPoint(): void
    {
        $decoded = $this->codec->decode(['$type' => 'Point', '_value' => 'SRID=4979;POINT Z (4.5 51.2 12.0)']);

        self::assertEquals(new WGS843DPoint(4.5, 51.2, 12.0), $decoded);
    }

    public function testDecodePath(): void
    {
        $node = static fn (string $id, string $label): array => ['$type' => 'Node', '_value' => [
            '_element_id' => '4:db:'.$id,
            '_labels' => [$label],
            '_properties' => [],
        ]];

        $decoded = $this->codec->decode(['$type' => 'Path', '_value' => [
            $node('1', 'A'),
            ['$type' => 'Relationship', '_value' => [
                '_element_id' => '5:db:7',
                '_start_node_element_id' => '4:db:2',
                '_end_node_element_id' => '4:db:1',
                '_type' => 'KNOWS',
                '_properties' => ['since' => ['$type' => 'Integer', '_value' => '2020']],
            ]],
            $node('2', 'B'),
        ]]);

        self::assertInstanceOf(Path::class, $decoded);
        self::assertSame(['A', 'B'], $decoded->getNodes()->map(static fn (Node $n) => $n->getLabels()->first())->toArray());
        self::assertSame(2, $decoded->getNodes()->get(1)->getId());
        $relationship = $decoded->getRelationships()->first();
        self::assertSame(7, $relationship->getId());
        self::assertSame('KNOWS', $relationship->getType());
        self::assertSame(2020, $relationship->getProperty('since'));
        self::assertSame([-1, 1], $decoded->getIds()->toArray());
    }

    public function testDecodeRelationship(): void
    {
        $decoded = $this->codec->decode(['$type' => 'Relationship', '_value' => [
            '_element_id' => '5:db:7',
            '_start_node_element_id' => '4:db:2',
            '_end_node_element_id' => '4:db:1',
            '_type' => 'KNOWS',
            '_properties' => [],
        ]]);

        self::assertInstanceOf(Relationship::class, $decoded);
        self::assertSame(2, $decoded->getStartNodeId());
        self::assertSame(1, $decoded->getEndNodeId());
        self::assertSame('4:db:2', $decoded->getStartNodeElementId());
    }

    public function testDecodeUnknownTypeFails(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->codec->decode(['$type' => 'Spaceship', '_value' => '']);
    }
}
