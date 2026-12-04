<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use App\MediaServer\Support\MediaServerProviderEcho;
use App\MetadataProvider\MetadataProviderIdChanges;

/**
 * The libraries of each media server whose agent holds Tabularr's metadata provider, kept on the
 * connection as {@see ConnectionProperty::ProviderAgentLibraries}.
 *
 * The server's text in such a library is what the provider sent it, so the merge reads it as an echo,
 * see {@see MediaServerProviderEcho}. A sync keeps the verdict each time it reads the server's
 * libraries. When a library joins or leaves the list, the titles in it owe a merge, because the
 * server's text there now counts or no longer does, and the titles of a library that joins owe the
 * providers a reading of their credits, because the server's cast there no longer answers for them.
 */
class ProviderAgentLibraries
{
    public function __construct(
        private readonly ConnectionRepository $repository,
        private readonly MediaServerTitleRepository $titles,
        private readonly MediaTitleOwedMergeRepository $owedMerges,
        private readonly MetadataProviderIdChanges $idChanges,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Keeps the libraries a reading of the server found, and owes the merges their change asks for.
     *
     * @param list<string> $libraryIds
     */
    public function record(Connection $connection, array $libraryIds): void
    {
        $id = $this->repository->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
        if ($id->isFailure()) {
            return;
        }
        $libraryIds = array_values(array_unique(array_filter($libraryIds, static fn(string $libraryId): bool => $libraryId !== '')));
        sort($libraryIds);
        $before = $this->held()[$connection->id] ?? [];
        if ($libraryIds === $before) {
            return;
        }
        $kept = $this->repository->mergeProperties($id->getValue(), [ConnectionProperty::ProviderAgentLibraries->value => $libraryIds === [] ? null : $libraryIds])
            ->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            return;
        }
        $joined = array_values(array_diff($libraryIds, $before));
        $changed = [...$joined, ...array_values(array_diff($before, $libraryIds))];
        $titleIds = $this->titles->titleIdsInLibraries($id->getValue(), $changed)->log($this->resultHandler, __METHOD__);
        if ($titleIds->isFailure() || $titleIds->getValue() === []) {
            return;
        }
        $this->owedMerges->owe($titleIds->getValue())->log($this->resultHandler, __METHOD__);
        if ($joined !== []) {
            $castLost = $this->titles->titleIdsInLibraries($id->getValue(), $joined)->log($this->resultHandler, __METHOD__);
            if ($castLost->isSuccess()) {
                $this->idChanges->castLost($castLost->getValue());
            }
        }
    }

    /**
     * The kept library ids by connection key, for the connections that have any.
     *
     * @return array<string, list<string>>
     */
    public function held(): array
    {
        $held = $this->repository->propertyByConfigKey(ConnectionProperty::ProviderAgentLibraries)->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return [];
        }

        return array_filter(array_map(Cast::toNonEmptyStringList(...), $held->getValue()), static fn(array $ids): bool => $ids !== []);
    }
}
