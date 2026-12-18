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

namespace Laudis\Neo4j\TestkitBackend\Handlers;

use function get_debug_type;

use Laudis\Neo4j\Bolt\Session as BoltSession;
use Laudis\Neo4j\Databags\TransactionConfiguration;
use Laudis\Neo4j\TestkitBackend\Contracts\RequestHandlerInterface;
use Laudis\Neo4j\TestkitBackend\Contracts\TestkitResponseInterface;
use Laudis\Neo4j\TestkitBackend\MainRepository;
use Laudis\Neo4j\TestkitBackend\Requests\SessionWriteTransactionRequest;
use Laudis\Neo4j\TestkitBackend\Responses\BackendErrorResponse;
use Laudis\Neo4j\TestkitBackend\Responses\RetryableTryResponse;
use Symfony\Component\Uid\Uuid;

/**
 * @implements RequestHandlerInterface<SessionWriteTransactionRequest>
 */
final class SessionWriteTransaction implements RequestHandlerInterface
{
    private MainRepository $repository;

    public function __construct(MainRepository $repository)
    {
        $this->repository = $repository;
    }

    /**
     * @param SessionWriteTransactionRequest $request
     */
    public function handle($request): TestkitResponseInterface
    {
        $session = $this->repository->getSession($request->getSessionId());

        $config = TransactionConfiguration::default();

        if ($request->getTimeout()) {
            $config = $config->withTimeout($request->getTimeout());
        }

        if ($request->getTxMeta()) {
            $metaData = $request->getTxMeta();
            $actualMeta = [];
            if ($metaData !== null) {
                foreach ($metaData as $key => $meta) {
                    $actualMeta[$key] = AbstractRunner::decodeToValue($meta);
                }
            }
            $config = $config->withMetaData($actualMeta);
        }

        if (!$session instanceof BoltSession) {
            return new BackendErrorResponse('Managed transactions require a Bolt session, got '.get_debug_type($session));
        }

        $tx = $session->beginWriteTransaction($config);

        $id = Uuid::v4();
        $this->repository->addTransaction($id, $tx);
        $this->repository->bindTransactionToSession($request->getSessionId(), $id);
        $this->repository->setSessionRetryContext($request->getSessionId(), $config, true);
        $this->repository->resetSessionRetryAttempts($request->getSessionId());

        return new RetryableTryResponse($id);
    }
}
