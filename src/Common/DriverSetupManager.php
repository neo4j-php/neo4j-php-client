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

namespace Laudis\Neo4j\Common;

use function array_key_exists;
use function array_key_first;
use function array_reduce;

use Bolt\error\ConnectException;
use Countable;
use InvalidArgumentException;
use Laudis\Neo4j\Authentication\Authenticate;
use Laudis\Neo4j\Contracts\DriverInterface;
use Laudis\Neo4j\Databags\DriverConfiguration;
use Laudis\Neo4j\Databags\DriverSetup;
use Laudis\Neo4j\Databags\SessionConfiguration;
use Laudis\Neo4j\DriverFactory;
use Laudis\Neo4j\Exception\ConnectionPoolException;
use Laudis\Neo4j\Exception\Neo4jException;
use Laudis\Neo4j\Formatter\SummarizedResultFormatter;

use const PHP_INT_MIN;

use Psr\Log\LogLevel;
use RuntimeException;
use SplPriorityQueue;

use function sprintf;

class DriverSetupManager implements Countable
{
    private const DEFAULT_DRIVER_CONFIG = 'bolt://localhost:7687';

    /** @var array<string, SplPriorityQueue<int, DriverSetup>> */
    private array $driverSetups = [];
    /** @var array<string, DriverInterface> */
    private array $drivers = [];
    private ?string $default = null;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private SummarizedResultFormatter $formatter,
        private DriverConfiguration $configuration,
    ) {
    }

    public function getDriverConfiguration(): DriverConfiguration
    {
        return $this->configuration;
    }

    /**
     * @psalm-mutation-free
     */
    public function withDriverConfiguration(DriverConfiguration $config): self
    {
        $tbr = clone $this;

        $tbr->configuration = $config;

        return $tbr;
    }

    /**
     * @psalm-mutation-free
     */
    public function withSetup(DriverSetup $setup, ?string $alias = null, ?int $priority = 0): self
    {
        $alias ??= $this->decideAlias($alias);

        $setups = $this->driverSetups;

        /** @var SplPriorityQueue<int, DriverSetup> $splPriorityQueue */
        $splPriorityQueue = new SplPriorityQueue();
        $setups[$alias] ??= $splPriorityQueue;
        /** @psalm-suppress ImpureMethodCall */
        $setups[$alias]->insert($setup, $priority ?? 0);

        $tbr = clone $this;
        $tbr->driverSetups = $setups;

        return $tbr;
    }

    public function hasDriver(string $alias): bool
    {
        return array_key_exists($alias, $this->driverSetups);
    }

    public function getDriver(SessionConfiguration $config, ?string $alias = null): DriverInterface
    {
        [$driver, $urisTried, $alias] = $this->connect($config, $alias);
        if ($driver !== null) {
            return $driver;
        }

        throw new RuntimeException(sprintf('Cannot connect to any server on alias: %s with Uris: (\'%s\')', $alias, implode('\', ', array_unique($urisTried))));
    }

    /**
     * Resets the driver for the given alias, so that it will be recreated on the next call to getDriver, verifying the connection again.
     */
    public function resetDriver(?string $alias): void
    {
        $alias ??= $this->decideAlias($alias);

        unset($this->drivers[$alias]);
    }

    public function verifyConnectivity(SessionConfiguration $config, ?string $alias = null): bool
    {
        try {
            [$driver] = $this->connect($config, $alias);
        } catch (Neo4jException $e) {
            throw $e;
        } catch (ConnectException|ConnectionPoolException|RuntimeException $e) {
            $this->getLogger()?->log(
                LogLevel::WARNING,
                sprintf('Could not connect to server using alias (%s)', $alias ?? '<default>'),
                ['exception' => $e]
            );

            return false;
        }

        if ($driver !== null) {
            return true;
        }

        $this->getLogger()?->log(
            LogLevel::WARNING,
            sprintf('Could not connect to server using alias (%s)', $alias ?? '<default>')
        );

        return false;
    }

    /**
     * @return array{0: ?DriverInterface, 1: list<string>, 2: string}
     */
    private function connect(SessionConfiguration $config, ?string $alias): array
    {
        $alias ??= $this->decideAlias($alias);

        if (!array_key_exists($alias, $this->driverSetups)) {
            if ($alias !== 'default') {
                throw new InvalidArgumentException(sprintf('Cannot find a driver setup with alias: "%s"', $alias));
            }

            /** @var SplPriorityQueue<int, DriverSetup> */
            $this->driverSetups['default'] = new SplPriorityQueue();
            $setup = new DriverSetup(Uri::create(self::DEFAULT_DRIVER_CONFIG), Authenticate::disabled($config->getLogger()));
            $this->driverSetups['default']->insert($setup, PHP_INT_MIN);

            return $this->connect($config, $alias);
        }

        if (array_key_exists($alias, $this->drivers)) {
            return [$this->drivers[$alias], [], $alias];
        }

        $urisTried = [];
        // SplPriorityQueue iteration extracts nodes. Clone so a failed pass does not drain the configured setups.
        $setups = clone $this->driverSetups[$alias];
        foreach ($setups as $setup) {
            $uri = $setup->getUri();
            $auth = $setup->getAuth();

            $driver = DriverFactory::create($uri, $this->configuration, $auth, $this->formatter);
            $urisTried[] = $uri->__toString();
            try {
                if ($driver->verifyConnectivity($config)) {
                    $this->drivers[$alias] = $driver;

                    return [$driver, $urisTried, $alias];
                }
            } catch (Neo4jException $e) {
                throw $e;
            } catch (ConnectException|ConnectionPoolException|RuntimeException $e) {
                $this->getLogger()?->log(
                    LogLevel::WARNING,
                    sprintf('Could not connect to server on URI %s', $uri->__toString()),
                    ['exception' => $e]
                );
            }
        }

        return [null, $urisTried, $alias];
    }

    /**
     * @psalm-mutation-free
     */
    private function decideAlias(?string $alias): string
    {
        return $alias ?? $this->default ?? array_key_first($this->driverSetups) ?? 'default';
    }

    public function getDefaultAlias(): string
    {
        return $this->decideAlias(null);
    }

    /**
     * @psalm-mutation-free
     */
    public function withDefault(string $default): self
    {
        $tbr = clone $this;
        $tbr->default = $default;

        return $tbr;
    }

    public function count(): int
    {
        return array_reduce($this->driverSetups, static fn (int $acc, SplPriorityQueue $x) => $acc + $x->count(), 0);
    }

    /**
     * @template U
     *
     * @psalm-mutation-free
     */
    public function withFormatter(SummarizedResultFormatter $formatter): self
    {
        $tbr = clone $this;
        $tbr->formatter = $formatter;

        return $tbr;
    }

    /**
     * @psalm-mutation-free
     */
    public function getLogger(): ?Neo4jLogger
    {
        return $this->configuration->getLogger();
    }
}
