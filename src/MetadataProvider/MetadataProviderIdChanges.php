<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Model\MediaKind;
use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRole;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderIdVerdict;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Models\MetadataProviderTitleRow;
use App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;

/**
 * Owes a fetch from each usable metadata provider connection to each title whose tvdb, tmdb or
 * imdb id the canonical merge changed, and a fetch with credits to each title that lost its
 * media server cast.
 *
 * The merge runs after every sync, a sync task and a follow-up read included, so this catches
 * an id that reached a satellite after the last scan. An id that moved or went away is owed to
 * every connection. An id written where there was none is owed only to a connection that has
 * not answered for it yet, because a scan's final merge writes a new title's ids after the
 * provider passes read them. With no provider connection nothing is owed.
 */
class MetadataProviderIdChanges
{
    public function __construct(
        private readonly ProviderAvailability $availability,
        private readonly MetadataProviderOwedFetchRepository $owed,
        private readonly ConnectionRepository $connectionRepository,
        private readonly ResultHandler $resultHandler,
        private readonly MetadataProviderTitlesRegistry $titlesRegistry,
        private readonly MetadataProviderTitleRepository $rows,
        private readonly MetadataProviderConversionAbsenceRepository $conversionAbsences,
        private readonly MediaTitleOwedMergeRepository $owedMerges,
    ) {}

    /**
     * @param list<int> $movedTitleIds Titles whose id moved from one value to another or went away.
     * @param array<int, array{kind: MediaKind, ids: array<value-of<ExternalIdScheme>, string>}> $written
     *        Titles whose ids were written where there were none, with those ids.
     */
    public function idsChanged(array $movedTitleIds, array $written = []): void
    {
        if ($movedTitleIds === [] && $written === []) {
            return;
        }
        foreach ($this->connections() as ['id' => $connectionId, 'scheme' => $scheme]) {
            $owed = [...$movedTitleIds, ...$this->unanswered($connectionId, $scheme, $written)];
            if ($owed !== []) {
                $this->owed->owe([$connectionId], $owed)->log($this->resultHandler, __METHOD__);
            }
        }
    }

    /**
     * Owes each usable connection a fetch of the titles whose NFO ids changed, but for those whose
     * row stands on a person's match, another source's id, or the folder's token, which a file never
     * replaces. A row on the token is owed where the file may change its conflict flag.
     *
     * @param list<int> $titleIds
     * @param array<int, array<string, list<string>>> $named The ids by scheme a title's files name now. A title it lacks may name any.
     * @return Result<null> A failure to owe, which the caller's transaction rolls back.
     */
    public function nfoIdsChanged(array $titleIds, array $named = []): Result
    {
        foreach ($titleIds === [] ? [] : $this->connections() as ['id' => $connectionId]) {
            $rows = $this->rows->rowsFor($connectionId, $titleIds)->log($this->resultHandler, __METHOD__);
            $held = $rows->isFailure() ? [] : $rows->getValue();
            $owed = array_values(array_filter($titleIds, static fn(int $titleId): bool => !isset($held[$titleId]) || !self::outranksAFile($held[$titleId], $named[$titleId] ?? null)));
            $owes = $this->owed->owe([$connectionId], $owed);
            if ($owes->isFailure()) {
                return $owes;
            }
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Owes each usable connection a fetch of the series whose NFO file names another episode order.
     *
     * @param list<int> $titleIds
     * @return Result<null> A failure to owe, which the caller's transaction rolls back.
     */
    public function nfoOrdersChanged(array $titleIds): Result
    {
        $connectionIds = $titleIds === [] ? [] : array_column($this->connections(), 'id');

        return $this->owed->owe($connectionIds, $titleIds);
    }

    /** Whether a row on an NFO file's id stands on this id, or its record links it. */
    private static function fileMatchHolds(?MetadataProviderTitleRow $row, ExternalIdScheme $own, string $scheme, string $id): bool
    {
        return $row !== null && $row->isFetched() && $row->matchSource === MetadataProviderAnchor::NFO_SOURCE
            && strcasecmp($scheme === $own->value ? $row->providerId : $row->links[$scheme] ?? '', $id) === 0;
    }

    /** @param array<string, list<string>>|null $named */
    private static function outranksAFile(MetadataProviderTitleRow $row, ?array $named): bool
    {
        if ($row->matchKind === MetadataProviderMatchKind::FolderId) {
            $differs = $named === null || array_diff($named[$row->matchScheme->value ?? ''] ?? [], [MetadataProviderAnchors::anchorId($row)]) !== [];

            return $row->isFetched() && !$row->idConflict && !$differs;
        }

        return $row->isFetched() && $row->matchSource !== MetadataProviderAnchor::NFO_SOURCE && $row->matchKind !== MetadataProviderMatchKind::Search;
    }

    /**
     * Owes every usable connection a fetch with credits of each title, because a media server
     * item of the title matched another work and its cast goes. The title's stored provider
     * answer may be current and still hold no credits, since a title with a server cast asks
     * for none. A title whose NFO file names people owes a merge, which puts those in the cast's place.
     *
     * @param list<int> $titleIds
     */
    public function castLost(array $titleIds): void
    {
        if ($titleIds === []) {
            return;
        }
        $connectionIds = array_column($this->connections(), 'id');
        if ($connectionIds !== []) {
            $this->owed->owe($connectionIds, $titleIds, credits: true)->log($this->resultHandler, __METHOD__);
        }
        $this->owedMerges->oweWhereNfoFilesNamePeople($titleIds)->log($this->resultHandler, __METHOD__);
    }

    /**
     * The titles whose newly written ids a connection has not answered for. A connection has
     * answered for an id when it recorded that it holds no title under it, or refused its record
     * for the title. It has answered for its own scheme's id when its fetched row, not a search
     * match, stands on the id, or stands on another id whose record the title's other written
     * ids confirm, because the pass chose that record over the written one. Any fetched row
     * answers for the other schemes. A search match is replaced by a source's id, so it stands
     * on nothing. A match on an NFO file's id answers only for the id it stands on and those its record
     * links, so the id of a source that disagrees is asked.
     *
     * @param array<int, array{kind: MediaKind, ids: array<value-of<ExternalIdScheme>, string>}> $written
     * @return list<int>
     */
    private function unanswered(int $connectionId, ExternalIdScheme $own, array $written): array
    {
        if ($written === []) {
            return [];
        }
        $rows = $this->rows->rowsFor($connectionId, array_keys($written))->log($this->resultHandler, __METHOD__);
        $keys = [];
        foreach ($written as $titleId => ['kind' => $kind, 'ids' => $ids]) {
            foreach ($ids as $scheme => $id) {
                $keys[] = MetadataProviderAnchors::conversionKey($kind, ExternalIdScheme::from($scheme), $id);
                $keys[] = MetadataProviderAnchors::refusalKey($kind, ExternalIdScheme::from($scheme), $id, $titleId);
            }
        }
        $since = DbClock::fromTimestamp((int) DbClock::parse(DbClock::now()) - SettingsRegistry::METADATA_PROVIDER_REFETCH_AGE_DAYS * 86400);
        $misses = $keys === [] ? null : $this->conversionAbsences->missesAmong($connectionId, $keys, $since)->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure() || $misses?->isFailure() === true) {
            return array_keys($written);
        }
        $missed = $misses?->getValue() ?? [];

        $out = [];
        foreach ($written as $titleId => ['kind' => $kind, 'ids' => $ids]) {
            $row = $rows->getValue()[$titleId] ?? null;
            $stands = $row !== null && $row->isFetched() && $row->matchKind !== MetadataProviderMatchKind::Search && $row->matchSource !== MetadataProviderAnchor::NFO_SOURCE;
            $others = $ids;
            unset($others[$own->value]);
            $confirmed = $stands && MetadataProviderWitnesses::verdict($row->links, $others) === MetadataProviderIdVerdict::Confirmed;
            foreach ($ids as $scheme => $id) {
                $recorded = isset($missed[MetadataProviderAnchors::conversionKey($kind, ExternalIdScheme::from($scheme), $id)])
                    || isset($missed[MetadataProviderAnchors::refusalKey($kind, ExternalIdScheme::from($scheme), $id, $titleId)]);
                $answered = $recorded || self::fileMatchHolds($row, $own, $scheme, $id) || ($scheme === $own->value ? $stands && ($row->providerId === $id || $confirmed) : $stands);
                if (!$answered) {
                    $out[] = $titleId;
                    break;
                }
            }
        }

        return $out;
    }

    /** @return list<array{id: int, scheme: ExternalIdScheme}> */
    private function connections(): array
    {
        $out = [];
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            $titles = $this->titlesRegistry->forType($type);
            if ($titles === null) {
                continue;
            }
            foreach ($this->availability->usableConnections($type) as $connection) {
                $id = $this->connectionRepository->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
                if ($id->isSuccess() && $id->getValue() > 0) {
                    $out[] = ['id' => $id->getValue(), 'scheme' => $titles->idScheme()];
                }
            }
        }

        return $out;
    }
}
