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

use function array_key_exists;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;

use Laudis\Neo4j\Databags\DatabaseInfo;
use Laudis\Neo4j\Databags\Notification;
use Laudis\Neo4j\Databags\Plan;
use Laudis\Neo4j\Databags\PlanArguments;
use Laudis\Neo4j\Databags\Position;
use Laudis\Neo4j\Databags\ProfiledQueryPlan;
use Laudis\Neo4j\Databags\ResultSummary;
use Laudis\Neo4j\Databags\ServerInfo;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Databags\SummaryCounters;
use Laudis\Neo4j\Enum\QueryTypeEnum;
use Laudis\Neo4j\Formatter\SummarizedResultFormatter;
use Laudis\Neo4j\Types\CypherList;
use Laudis\Neo4j\Types\CypherMap;

use function microtime;

/**
 * Turns Query API responses into driver results.
 *
 * @psalm-import-type OGMTypes from SummarizedResultFormatter
 */
final class QueryApiResultFormatter
{
    public function __construct(
        private readonly TypedJsonCodec $codec,
        private readonly SummarizedResultFormatter $formatter,
    ) {
    }

    public static function create(?SummarizedResultFormatter $formatter = null): self
    {
        return new self(new TypedJsonCodec(), $formatter ?? SummarizedResultFormatter::create());
    }

    public function getCodec(): TypedJsonCodec
    {
        return $this->codec;
    }

    /**
     * @param float $start microtime(true) taken just before the request was sent
     */
    public function format(QueryApiResponse $response, Statement $statement, string $database, ServerInfo $serverInfo, float $start): SummarizedResult
    {
        $body = $response->body;
        $data = self::arrayAt($body, 'data');
        $keys = array_values(array_map(strval(...), self::arrayAt($data, 'fields')));

        $rows = [];
        foreach (self::arrayAt($data, 'values') as $values) {
            $rows[] = $this->formatRow($keys, is_array($values) ? array_values($values) : []);
        }

        $elapsed = (int) ((microtime(true) - $start) * 1000);
        $counters = $this->formatCounters($body['counters'] ?? null);

        $summary = new ResultSummary(
            $counters,
            new DatabaseInfo($database),
            new CypherList(array_values(array_map($this->formatNotification(...), self::arrayAt($body, 'notifications')))),
            self::arrayAt($body, 'queryPlan') === [] ? null : $this->formatPlan(self::arrayAt($body, 'queryPlan')),
            self::arrayAt($body, 'profiledQueryPlan') === [] ? null : $this->formatProfiledPlan(self::arrayAt($body, 'profiledQueryPlan')),
            $statement,
            self::queryType($body['queryType'] ?? null) ?? QueryTypeEnum::fromCounters($counters),
            self::intAt($body, 'resultAvailableAfter', $elapsed),
            self::intAt($body, 'resultConsumedAfter', $elapsed),
            $serverInfo,
        );

        return new SummarizedResult($summary, $rows, $keys);
    }

    /**
     * @param list<string> $keys
     *
     * @return CypherMap<OGMTypes>
     */
    private function formatRow(array $keys, array $values): CypherMap
    {
        $row = [];
        foreach ($keys as $i => $key) {
            $row[$key] = $this->codec->decode($values[$i] ?? ['$type' => 'Null', '_value' => null]);
        }

        return new CypherMap($row);
    }

    private function formatCounters(mixed $counters): SummaryCounters
    {
        if (!is_array($counters)) {
            return new SummaryCounters();
        }

        $int = static fn (string $key): int => is_numeric($counters[$key] ?? null) ? (int) $counters[$key] : 0;

        return new SummaryCounters(
            $int('nodesCreated'),
            $int('nodesDeleted'),
            $int('relationshipsCreated'),
            $int('relationshipsDeleted'),
            $int('propertiesSet'),
            $int('labelsAdded'),
            $int('labelsRemoved'),
            $int('indexesAdded'),
            $int('indexesRemoved'),
            $int('constraintsAdded'),
            $int('constraintsRemoved'),
            (bool) ($counters['containsUpdates'] ?? false),
            (bool) ($counters['containsSystemUpdates'] ?? false),
            $int('systemUpdates'),
        );
    }

    private function formatNotification(mixed $notification): Notification
    {
        $notification = is_array($notification) ? $notification : [];
        $position = self::arrayAt($notification, 'position');

        return new Notification(
            severity: self::string($notification['severity'] ?? ''),
            description: self::string($notification['description'] ?? ''),
            code: self::string($notification['code'] ?? ''),
            position: new Position(
                column: (int) ($position['column'] ?? 0),
                offset: (int) ($position['offset'] ?? 0),
                line: (int) ($position['line'] ?? 0),
            ),
            title: self::string($notification['title'] ?? ''),
            category: self::string($notification['category'] ?? ''),
        );
    }

    private function formatPlan(array $plan): Plan
    {
        return new Plan(
            $this->formatArguments($plan),
            array_values(array_map(fn (mixed $child): Plan => $this->formatPlan(is_array($child) ? $child : []), self::arrayAt($plan, 'children'))),
            self::identifiers($plan),
            self::string($plan['operatorType'] ?? ''),
        );
    }

    private function formatProfiledPlan(array $plan): ProfiledQueryPlan
    {
        $arguments = $this->plainArguments($plan);
        $number = static fn (string $key, string $argument): float => (float) ($plan[$key] ?? $arguments[$argument] ?? 0);

        return new ProfiledQueryPlan(
            arguments: $this->formatter->formatArgs($arguments),
            dbHits: (int) $number('dbHits', 'DbHits'),
            records: (int) $number('records', 'Rows'),
            hasPageCacheStats: (bool) ($plan['hasPageCacheStats'] ?? false),
            pageCacheHits: (int) $number('pageCacheHits', 'PageCacheHits'),
            pageCacheMisses: (int) $number('pageCacheMisses', 'PageCacheMisses'),
            pageCacheHitRatio: $number('pageCacheHitRatio', 'PageCacheHitRatio'),
            time: (int) $number('time', 'Time'),
            operatorType: self::string($plan['operatorType'] ?? ''),
            children: array_values(array_map(fn (mixed $child): ProfiledQueryPlan => $this->formatProfiledPlan(is_array($child) ? $child : []), self::arrayAt($plan, 'children'))),
            identifiers: self::identifiers($plan),
        );
    }

    private function formatArguments(array $plan): PlanArguments
    {
        return $this->formatter->formatArgs($this->plainArguments($plan));
    }

    /**
     * Plan arguments arrive as Typed JSON values; the plan objects expect plain PHP values.
     *
     * @return array<string, mixed>
     */
    private function plainArguments(array $plan): array
    {
        $arguments = [];
        foreach (self::arrayAt($plan, 'arguments') as $key => $value) {
            if (is_array($value) && array_key_exists('$type', $value)) {
                $value = $this->codec->decode($value);
                if ($value instanceof CypherList || $value instanceof CypherMap) {
                    $value = $value->toArray();
                }
            }
            $arguments[(string) $key] = $value;
        }

        return $arguments;
    }

    /**
     * @return list<string>
     */
    private static function identifiers(array $plan): array
    {
        $identifiers = self::arrayAt($plan, 'identifiers');

        return array_values(array_map(strval(...), $identifiers));
    }

    private static function queryType(mixed $type): ?QueryTypeEnum
    {
        return match ($type) {
            'r' => QueryTypeEnum::READ_ONLY(),
            'rw' => QueryTypeEnum::READ_WRITE(),
            'w' => QueryTypeEnum::WRITE_ONLY(),
            's' => QueryTypeEnum::SCHEMA_WRITE(),
            default => null,
        };
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function arrayAt(array $array, string $key): array
    {
        $value = $array[$key] ?? null;

        return is_array($value) ? $value : [];
    }

    private static function intAt(array $array, string $key, int $default): int
    {
        $value = $array[$key] ?? null;

        return is_int($value) ? $value : $default;
    }
}
