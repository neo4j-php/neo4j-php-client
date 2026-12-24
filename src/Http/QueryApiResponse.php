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

/**
 * A successful (error free) Query API response.
 *
 * @psalm-immutable
 */
final class QueryApiResponse
{
    /**
     * @param array<string, mixed> $body
     */
    public function __construct(
        public readonly array $body,
        public readonly ?string $clusterAffinity,
    ) {
    }

    /**
     * @return list<string>
     */
    public function getBookmarks(): array
    {
        $bookmarks = $this->body['bookmarks'] ?? [];
        if (!is_array($bookmarks)) {
            return [];
        }

        return array_values(array_filter($bookmarks, static fn (mixed $x): bool => is_string($x) && $x !== ''));
    }

    public function getTransactionId(): ?string
    {
        $transaction = $this->body['transaction'] ?? null;
        if (!is_array($transaction)) {
            return null;
        }

        $id = $transaction['id'] ?? null;

        return is_string($id) || is_int($id) ? (string) $id : null;
    }
}
