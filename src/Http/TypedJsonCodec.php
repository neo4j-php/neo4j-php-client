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

use function array_is_list;

use Bolt\packstream\Bytes;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

use function intdiv;

use InvalidArgumentException;

use function is_array;
use function is_bool;
use function is_float;
use function is_infinite;
use function is_int;
use function is_iterable;
use function is_nan;
use function is_object;
use function is_string;

use Laudis\Neo4j\Enum\VectorTypeMarker;
use Laudis\Neo4j\Formatter\SummarizedResultFormatter;
use Laudis\Neo4j\Types\Abstract3DPoint;
use Laudis\Neo4j\Types\AbstractPoint;
use Laudis\Neo4j\Types\Cartesian3DPoint;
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
use Laudis\Neo4j\Types\UnboundRelationship;
use Laudis\Neo4j\Types\Uuid;
use Laudis\Neo4j\Types\Vector;
use Laudis\Neo4j\Types\WGS843DPoint;
use Laudis\Neo4j\Types\WGS84Point;

use function preg_match;
use function sprintf;

use stdClass;

use function str_pad;

use Stringable;
use UnexpectedValueException;

use function var_export;

/**
 * Converts between PHP values and the Query API "Typed JSON" format ({"$type": ..., "_value": ...}).
 *
 * @see https://neo4j.com/docs/query-api/current/typed-json/
 *
 * @psalm-import-type OGMTypes from SummarizedResultFormatter
 *
 * @psalm-type TypedValue = array{'$type': string, '_value': mixed}
 */
final class TypedJsonCodec
{
    private const SECONDS_PER_DAY = 86400;
    private const NANOS_PER_SECOND = 1_000_000_000;

    private const DATE = '([+-]?\d{4,})-(\d{2})-(\d{2})';
    private const TIME = '(\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,9}))?)?';
    private const OFFSET = '(Z|[+-]\d{2}:\d{2}(?::\d{2})?)';

    private const VECTOR_TYPES = [
        'INT8' => VectorTypeMarker::INT_8,
        'INT16' => VectorTypeMarker::INT_16,
        'INT32' => VectorTypeMarker::INT_32,
        'INT64' => VectorTypeMarker::INT_64,
        'FLOAT32' => VectorTypeMarker::FLOAT_32,
        'FLOAT64' => VectorTypeMarker::FLOAT_64,
    ];

    /**
     * Encodes a parameter map. Maps are emitted as objects so empty maps stay `{}` in JSON.
     *
     * @param iterable<array-key, mixed> $parameters
     */
    public function encodeParameters(iterable $parameters): stdClass
    {
        $tbr = new stdClass();
        /** @var mixed $value */
        foreach ($parameters as $key => $value) {
            $tbr->{(string) $key} = $this->encode($value);
        }

        return $tbr;
    }

    /**
     * @return array{'$type': string, '_value': mixed}
     */
    public function encode(mixed $value): array
    {
        return match (true) {
            $value === null => self::typed('Null', null),
            is_bool($value) => self::typed('Boolean', $value),
            is_int($value) => self::typed('Integer', (string) $value),
            is_float($value) => self::typed('Float', self::formatFloat($value)),
            is_string($value) => self::typed('String', $value),
            $value instanceof Bytes => self::typed('Base64', base64_encode((string) $value)),
            $value instanceof Uuid => self::typed('UUID', $value->getValue()),
            $value instanceof Vector => $this->encodeVector($value),
            $value instanceof Date => self::typed('Date', self::formatDate($value->getDays())),
            $value instanceof LocalTime => self::typed('LocalTime', self::formatTimeOfDay($value->getNanoseconds())),
            $value instanceof Time => self::typed('Time', self::formatTimeOfDay($value->getNanoSeconds()).self::formatOffset($value->getTzOffsetSeconds())),
            $value instanceof LocalDateTime => self::typed('LocalDateTime', self::formatLocalDateTime($value->getSeconds(), $value->getNanoseconds())),
            $value instanceof DateTime => $this->encodeDateTime($value),
            $value instanceof DateTimeZoneId => $this->encodeZonedDateTime($value->getSeconds(), $value->getNanoseconds(), $value->getTimezoneIdentifier()),
            $value instanceof DateTimeInterface => $this->encodePhpDateTime($value),
            $value instanceof Duration => self::typed('Duration', self::formatDuration($value->getMonths(), $value->getDays(), $value->getSeconds(), $value->getNanoseconds())),
            $value instanceof DateInterval => $this->encodeDateInterval($value),
            $value instanceof AbstractPoint => self::typed('Point', self::formatPoint($value)),
            $value instanceof Node, $value instanceof UnboundRelationship, $value instanceof Path => throw new InvalidArgumentException(sprintf('Cannot use a %s as a query parameter', $value::class)),
            $value instanceof CypherMap, $value instanceof stdClass => $this->encodeMap($value),
            $value instanceof CypherList => $this->encodeList($value),
            is_iterable($value) => $this->encodeIterable($value),
            $value instanceof Stringable => self::typed('String', (string) $value),
            default => throw new InvalidArgumentException(sprintf('Cannot format parameter of type: %s to work with Neo4J', get_debug_type($value))),
        };
    }

    /**
     * @return OGMTypes
     */
    public function decode(mixed $value): mixed
    {
        if (!is_array($value) || !array_key_exists('$type', $value)) {
            throw new UnexpectedValueException('Expected a Typed JSON value, got: '.get_debug_type($value));
        }

        $raw = $value['_value'] ?? null;
        $type = (string) $value['$type'];

        return match ($type) {
            'Null' => null,
            'Boolean' => (bool) $raw,
            'Integer' => (int) self::string($raw),
            'Float' => self::parseFloat(self::string($raw)),
            'String', 'Unsupported' => self::string($raw),
            'Base64' => self::decodeBase64(self::string($raw)),
            'List' => $this->decodeList($raw),
            'Map' => $this->decodeMap($raw),
            'Date' => self::parseDate(self::string($raw)),
            'Time' => self::parseTime(self::string($raw)),
            'LocalTime' => self::parseLocalTime(self::string($raw)),
            'LocalDateTime' => self::parseLocalDateTime(self::string($raw)),
            'OffsetDateTime' => self::parseOffsetDateTime(self::string($raw)),
            'ZonedDateTime' => self::parseZonedDateTime(self::string($raw)),
            'Duration' => self::parseDuration(self::string($raw)),
            'Point' => self::parsePoint(self::string($raw)),
            'Node' => $this->decodeNode($raw),
            'Relationship' => $this->decodeRelationship($raw),
            'Path' => $this->decodePath($raw),
            'Vector' => self::decodeVector($raw),
            'UUID' => new Uuid(self::string($raw)),
            default => throw new UnexpectedValueException('Unknown Typed JSON type: '.$type),
        };
    }

    /**
     * @return array{'$type': string, '_value': mixed}
     */
    private static function typed(string $type, mixed $value): array
    {
        return ['$type' => $type, '_value' => $value];
    }

    /**
     * @return array{'$type': string, '_value': mixed}
     */
    private function encodeMap(CypherMap|stdClass $value): array
    {
        $map = new stdClass();
        /** @var array<string, mixed> $entries */
        $entries = $value instanceof CypherMap ? $value->toArray() : get_object_vars($value);
        foreach ($entries as $key => $item) {
            $map->{$key} = $this->encode($item);
        }

        return self::typed('Map', $map);
    }

    /**
     * @return array{'$type': string, '_value': mixed}
     */
    private function encodeList(iterable $value): array
    {
        /** @var list<mixed> $list */
        $list = [];
        /** @var mixed $item */
        foreach ($value as $item) {
            $list[] = $this->encode($item);
        }

        return self::typed('List', $list);
    }

    /**
     * @return array{'$type': string, '_value': mixed}
     */
    private function encodeIterable(iterable $value): array
    {
        $array = [];
        /** @var mixed $item */
        foreach ($value as $key => $item) {
            $array[$key] = $item;
        }

        if (array_is_list($array)) {
            return $this->encodeList($array);
        }

        $map = new stdClass();
        /** @var mixed $item */
        foreach ($array as $key => $item) {
            $map->{(string) $key} = $this->encode($item);
        }

        return self::typed('Map', $map);
    }

    /**
     * @return array{'$type': string, '_value': mixed}
     */
    private function encodeVector(Vector $vector): array
    {
        $values = $vector->getValues();
        $marker = $vector->getTypeMarker();
        if ($marker === null) {
            $marker = VectorTypeMarker::INT_64;
            foreach ($values as $item) {
                if (is_float($item)) {
                    $marker = VectorTypeMarker::FLOAT_64;
                    break;
                }
            }
        }

        $coordinates = [];
        foreach ($values as $item) {
            $coordinates[] = is_float($item) ? self::formatFloat($item) : (string) $item;
        }

        return self::typed('Vector', [
            'coordinatesType' => (string) array_search($marker, self::VECTOR_TYPES, true),
            'coordinates' => $coordinates,
        ]);
    }

    /**
     * @return array{'$type': string, '_value': mixed}
     */
    private function encodeDateTime(DateTime $value): array
    {
        $offset = $value->getTimeZoneOffsetSeconds();
        // Legacy (Bolt < 5) values store local wall-clock seconds instead of UTC seconds.
        $utc = $value->isLegacy() ? $value->getSeconds() - $offset : $value->getSeconds();

        return self::typed(
            'OffsetDateTime',
            self::formatLocalDateTime($utc + $offset, $value->getNanoseconds()).self::formatOffset($offset)
        );
    }

    /**
     * @param non-empty-string $zone
     *
     * @return array{'$type': string, '_value': mixed}
     */
    private function encodeZonedDateTime(int $utcSeconds, int $nanoseconds, string $zone): array
    {
        $offset = (new DateTimeZone($zone))->getOffset(new DateTimeImmutable('@'.$utcSeconds));

        return self::typed(
            'ZonedDateTime',
            self::formatLocalDateTime($utcSeconds + $offset, $nanoseconds).self::formatOffset($offset).'['.$zone.']'
        );
    }

    /**
     * @return array{'$type': string, '_value': mixed}
     */
    private function encodePhpDateTime(DateTimeInterface $value): array
    {
        $nanoseconds = ((int) $value->format('u')) * 1000;
        $timezone = $value->getTimezone();
        if ($timezone->getLocation() !== false) {
            return $this->encodeZonedDateTime($value->getTimestamp(), $nanoseconds, $timezone->getName());
        }

        $offset = $value->getOffset();

        return self::typed(
            'OffsetDateTime',
            self::formatLocalDateTime($value->getTimestamp() + $offset, $nanoseconds).self::formatOffset($offset)
        );
    }

    /**
     * @return array{'$type': string, '_value': mixed}
     */
    private function encodeDateInterval(DateInterval $value): array
    {
        $sign = $value->invert === 1 ? -1 : 1;
        $months = $sign * ($value->y * 12 + $value->m);
        $days = $sign * $value->d;
        $seconds = $sign * ($value->h * 3600 + $value->i * 60 + $value->s);
        $nanoseconds = (int) round($value->f * self::NANOS_PER_SECOND) * $sign;
        if ($nanoseconds < 0) {
            $nanoseconds += self::NANOS_PER_SECOND;
            --$seconds;
        }

        return self::typed('Duration', self::formatDuration($months, $days, $seconds, $nanoseconds));
    }

    /**
     * @return CypherList<mixed>
     */
    private function decodeList(mixed $raw): CypherList
    {
        /** @var list<mixed> $list */
        $list = [];
        /** @var mixed $item */
        foreach (self::array($raw) as $item) {
            $list[] = $this->decode($item);
        }

        return new CypherList($list);
    }

    /**
     * @return CypherMap<mixed>
     */
    private function decodeMap(mixed $raw): CypherMap
    {
        /** @var array<string, mixed> $map */
        $map = [];
        /** @var mixed $item */
        foreach (self::array($raw) as $key => $item) {
            $map[(string) $key] = $this->decode($item);
        }

        return new CypherMap($map);
    }

    private function decodeNode(mixed $raw): Node
    {
        $raw = self::array($raw);
        $elementId = self::string($raw['_element_id'] ?? '');
        /** @var list<string> $labels */
        $labels = self::array($raw['_labels'] ?? []);

        return new Node(
            self::legacyId($elementId),
            new CypherList($labels),
            $this->decodeMap($raw['_properties'] ?? []),
            $elementId
        );
    }

    private function decodeRelationship(mixed $raw): Relationship
    {
        $raw = self::array($raw);
        $elementId = self::string($raw['_element_id'] ?? '');
        $start = self::string($raw['_start_node_element_id'] ?? '');
        $end = self::string($raw['_end_node_element_id'] ?? '');

        return new Relationship(
            self::legacyId($elementId),
            self::legacyId($start),
            self::legacyId($end),
            self::string($raw['_type'] ?? ''),
            $this->decodeMap($raw['_properties'] ?? []),
            $elementId,
            $start,
            $end
        );
    }

    /**
     * Rebuilds the Bolt path layout (unique nodes, unique relationships and signed indices)
     * from the alternating node/relationship list the Query API returns.
     */
    private function decodePath(mixed $raw): Path
    {
        /** @var list<Node> $nodes */
        $nodes = [];
        /** @var list<UnboundRelationship> $relationships */
        $relationships = [];
        $nodeIndexes = [];
        $relationshipIndexes = [];
        /** @var list<int> $indices */
        $indices = [];
        $previous = null;

        /** @var mixed $item */
        foreach (self::array($raw) as $item) {
            $decoded = $this->decode($item);
            if ($decoded instanceof Node) {
                $key = (string) $decoded->getElementId();
                if (!array_key_exists($key, $nodeIndexes)) {
                    $nodeIndexes[$key] = count($nodes);
                    $nodes[] = $decoded;
                }
                if ($previous instanceof Relationship) {
                    $indices[] = $nodeIndexes[$key];
                }
                $previous = $decoded;
            } elseif ($decoded instanceof Relationship) {
                $key = (string) $decoded->getElementId();
                if (!array_key_exists($key, $relationshipIndexes)) {
                    $relationshipIndexes[$key] = count($relationships) + 1;
                    $relationships[] = new UnboundRelationship(
                        $decoded->getId(),
                        $decoded->getType(),
                        $decoded->getProperties(),
                        $decoded->getElementId()
                    );
                }
                $forward = $previous instanceof Node && $previous->getElementId() === $decoded->getStartNodeElementId();
                $indices[] = $forward ? $relationshipIndexes[$key] : -$relationshipIndexes[$key];
                $previous = $decoded;
            } else {
                throw new UnexpectedValueException('A path may only contain nodes and relationships');
            }
        }

        return new Path(new CypherList($nodes), new CypherList($relationships), new CypherList($indices));
    }

    private static function decodeVector(mixed $raw): Vector
    {
        $raw = self::array($raw);
        $type = self::string($raw['coordinatesType'] ?? '');
        $marker = self::VECTOR_TYPES[$type] ?? throw new UnexpectedValueException('Unknown vector coordinates type: '.$type);
        $isFloat = $marker === VectorTypeMarker::FLOAT_32 || $marker === VectorTypeMarker::FLOAT_64;

        $values = [];
        /** @var mixed $coordinate */
        foreach (self::array($raw['coordinates'] ?? []) as $coordinate) {
            $values[] = $isFloat ? self::parseFloat(self::string($coordinate)) : (int) self::string($coordinate);
        }

        return new Vector($values, $marker);
    }

    private static function parseDate(string $value): Date
    {
        if (preg_match('/^'.self::DATE.'$/', $value, $m) !== 1) {
            throw new UnexpectedValueException('Invalid Date: '.$value);
        }

        return new Date(self::daysFromCivil((int) self::group($m, 1), (int) self::group($m, 2), (int) self::group($m, 3)));
    }

    private static function parseLocalTime(string $value): LocalTime
    {
        if (preg_match('/^'.self::TIME.'$/', $value, $m) !== 1) {
            throw new UnexpectedValueException('Invalid LocalTime: '.$value);
        }

        return new LocalTime(self::nanosOfDay($m, 1));
    }

    private static function parseTime(string $value): Time
    {
        if (preg_match('/^'.self::TIME.self::OFFSET.'$/', $value, $m) !== 1) {
            throw new UnexpectedValueException('Invalid Time: '.$value);
        }

        return new Time(self::nanosOfDay($m, 1), self::parseOffset(self::group($m, 5)));
    }

    private static function parseLocalDateTime(string $value): LocalDateTime
    {
        if (preg_match('/^'.self::DATE.'T'.self::TIME.'$/', $value, $m) !== 1) {
            throw new UnexpectedValueException('Invalid LocalDateTime: '.$value);
        }
        [$seconds, $nanoseconds] = self::localEpoch($m);

        return new LocalDateTime($seconds, $nanoseconds);
    }

    private static function parseOffsetDateTime(string $value): DateTime
    {
        if (preg_match('/^'.self::DATE.'T'.self::TIME.self::OFFSET.'$/', $value, $m) !== 1) {
            throw new UnexpectedValueException('Invalid OffsetDateTime: '.$value);
        }
        [$seconds, $nanoseconds] = self::localEpoch($m);
        $offset = self::parseOffset(self::group($m, 8));

        return new DateTime($seconds - $offset, $nanoseconds, $offset, false);
    }

    private static function parseZonedDateTime(string $value): DateTimeZoneId
    {
        if (preg_match('/^'.self::DATE.'T'.self::TIME.self::OFFSET.'?\[([^\]]+)\]$/', $value, $m) !== 1) {
            throw new UnexpectedValueException('Invalid ZonedDateTime: '.$value);
        }
        [$local, $nanoseconds] = self::localEpoch($m);
        /** @var non-empty-string $zone */
        $zone = self::group($m, 9);

        if (self::group($m, 8) !== '') {
            $offset = self::parseOffset(self::group($m, 8));
        } else {
            $timezone = new DateTimeZone($zone);
            $offset = $timezone->getOffset(new DateTimeImmutable('@'.$local));
            $offset = $timezone->getOffset(new DateTimeImmutable('@'.($local - $offset)));
        }

        return new DateTimeZoneId($local - $offset, $nanoseconds, $zone);
    }

    private static function parseDuration(string $value): Duration
    {
        $pattern = '/^([+-])?P(?:([+-]?\d+)Y)?(?:([+-]?\d+)M)?(?:([+-]?\d+)W)?(?:([+-]?\d+)D)?'
            .'(?:T(?:([+-]?\d+)H)?(?:([+-]?\d+)M)?(?:([+-]?\d+)(?:[.,](\d{1,9}))?S)?)?$/';
        if (preg_match($pattern, $value, $m) !== 1) {
            throw new UnexpectedValueException('Invalid Duration: '.$value);
        }

        $sign = ($m[1] ?? '') === '-' ? -1 : 1;
        $months = (int) ($m[2] ?? 0) * 12 + (int) ($m[3] ?? 0);
        $days = (int) ($m[4] ?? 0) * 7 + (int) ($m[5] ?? 0);
        $wholeSeconds = $m[8] ?? '';
        $seconds = (int) ($m[6] ?? 0) * 3600 + (int) ($m[7] ?? 0) * 60 + (int) $wholeSeconds;
        $nanoseconds = (int) str_pad($m[9] ?? '', 9, '0');
        if (str_starts_with($wholeSeconds, '-')) {
            $nanoseconds = -$nanoseconds;
        }

        $seconds *= $sign;
        $nanoseconds *= $sign;
        if ($nanoseconds < 0) {
            $nanoseconds += self::NANOS_PER_SECOND;
            --$seconds;
        }

        return new Duration($sign * $months, $sign * $days, $seconds, $nanoseconds);
    }

    private static function parsePoint(string $value): CartesianPoint|Cartesian3DPoint|WGS84Point|WGS843DPoint
    {
        $number = '([+-]?(?:\d+\.?\d*(?:[eE][+-]?\d+)?|NaN|Infinity))';
        if (preg_match('/^SRID=(\d+);\s*POINT\s*(Z\s*)?\(\s*'.$number.'\s+'.$number.'(?:\s+'.$number.')?\s*\)$/i', $value, $m) !== 1) {
            throw new UnexpectedValueException('Invalid Point: '.$value);
        }

        $srid = (int) self::group($m, 1);
        $x = self::parseFloat(self::group($m, 3));
        $y = self::parseFloat(self::group($m, 4));
        if (($m[5] ?? '') === '') {
            return match ($srid) {
                CartesianPoint::SRID => new CartesianPoint($x, $y),
                WGS84Point::SRID => new WGS84Point($x, $y),
                default => throw new UnexpectedValueException('An srid of '.$srid.' has been returned, which has not been implemented.'),
            };
        }

        $z = self::parseFloat(self::group($m, 5));

        return match ($srid) {
            Cartesian3DPoint::SRID => new Cartesian3DPoint($x, $y, $z),
            WGS843DPoint::SRID => new WGS843DPoint($x, $y, $z),
            default => throw new UnexpectedValueException('An srid of '.$srid.' has been returned, which has not been implemented.'),
        };
    }

    private static function parseFloat(string $value): float
    {
        return match ($value) {
            'NaN', '-NaN' => NAN,
            'Infinity', '+Infinity' => INF,
            '-Infinity' => -INF,
            default => (float) $value,
        };
    }

    private static function parseOffset(string $value): int
    {
        if ($value === 'Z') {
            return 0;
        }

        $sign = $value[0] === '-' ? -1 : 1;
        $parts = explode(':', substr($value, 1));

        return $sign * ((int) $parts[0] * 3600 + (int) ($parts[1] ?? 0) * 60 + (int) ($parts[2] ?? 0));
    }

    /**
     * @param array<array-key, string> $m regex groups where $m[$from..$from+3] are hour, minute, second and fraction
     */
    private static function nanosOfDay(array $m, int $from): int
    {
        $seconds = (int) $m[$from] * 3600 + (int) $m[$from + 1] * 60 + (int) ($m[$from + 2] ?? 0);

        return $seconds * self::NANOS_PER_SECOND + (int) str_pad($m[$from + 3] ?? '', 9, '0');
    }

    /**
     * @param array<array-key, string> $m regex groups of a DATE followed by a TIME
     *
     * @return array{0: int, 1: int} local seconds since epoch and nanoseconds
     */
    private static function localEpoch(array $m): array
    {
        $days = self::daysFromCivil((int) self::group($m, 1), (int) self::group($m, 2), (int) self::group($m, 3));
        $nanos = self::nanosOfDay($m, 4);

        return [
            $days * self::SECONDS_PER_DAY + intdiv($nanos, self::NANOS_PER_SECOND),
            $nanos % self::NANOS_PER_SECOND,
        ];
    }

    private static function formatFloat(float $value): string
    {
        if (is_nan($value)) {
            return 'NaN';
        }
        if (is_infinite($value)) {
            return $value > 0 ? 'Infinity' : '-Infinity';
        }

        return var_export($value, true);
    }

    private static function formatDate(int $days): string
    {
        [$year, $month, $day] = self::civilFromDays($days);
        if ($year < 0) {
            $yearString = '-'.str_pad((string) -$year, 4, '0', STR_PAD_LEFT);
        } elseif ($year > 9999) {
            $yearString = '+'.$year;
        } else {
            $yearString = str_pad((string) $year, 4, '0', STR_PAD_LEFT);
        }

        return sprintf('%s-%02d-%02d', $yearString, $month, $day);
    }

    private static function formatTimeOfDay(int $nanosOfDay): string
    {
        $seconds = intdiv($nanosOfDay, self::NANOS_PER_SECOND);
        $nanoseconds = $nanosOfDay % self::NANOS_PER_SECOND;

        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60)
            .self::formatFraction($nanoseconds);
    }

    private static function formatLocalDateTime(int $localSeconds, int $nanoseconds): string
    {
        $days = self::floorDiv($localSeconds, self::SECONDS_PER_DAY);
        $secondsOfDay = $localSeconds - $days * self::SECONDS_PER_DAY;

        return self::formatDate($days).'T'.self::formatTimeOfDay($secondsOfDay * self::NANOS_PER_SECOND + $nanoseconds);
    }

    private static function formatFraction(int $nanoseconds): string
    {
        if ($nanoseconds === 0) {
            return '';
        }

        return '.'.rtrim(sprintf('%09d', $nanoseconds), '0');
    }

    private static function formatOffset(int $offsetSeconds): string
    {
        if ($offsetSeconds === 0) {
            return 'Z';
        }

        $sign = $offsetSeconds < 0 ? '-' : '+';
        $absolute = abs($offsetSeconds);
        $formatted = sprintf('%s%02d:%02d', $sign, intdiv($absolute, 3600), intdiv($absolute % 3600, 60));
        if ($absolute % 60 !== 0) {
            $formatted .= sprintf(':%02d', $absolute % 60);
        }

        return $formatted;
    }

    private static function formatDuration(int $months, int $days, int $seconds, int $nanoseconds): string
    {
        if ($nanoseconds === 0) {
            $secondsString = (string) $seconds;
        } elseif ($seconds >= 0) {
            $secondsString = $seconds.self::formatFraction($nanoseconds);
        } else {
            $secondsString = '-'.(-($seconds + 1)).self::formatFraction(self::NANOS_PER_SECOND - $nanoseconds);
        }

        return sprintf('P%dM%dDT%sS', $months, $days, $secondsString);
    }

    private static function formatPoint(AbstractPoint $point): string
    {
        $coordinates = self::formatFloat($point->getX()).' '.self::formatFloat($point->getY());
        if ($point instanceof Abstract3DPoint) {
            return sprintf('SRID=%d;POINT Z (%s %s)', $point->getSrid(), $coordinates, self::formatFloat($point->getZ()));
        }

        return sprintf('SRID=%d;POINT (%s)', $point->getSrid(), $coordinates);
    }

    /**
     * Element ids end in the legacy numeric id on current servers ("4:<db-id>:42"); 0 when they do not.
     */
    private static function legacyId(string $elementId): int
    {
        if (preg_match('/(\d+)$/', $elementId, $m) === 1) {
            return (int) self::group($m, 1);
        }

        return 0;
    }

    private static function string(mixed $value): string
    {
        if (is_string($value) || is_int($value) || is_float($value)) {
            return (string) $value;
        }

        throw new UnexpectedValueException('Expected a string in Typed JSON value, got: '.get_debug_type($value));
    }

    private static function array(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_object($value)) {
            return (array) $value;
        }

        throw new UnexpectedValueException('Expected an array in Typed JSON value, got: '.get_debug_type($value));
    }

    private static function floorDiv(int $dividend, int $divisor): int
    {
        $quotient = intdiv($dividend, $divisor);
        if (($dividend % $divisor !== 0) && (($dividend < 0) !== ($divisor < 0))) {
            --$quotient;
        }

        return $quotient;
    }

    /**
     * Days since 1970-01-01 in the proleptic Gregorian calendar.
     *
     * @see https://howardhinnant.github.io/date_algorithms.html#days_from_civil
     */
    private static function daysFromCivil(int $year, int $month, int $day): int
    {
        $year -= $month <= 2 ? 1 : 0;
        $era = intdiv($year >= 0 ? $year : $year - 399, 400);
        $yearOfEra = $year - $era * 400;
        $dayOfYear = intdiv(153 * ($month + ($month > 2 ? -3 : 9)) + 2, 5) + $day - 1;
        $dayOfEra = $yearOfEra * 365 + intdiv($yearOfEra, 4) - intdiv($yearOfEra, 100) + $dayOfYear;

        return $era * 146097 + $dayOfEra - 719468;
    }

    /**
     * @see https://howardhinnant.github.io/date_algorithms.html#civil_from_days
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private static function civilFromDays(int $days): array
    {
        $days += 719468;
        $era = intdiv($days >= 0 ? $days : $days - 146096, 146097);
        $dayOfEra = $days - $era * 146097;
        $yearOfEra = intdiv($dayOfEra - intdiv($dayOfEra, 1460) + intdiv($dayOfEra, 36524) - intdiv($dayOfEra, 146096), 365);
        $dayOfYear = $dayOfEra - (365 * $yearOfEra + intdiv($yearOfEra, 4) - intdiv($yearOfEra, 100));
        $mp = intdiv(5 * $dayOfYear + 2, 153);
        $day = $dayOfYear - intdiv(153 * $mp + 2, 5) + 1;
        $month = $mp < 10 ? $mp + 3 : $mp - 9;

        return [$yearOfEra + $era * 400 + ($month <= 2 ? 1 : 0), $month, $day];
    }

    /**
     * @param array<array-key, string> $m
     */
    private static function group(array $m, int $index): string
    {
        return $m[$index] ?? '';
    }

    private static function decodeBase64(string $value): string
    {
        $decoded = base64_decode($value, true);
        if ($decoded === false) {
            throw new UnexpectedValueException('Invalid Base64 value');
        }

        return $decoded;
    }
}
