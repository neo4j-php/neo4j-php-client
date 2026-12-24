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

namespace Laudis\Neo4j\Exception;

use RuntimeException;
use Throwable;

/**
 * The server may have committed the transaction, but the driver did not receive confirmation.
 *
 * Retrying would risk applying the same writes twice, so managed transactions must not retry this error.
 *
 * @psalm-immutable
 *
 * @psalm-suppress MutableDependency
 */
final class IncompleteCommitException extends RuntimeException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
