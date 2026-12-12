<?php

declare(strict_types=1);

namespace App\Nfo\OtherWriters;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ServiceVersionObserver;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;

/**
 * Knows which connected services write NFO files where Tabularr writes them too, so each would replace
 * the other's.
 *
 * The setting is read through the service's API when Write NFO Files is about to run, and once an hour by
 * the connection monitor while Tabularr has written files. What was read is kept with the connection,
 * because a health check may not ask a service.
 */
class NfoOtherWriterStatus implements ServiceVersionObserver
{
    /** @var array<string, float> when each connection was last asked, by its key */
    private array $askedAt = [];

    public function __construct(
        private readonly NfoOtherWriters $writers,
        private readonly ConnectionRegistry $registry,
        private readonly ConnectionRepository $connections,
        private readonly NfoOtherWriterScope $scope,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Asks every enabled service again.
     *
     * @return list<NfoConnectionWriting> the ones that write NFO files. One that does not answer is left out, because nothing is known of it.
     */
    public function ask(): array
    {
        $writing = [];
        foreach ($this->registry->getEnabledConnections() as $connection) {
            $writings = $connection->isUsable() ? $this->askOne($connection) : [];
            if ($writings !== []) {
                $writing[] = new NfoConnectionWriting($connection, $writings);
            }
        }

        return $writing;
    }

    /**
     * What was last read, without asking, and none when it does not read.
     *
     * @return list<NfoConnectionWriting> the enabled services that wrote NFO files then, where Tabularr wrote some
     */
    public function known(): array
    {
        return $this->knownIfRead() ?? [];
    }

    /**
     * What was last read, without asking, or null when the record or Tabularr's own NFO files do
     * not read, which the health check tells from none.
     *
     * @return list<NfoConnectionWriting>|null the enabled services that wrote NFO files then, where Tabularr wrote some
     */
    public function knownIfRead(): ?array
    {
        $stored = $this->connections->propertyByConfigKey(ConnectionProperty::WritesNfo)->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return null;
        }
        if ($stored->getValue() === []) {
            return [];
        }
        $writing = [];
        foreach ($this->registry->getEnabledConnections() as $connection) {
            $writings = NfoOtherWriting::listFrom($stored->getValue()[$connection->id] ?? null);
            if ($writings === [] || !$connection->isUsable() || $this->writers->forType($connection->type) === null) {
                continue;
            }
            $known = new NfoConnectionWriting($connection, $writings);
            $wrote = $this->scope->tabularrWroteIfRead($known);
            if ($wrote === null) {
                return null;
            }
            if ($wrote) {
                $writing[] = $known;
            }
        }

        return $writing;
    }

    #[\Override]
    public function observe(Connection $connection, string $version): void
    {
        $last = $this->askedAt[$connection->id] ?? null;
        $due = $last === null || $this->clock->now() - $last >= SettingsRegistry::NFO_CONSUMER_ASK_SECONDS;
        if ($due && $this->writers->forType($connection->type) !== null && $this->scope->tabularrWroteOfKind(ConnectionTypes::find($connection->type)?->libraryKind)) {
            $this->askOne($connection);
        }
    }

    /** @return list<NfoOtherWriting> */
    private function askOne(Connection $connection): array
    {
        $writer = $this->writers->forType($connection->type);
        if ($writer === null) {
            return [];
        }
        $this->askedAt[$connection->id] = $this->clock->now();
        $writings = $writer->writings($connection)->log($this->resultHandler, __METHOD__);
        if ($writings->isFailure()) {
            return [];
        }
        $id = $this->connections->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
        if ($id->isSuccess() && $id->getValue() > 0) {
            $stored = array_map(static fn(NfoOtherWriting $writing): array => $writing->toArray(), $writings->getValue());
            $this->connections->mergeProperties($id->getValue(), [ConnectionProperty::WritesNfo->value => $stored === [] ? null : $stored])->log($this->resultHandler, __METHOD__);
        }

        return $writings->getValue();
    }
}
