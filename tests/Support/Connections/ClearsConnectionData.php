<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Connections\Registry\ConnectionDataClear;
use App\Connections\Registry\ConnectionDataClearOutcome;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionDataClears;
use App\Core\Database\MainDatabase;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MetadataProvider\MetadataProviderIdChanges;
use DI\Container;

/** Runs the owed clears of a migrated test database through production wiring. */
trait ClearsConnectionData
{
    private ?Container $clearContainer = null;

    private function clearContainer(MainDatabase $main, LoggerInterface $logger): Container
    {
        return $this->clearContainer ??= new Container([
            ...ConnectionsDefinitions::definitions(),
            MainDatabase::class => $main,
            LoggerInterface::class => $logger,
            MetadataProviderIdChanges::class => self::createStub(MetadataProviderIdChanges::class),
        ]);
    }

    private function dataClears(MainDatabase $main, LoggerInterface $logger): ConnectionDataClears
    {
        $clears = $this->clearContainer($main, $logger)->get(ConnectionDataClears::class);
        self::assertInstanceOf(ConnectionDataClears::class, $clears);

        return $clears;
    }

    private function clearRepository(MainDatabase $main, LoggerInterface $logger): ConnectionDataClearRepository
    {
        $repository = $this->clearContainer($main, $logger)->get(ConnectionDataClearRepository::class);
        self::assertInstanceOf(ConnectionDataClearRepository::class, $repository);

        return $repository;
    }

    /** @return list<ConnectionDataClear> */
    private function owedClears(MainDatabase $main, LoggerInterface $logger): array
    {
        $owed = $this->clearRepository($main, $logger)->owed();
        self::assertTrue($owed->isSuccess(), $owed->getMessage());

        return $owed->getValue();
    }

    /**
     * Runs every owed clear, and returns the last one's answer.
     *
     * @return Result<ConnectionDataClearOutcome>|null
     */
    private function runOwedClears(MainDatabase $main, LoggerInterface $logger): ?Result
    {
        $last = null;
        foreach ($this->owedClears($main, $logger) as $clear) {
            $last = $this->dataClears($main, $logger)->run($clear, static fn(): bool => true);
        }

        return $last;
    }
}
