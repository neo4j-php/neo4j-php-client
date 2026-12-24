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
use Laudis\Neo4j\Contracts\UnmanagedTransactionInterface;
use Laudis\Neo4j\Databags\Bookmark;
use Laudis\Neo4j\Databags\BookmarkHolder;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Databags\TransactionConfiguration;
use Laudis\Neo4j\Enum\AccessMode;
use Laudis\Neo4j\Enum\TransactionState;
use Laudis\Neo4j\Exception\IncompleteCommitException;
use Laudis\Neo4j\Exception\Neo4jException;
use Laudis\Neo4j\Exception\TransactionException;
use Laudis\Neo4j\Types\CypherList;

use function microtime;

use stdClass;
use Throwable;

/**
 * An explicit transaction over the Query API.
 *
 * The server closes a transaction as soon as one of its statements fails, so any error terminates it.
 */
final class HttpUnmanagedTransaction implements UnmanagedTransactionInterface
{
    private TransactionState $state = TransactionState::ACTIVE;
    private ?string $transactionId = null;
    private ?string $clusterAffinity = null;

    public function __construct(
        private readonly QueryApiConnection $connection,
        private readonly QueryApiResultFormatter $formatter,
        private readonly string $database,
        private readonly ?AccessMode $accessMode,
        private readonly TransactionConfiguration $config,
        private readonly BookmarkHolder $bookmarkHolder,
        private readonly SessionBookmarkTracker $bookmarkTracker,
    ) {
    }

    public function begin(): void
    {
        $this->assertActive('begin');
        if ($this->transactionId !== null) {
            return;
        }

        try {
            $this->bookmarkTracker->prepareForSend(true);
            $response = $this->connection->request(
                'POST',
                QueryApiConnection::transactionPath($this->database),
                QueryApiRequestBody::begin(
                    $this->formatter->getCodec(),
                    $this->accessMode,
                    $this->bookmarkHolder->getBookmark()->values(),
                    $this->config,
                ),
            );
            $this->transactionId = $response->getTransactionId();
            if ($this->transactionId === null) {
                throw new TransactionException('The server did not return a transaction id.');
            }
            $this->clusterAffinity = $response->clusterAffinity;
        } catch (Throwable $e) {
            $this->state = TransactionState::TERMINATED;

            throw $e;
        }
    }

    public function run(string $statement, iterable $parameters = []): SummarizedResult
    {
        return $this->runStatement(new Statement($statement, $parameters));
    }

    public function runStatement(Statement $statement): SummarizedResult
    {
        $this->assertActive('run a query on');
        $this->begin();

        $start = microtime(true);
        try {
            $response = $this->connection->request(
                'POST',
                QueryApiConnection::transactionPath($this->database, $this->transactionId),
                QueryApiRequestBody::statement($this->formatter->getCodec(), $statement),
                $this->clusterAffinity,
            );
        } catch (Throwable $e) {
            $this->state = TransactionState::TERMINATED;

            throw $e;
        }

        try {
            return $this->formatter->format($response, $statement, $this->database, $this->connection->getServerInfo(), $start);
        } catch (Throwable $e) {
            $this->state = TransactionState::TERMINATED;

            throw $e;
        }
    }

    public function runStatements(iterable $statements): CypherList
    {
        $tbr = [];
        foreach ($statements as $statement) {
            $tbr[] = $this->runStatement($statement);
        }

        return new CypherList($tbr);
    }

    public function commit(iterable $statements = []): CypherList
    {
        $this->assertActive('commit');

        $results = $this->runStatements($statements);

        $this->begin();

        if ($this->transactionId !== null) {
            try {
                $response = $this->connection->request(
                    'POST',
                    QueryApiConnection::transactionPath($this->database, $this->transactionId, true),
                    new stdClass(),
                    $this->clusterAffinity,
                );
            } catch (Neo4jException $e) {
                $this->state = TransactionState::TERMINATED;

                throw $e;
            } catch (Throwable $e) {
                $this->state = TransactionState::TERMINATED;

                throw new IncompleteCommitException('The server may have committed the transaction, but the driver did not receive confirmation.', $e);
            }

            $bookmarks = $response->getBookmarks();
            if ($bookmarks !== []) {
                $this->bookmarkHolder->setBookmarkFromServer(new Bookmark($bookmarks));
            }
        }

        $this->state = TransactionState::COMMITTED;

        return $results;
    }

    public function rollback(): void
    {
        if ($this->state === TransactionState::COMMITTED) {
            throw new TransactionException("Can't rollback a committed transaction.");
        }

        if ($this->state === TransactionState::ROLLED_BACK) {
            throw new TransactionException("Can't rollback a rolled back transaction.");
        }

        if ($this->state === TransactionState::ACTIVE && $this->transactionId !== null) {
            try {
                $this->connection->request(
                    'DELETE',
                    QueryApiConnection::transactionPath($this->database, $this->transactionId),
                    null,
                    $this->clusterAffinity,
                );
            } catch (Throwable $e) {
                $this->state = TransactionState::TERMINATED;

                throw $e;
            }
        }

        $this->state = TransactionState::ROLLED_BACK;
    }

    public function isRolledBack(): bool
    {
        return $this->state === TransactionState::ROLLED_BACK || $this->state === TransactionState::TERMINATED;
    }

    public function isCommitted(): bool
    {
        return $this->state === TransactionState::COMMITTED;
    }

    public function isFinished(): bool
    {
        return $this->state !== TransactionState::ACTIVE;
    }

    /**
     * @throws TransactionException
     */
    private function assertActive(string $action): void
    {
        $state = match ($this->state) {
            TransactionState::ACTIVE => null,
            TransactionState::TERMINATED => 'terminated',
            TransactionState::COMMITTED => 'committed',
            TransactionState::ROLLED_BACK => 'rolled back',
        };

        if ($state !== null) {
            throw new TransactionException(sprintf("Can't %s a %s transaction.", $action, $state));
        }
    }
}
