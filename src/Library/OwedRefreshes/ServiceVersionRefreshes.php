<?php

declare(strict_types=1);

namespace App\Library\OwedRefreshes;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ServiceVersionObserver;
use App\Connections\Registry\ServiceVersionRefresh;
use App\Core\Database\Migration\OwedRefresh;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Notices\Notice;
use App\Core\Notices\NoticeKind;
use App\Core\Notices\NoticeRepository;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Libraries\LibraryRepository;
use Override;

/**
 * Raises the refreshes a connection owes once its service reaches the version a descriptor
 * names, and records a version change as an event.
 *
 * A refresh is owed once per connection, the first time the monitor sees the service at or
 * above the minimum, so it fires whether the service or the app upgraded last. It is owed by
 * the libraries whose paths the connection serves. An open row gains those libraries, a
 * dismissed row stays dismissed, and a refresh is never raised twice for one connection. A
 * connection added after `connection_versions` raises nothing, because its first scan reads
 * the service fresh. See docs/HEALTH.md "Owed refreshes".
 */
final class ServiceVersionRefreshes implements ServiceVersionObserver
{
    public function __construct(
        private readonly ConnectionVersionRepository $versions,
        private readonly NoticeRepository            $notices,
        private readonly LibraryRepository           $libraryRepository,
        private readonly EventRecorder               $eventRecorder,
        private readonly ResultHandler               $resultHandler,
        private readonly LoggerInterface             $logger,
    ) {}

    #[Override]
    public function observe(Connection $connection, string $version): void
    {
        $version = trim($version);
        if ($version === '') {
            return;
        }
        $found = $this->versions->find($connection->id)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return;
        }
        $stored = $found->getValue();
        $met = array_values(array_filter(
            ConnectionTypes::find($connection->type)->versionRefreshes ?? [],
            static fn(ServiceVersionRefresh $declared): bool => $declared->isMetBy($version),
        ));

        if ($stored === null) {
            $keys = array_map(static fn(ServiceVersionRefresh $declared): string => $declared->refresh->key, $met);
            $this->versions->save($connection->id, new ConnectionVersion($version, $keys))->log($this->resultHandler, __METHOD__);
            return;
        }

        if ($stored->version !== '' && $stored->version !== $version) {
            $this->eventRecorder->record(EventType::ConnectionVersionChanged, self::changeMessage($connection, $stored->version, $version));
        }

        $due = array_values(array_filter(
            $met,
            static fn(ServiceVersionRefresh $declared): bool => !in_array($declared->refresh->key, $stored->metRefreshKeys, true),
        ));
        $raised = $due === [] ? [] : $this->raise($connection, $due);
        if ($stored->version === $version && $raised === []) {
            return;
        }

        $this->versions->save(
            $connection->id,
            new ConnectionVersion($version, array_values(array_unique([...$stored->metRefreshKeys, ...$raised]))),
        )->log($this->resultHandler, __METHOD__);
    }

    /**
     * Raises each refresh in `$due` for the libraries the connection serves.
     *
     * @param list<ServiceVersionRefresh> $due
     * @return list<string> the keys raised, or found dismissed or owed by no library
     */
    private function raise(Connection $connection, array $due): array
    {
        $rowsResult = $this->notices->all(NoticeKind::Refresh)->log($this->resultHandler, __METHOD__);
        $librariesResult = $this->libraryRepository->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);
        if ($rowsResult->isFailure() || $librariesResult->isFailure()) {
            return [];
        }
        $rows = $rowsResult->getValue();
        $libraries = $librariesResult->getValue();

        $raised = [];
        foreach ($due as $declared) {
            $refresh = $declared->refresh;
            $libraryIds = self::servedLibraryIds($libraries, $connection->id, $refresh);
            $row = $rows[$refresh->key] ?? null;
            if ($libraryIds === []) {
                $outcome = 'which no library it serves owes';
            } elseif ($row?->dismissedAt !== null) {
                $outcome = 'which the user dismissed before';
            } elseif ($this->owe($refresh, $libraryIds, $row)) {
                $outcome = sprintf('which %s now %s', CountFormatter::withNoun(count($libraryIds), 'library', 'libraries'), count($libraryIds) === 1 ? 'owes' : 'owe');
            } else {
                continue;
            }
            $raised[] = $refresh->key;
            $this->logger->verbose(sprintf(
                '%s (%s) reached version %s for the refresh %s, %s.',
                ConnectionTypeCatalog::label($connection->type),
                $connection->id,
                $declared->minimumVersion,
                $refresh->key,
                $outcome,
            ), LogCategory::forClass(self::class));
        }

        return $raised;
    }

    /**
     * Writes `$libraryIds` into the open row of `$refresh`, or raises the row.
     *
     * @param list<int> $libraryIds
     * @return bool whether the row now says what is owed
     */
    private function owe(OwedRefresh $refresh, array $libraryIds, ?Notice $row): bool
    {
        if ($row === null) {
            return $this->notices->raise(NoticeKind::Refresh, $refresh->key, OwedRefresh::encodeLibraryIds($libraryIds))
                ->log($this->resultHandler, __METHOD__)->isSuccess();
        }
        $owed = OwedRefresh::decodeLibraryIds($row->payloadJson, $problem);
        if ($problem !== null) {
            $this->logger->warning(
                StoredJsonProblem::row('notices', 'payload_json', NoticeKind::Refresh->storedKey($refresh->key), $problem, 'no owed libraries'),
                LogCategory::forClass(self::class),
            );
        }

        return $this->notices->updatePayload(NoticeKind::Refresh, $refresh->key, OwedRefresh::encodeLibraryIds([...$owed, ...$libraryIds]))
            ->log($this->resultHandler, __METHOD__)->isSuccess();
    }

    /**
     * The libraries with a path of the refresh's kinds that `$connectionKey` manages or serves.
     *
     * @param array<int, array<string, mixed>> $libraries as {@see LibraryRepository::listLibrariesWithPaths()} lists them
     * @return list<int>
     */
    private static function servedLibraryIds(array $libraries, string $connectionKey, OwedRefresh $refresh): array
    {
        $ids = [];
        foreach ($libraries as $library) {
            foreach (is_array($library['paths'] ?? null) ? $library['paths'] : [] as $path) {
                if (!is_array($path) || !$refresh->affectsPathType(Cast::toString($path['media_type'] ?? ''))) {
                    continue;
                }
                $servers = is_array($path['media_servers'] ?? null) ? $path['media_servers'] : [];
                if (($path['connection_config_key'] ?? null) === $connectionKey || in_array($connectionKey, $servers, true)) {
                    $ids[] = Cast::toInt($library['id'] ?? 0);
                    continue 2;
                }
            }
        }

        return array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
    }

    private static function changeMessage(Connection $connection, string $previous, string $version): string
    {
        $direction = version_compare(ServiceVersionRefresh::numeric($version) ?? '', ServiceVersionRefresh::numeric($previous) ?? '');
        $relation = $direction > 0 ? 'up from' : ($direction < 0 ? 'down from' : 'replacing');

        return sprintf(
            '%s (%s) now reports version %s, %s %s.',
            ConnectionTypeCatalog::label($connection->type),
            $connection->id,
            $version,
            $relation,
            $previous,
        );
    }
}
