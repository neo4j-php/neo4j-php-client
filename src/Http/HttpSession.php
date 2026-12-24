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

use Laudis\Neo4j\Bolt\SessionBookmarkTracker;
use Laudis\Neo4j\Bolt\TransactionRetryPolicy;
use Laudis\Neo4j\Contracts\SessionInterface;
use Laudis\Neo4j\Contracts\TransactionInterface;
use Laudis\Neo4j\Contracts\UnmanagedTransactionInterface;
use Laudis\Neo4j\Databags\Bookmark;
use Laudis\Neo4j\Databags\BookmarkHolder;
use Laudis\Neo4j\Databags\SessionConfiguration;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Databags\TransactionConfiguration;
use Laudis\Neo4j\Enum\AccessMode;
use Laudis\Neo4j\NoOpBookmarkManager;
use Laudis\Neo4j\Types\CypherList;

use function microtime;

use Psr\Log\LogLevel;
use Throwable;

use function usleep;

/**
 * A session over the Neo4j Query API.
 *
 * Queries outside an explicit transaction are sent as implicit (auto-commit) transactions, one request per statement.
 */
final class HttpSession implements SessionInterface
{
    public const DEFAULT_DATABASE = 'neo4j';

    private readonly BookmarkHolder $bookmarkHolder;
    private readonly SessionBookmarkTracker $bookmarkTracker;

    public function __construct(
        private readonly SessionConfiguration $config,
        private readonly QueryApiConnection $connection,
        private readonly QueryApiResultFormatter $formatter,
    ) {
        $this->bookmarkHolder = new BookmarkHolder(Bookmark::from($config->getBookmarks()), $config->areBookmarksEnabled());
        $this->bookmarkTracker = new SessionBookmarkTracker(
            $this->bookmarkHolder,
            $config->getBookmarkManager() ?? NoOpBookmarkManager::instance(),
            $config->getBookmarks(),
        );
        $this->bookmarkHolder->onServerBookmark($this->bookmarkTracker->handleNewBookmark(...));
    }

    public function runStatements(iterable $statements, ?TransactionConfiguration $config = null): CypherList
    {
        $config = TransactionConfiguration::default()->merge($config);

        $tbr = [];
        foreach ($statements as $statement) {
            $tbr[] = $this->runImplicitWithRetry($statement, $config, $this->config->getAccessMode());
        }

        return new CypherList($tbr);
    }

    public function runStatement(Statement $statement, ?TransactionConfiguration $config = null): SummarizedResult
    {
        return $this->runImplicitWithRetry($statement, TransactionConfiguration::default()->merge($config), $this->config->getAccessMode());
    }

    public function run(string $statement, iterable $parameters = [], ?TransactionConfiguration $config = null): SummarizedResult
    {
        return $this->runStatement(new Statement($statement, $parameters), $config);
    }

    public function executeQuery(string $cypher, array $parameters = []): SummarizedResult
    {
        $statement = new Statement($cypher, $parameters);

        return $this->managed(
            static function (TransactionInterface $tx) use ($statement): SummarizedResult {
                $result = $tx->runStatement($statement);
                $result->preload();

                return $result;
            },
            TransactionConfiguration::default(),
            $this->config->getAccessMode(),
        );
    }

    public function beginTransaction(?iterable $statements = null, ?TransactionConfiguration $config = null): UnmanagedTransactionInterface
    {
        $transaction = $this->startTransaction(TransactionConfiguration::default()->merge($config), $this->config->getAccessMode());
        $transaction->runStatements($statements ?? []);

        return $transaction;
    }

    public function writeTransaction(callable $tsxHandler, ?TransactionConfiguration $config = null)
    {
        return $this->managed($tsxHandler, TransactionConfiguration::default()->merge($config), AccessMode::WRITE());
    }

    public function readTransaction(callable $tsxHandler, ?TransactionConfiguration $config = null)
    {
        return $this->managed($tsxHandler, TransactionConfiguration::default()->merge($config), AccessMode::READ());
    }

    public function transaction(callable $tsxHandler, ?TransactionConfiguration $config = null)
    {
        return $this->writeTransaction($tsxHandler, $config);
    }

    public function getLastBookmark(): Bookmark
    {
        return $this->bookmarkHolder->getBookmark();
    }

    public function close(): void
    {
    }

    private function runImplicit(Statement $statement, TransactionConfiguration $config, ?AccessMode $accessMode): SummarizedResult
    {
        $this->bookmarkTracker->prepareForSend(true);
        $body = QueryApiRequestBody::withSettings(
            $this->formatter->getCodec(),
            $statement,
            $accessMode,
            $this->bookmarkHolder->getBookmark()->values(),
            $config,
        );

        $start = microtime(true);
        $response = $this->connection->request('POST', QueryApiConnection::queryPath($this->getDatabase()), $body);

        $bookmarks = $response->getBookmarks();
        if ($bookmarks !== []) {
            $this->bookmarkHolder->setBookmarkFromServer(new Bookmark($bookmarks));
        }

        return $this->formatter->format($response, $statement, $this->getDatabase(), $this->connection->getServerInfo(), $start);
    }

    private function runImplicitWithRetry(Statement $statement, TransactionConfiguration $config, ?AccessMode $accessMode): SummarizedResult
    {
        $attempts = 0;
        while (true) {
            ++$attempts;
            try {
                return $this->runImplicit($statement, $config, $accessMode);
            } catch (Throwable $e) {
                if ($attempts >= TransactionRetryPolicy::MAX_ATTEMPTS || !TransactionRetryPolicy::isConnectionError($e)) {
                    throw $e;
                }

                $this->connection->getLogger()?->log(LogLevel::INFO, 'Retrying Query API statement', ['attempt' => $attempts, 'exception' => $e]);
                usleep(100_000 * $attempts);
            }
        }
    }

    private function startTransaction(TransactionConfiguration $config, ?AccessMode $accessMode): HttpUnmanagedTransaction
    {
        return new HttpUnmanagedTransaction(
            $this->connection,
            $this->formatter,
            $this->getDatabase(),
            $accessMode,
            $config,
            $this->bookmarkHolder,
            $this->bookmarkTracker,
        );
    }

    /**
     * @template U
     *
     * @param callable(TransactionInterface):U $tsxHandler
     *
     * @return U
     */
    private function managed(callable $tsxHandler, TransactionConfiguration $config, ?AccessMode $accessMode)
    {
        return $this->withRetry(function () use ($tsxHandler, $config, $accessMode) {
            $transaction = $this->startTransaction($config, $accessMode);
            try {
                $result = $tsxHandler($transaction);
                $transaction->commit();

                return $result;
            } catch (Throwable $e) {
                if (!$transaction->isFinished()) {
                    try {
                        $transaction->rollback();
                    } catch (Throwable $rollbackError) {
                        $this->connection->getLogger()?->log(LogLevel::DEBUG, 'Rollback after failure failed', ['exception' => $rollbackError]);
                    }
                }

                throw $e;
            }
        });
    }

    /**
     * @template U
     *
     * @param callable():U $attempt
     *
     * @return U
     */
    private function withRetry(callable $attempt)
    {
        $attempts = 0;
        while (true) {
            ++$attempts;
            try {
                return $attempt();
            } catch (Throwable $e) {
                if ($attempts >= TransactionRetryPolicy::MAX_ATTEMPTS || !TransactionRetryPolicy::isRetryable($e)) {
                    throw $e;
                }

                $this->connection->getLogger()?->log(LogLevel::INFO, 'Retrying Query API transaction', ['attempt' => $attempts, 'exception' => $e]);
                usleep(100_000 * $attempts);
            }
        }
    }

    private function getDatabase(): string
    {
        return $this->config->getDatabase() ?? self::DEFAULT_DATABASE;
    }
}
