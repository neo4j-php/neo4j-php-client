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

use function ceil;

use InvalidArgumentException;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Databags\TransactionConfiguration;
use Laudis\Neo4j\Enum\AccessMode;

/**
 * Builds request bodies for the Query API.
 *
 * Optional settings are only sent when the user configured them: some server versions reject
 * fields they do not know with a 400 Bad Request. Configured transaction metadata is rejected.
 *
 * @internal
 */
final class QueryApiRequestBody
{
    private function __construct()
    {
    }

    /**
     * Body for an implicit query.
     *
     * @param list<string> $bookmarks
     *
     * @return array<string, mixed>
     */
    public static function withSettings(
        TypedJsonCodec $codec,
        Statement $statement,
        ?AccessMode $accessMode,
        array $bookmarks,
        TransactionConfiguration $config,
    ): array {
        return self::withTransactionSettings(self::statement($codec, $statement), $codec, $accessMode, $bookmarks, $config);
    }

    /**
     * Body for beginning an explicit transaction without a statement.
     *
     * @param list<string> $bookmarks
     *
     * @return array<string, mixed>
     */
    public static function begin(
        TypedJsonCodec $codec,
        ?AccessMode $accessMode,
        array $bookmarks,
        TransactionConfiguration $config,
    ): array {
        return self::withTransactionSettings([], $codec, $accessMode, $bookmarks, $config);
    }

    /**
     * Body for a statement inside an already open explicit transaction.
     *
     * @return array<string, mixed>
     */
    public static function statement(TypedJsonCodec $codec, Statement $statement): array
    {
        return [
            'statement' => $statement->getText(),
            'parameters' => $codec->encodeParameters($statement->getParameters()),
            'includeCounters' => true,
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string>         $bookmarks
     *
     * @return array<string, mixed>
     */
    private static function withTransactionSettings(
        array $body,
        TypedJsonCodec $codec,
        ?AccessMode $accessMode,
        array $bookmarks,
        TransactionConfiguration $config,
    ): array {
        if ($bookmarks !== []) {
            $body['bookmarks'] = $bookmarks;
        }

        if ($accessMode === AccessMode::READ()) {
            $body['accessMode'] = 'Read';
        }

        $timeout = $config->getTimeout();
        if ($timeout !== null && $timeout > 0) {
            $body['maxExecutionTime'] = (int) ceil($timeout);
        }

        $metaData = $config->getMetaData();
        if ($metaData !== null && (array) $codec->encodeParameters($metaData) !== []) {
            throw new InvalidArgumentException('Transaction metadata is not supported by the Query API driver.');
        }

        return $body;
    }
}
