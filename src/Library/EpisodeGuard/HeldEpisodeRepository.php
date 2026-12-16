<?php

declare(strict_types=1);

namespace App\Library\EpisodeGuard;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Extensions\FileTypeService;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaManager\SonarrFilePlacement;
use App\MetadataProvider\EpisodeMap\EpisodeName;
use App\MetadataProvider\EpisodeMap\EpisodeProof;
use App\MetadataProvider\EpisodeMap\FileNamedOtherwise;
use App\MetadataProvider\MetadataProviderTitlesRegistry;

/**
 * Reads which episodes the files of a series hold, from the media manager and the episode map. The
 * merged name is no evidence, because a media server may have given it. It reads them by the rules
 * the wrong episode guard reads them by, {@see ShownEpisodeRepository::suspects()}, so Set Episode
 * Order judges a file as the guard does once the order is set.
 */
class HeldEpisodeRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MetadataProviderTitlesRegistry $titles,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The episodes of these files and of the others of their series, in each file's order. A series
     * in two libraries of a media server is two series of the app. With `$read` each series is read
     * once for the request that made it, however often it asks.
     *
     * @param list<string> $paths
     * @return Result<array<string, list<HeldEpisode>>> by path
     */
    public function atPaths(array $paths, ?HeldEpisodesRead $read = null): Result
    {
        $titleIds = [];
        foreach (array_chunk($paths, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $in = SqlBoundList::in('mf.file_path', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT DISTINCT mi.media_title_id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mf.deleted_at IS NULL AND ' . $in->sql,
                $in->bindings,
                'series of files',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $titleIds[RowCast::int($row['media_title_id'] ?? null)] = true;
            }
        }
        $held = [];
        foreach (array_keys($titleIds) as $titleId) {
            $of = $read === null ? $this->ofTitle($titleId) : $read->ofTitle($titleId, $this->ofTitle(...));
            if ($of->isFailure()) {
                return $of;
            }
            $held += $of->getValue();
        }

        return Result::successWithArray($held, '', LogLevel::Debug);
    }

    /**
     * The episodes of each live video file of a series, in the file's order. A file Sonarr manages holds
     * the episode Sonarr has it on, which {@see SonarrFilePlacement} reads, and is named by Sonarr's
     * title of it. For a file Sonarr does not
     * manage, whose own name names its episode where Sonarr's names another, Sonarr's name and date
     * are of that other episode, so they are left out, as the guard leaves them out, and where no
     * person chose its episode yet it is not known and named by the episode its file name gives.
     *
     * @return Result<array<string, list<HeldEpisode>>> by path
     */
    public function ofTitle(int $titleId): Result
    {
        /* sql-identifier: entryWinningIdSubquery() and listsFile() are literal SQL */
        $files = $this->runner->fetchAll(
            'SELECT mf.id AS media_file_id, mf.file_path, mf.filename, mf.file_extension, mei.media_entry_id, mme.id AS manager_id, mme.title AS manager_name, mme.release_date, mv.number AS season,
                    ' . MediaManagerWinningRow::listsFile('mf.id') . ' AS listed
               FROM media_items mi
               JOIN media_files mf ON mf.media_item_id = mi.id AND mf.deleted_at IS NULL
               JOIN media_entry_items mei ON mei.media_item_id = mi.id
               JOIN media_entries me ON me.id = mei.media_entry_id
               JOIN media_volumes mv ON mv.id = me.media_volume_id
               LEFT JOIN mediamanager_entries mme ON mme.id = ' . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . '
              WHERE mi.media_title_id = :title_id
              ORDER BY mf.file_path, mei.position',
            [':title_id' => [$titleId, SQLITE3_INTEGER]],
            'episodes of a series\' files',
            LogCategory::forClass(self::class),
        );
        if ($files->isFailure()) {
            return $files;
        }
        $known = $this->known($titleId);
        if ($known->isFailure()) {
            return $known;
        }
        $seriesKeys = $this->seriesKeys($titleId);
        if ($seriesKeys->isFailure()) {
            return $seriesKeys;
        }
        $disputed = $this->disputed($titleId);
        if ($disputed->isFailure()) {
            return $disputed;
        }
        $proved = $this->proved($titleId);
        if ($proved->isFailure()) {
            return $proved;
        }
        $placement = SonarrFilePlacement::ofTitles($this->runner, [$titleId]);
        if ($placement->isFailure()) {
            return $placement;
        }
        $provedAt = [];
        foreach ($proved->getValue() as $provedEntryId => $of) {
            if ($of['ids'] !== []) {
                $provedAt[$of['place']] = ['entry' => $provedEntryId, 'ids' => $of['ids']];
            }
        }
        $primary = array_fill_keys(FileTypeService::primaryMediaExtensions(), true);
        $held = [];
        foreach ($files->getValue() as $row) {
            // A subtitle or another sidecar beside the video holds no episode of its own, and no media server lists it as one.
            if (!isset($primary[strtolower(RowCast::string($row['file_extension'] ?? null))])) {
                continue;
            }
            $entryId = RowCast::int($row['media_entry_id'] ?? null);
            $fileId = RowCast::int($row['media_file_id'] ?? null);
            $placed = $placement->getValue()->fileElsewhere($fileId, $entryId);
            // The matches of the entry are of the file Sonarr has on the entry's own episode where it holds one
            // beside a copy Sonarr has elsewhere, so the copy's are those of the entry of its own episode.
            $matchesOf = $placed === null || $placement->getValue()->elsewhere($entryId)?->entryId === $placed->entryId ? $entryId : $placed->entryId;
            if ($placed !== null) {
                $row['manager_name'] = $placed->title;
                $row['release_date'] = $placed->releaseDate;
            }
            $of = $known->getValue()[$matchesOf] ?? ['names' => [], 'dates' => [], 'ids' => [], 'sonarrDiffers' => false];
            $manager = $of['sonarrDiffers'] ? ['name' => '', 'date' => ''] : ['name' => RowCast::string($row['manager_name'] ?? null), 'date' => RowCast::string($row['release_date'] ?? null)];
            $names = self::filled([$manager['name'], ...$of['names']]);
            $other = array_values(array_diff($disputed->getValue()[$matchesOf] ?? [], $names));
            // A file Sonarr keeps a record of on no episode, beside the file Sonarr has on the episode, is judged by its own name.
            $managed = ($row['manager_id'] ?? null) !== null && RowCast::int($row['listed'] ?? null) === 1 && !$placement->getValue()->besideTheEpisodesFile($fileId, $entryId);
            $held[RowCast::string($row['file_path'] ?? null)][] = new HeldEpisode(
                $managed ? $names[0] ?? '' : $other[0] ?? $names[0] ?? '',
                $names,
                self::filled([$manager['date'], ...$of['dates']]),
                array_map(self::filled(...), $of['ids']),
                RowCast::nullableInt($row['season'] ?? null),
                $of['sonarrDiffers'],
                $seriesKeys->getValue(),
                $other,
                $proved->getValue()[$matchesOf]['why'] ?? HeldEpisode::TO_CHECK,
                $proved->getValue()[$matchesOf]['ids'] ?? [],
                $proved->getValue()[$matchesOf]['whyNot'] ?? [],
                // Sonarr's title stands for the file only where Sonarr manages the file, because a file it does not manage keeps its own name as its evidence.
                $managed ? RowCast::string($row['manager_name'] ?? null) : null,
                $entryId,
                $managed,
                FileNamedOtherwise::numbersOther(RowCast::string($row['filename'] ?? null), $placement->getValue()->ofFile($fileId)),
                $provedAt,
                $matchesOf,
            );
        }

        return Result::successWithArray($held, '', LogLevel::Debug);
    }

    /**
     * What the providers hold of each episode the map knows a file holds, by the guard's rule
     * {@see ShownEpisodeRepository::KNOWN}: the names and dates of every episode a match names, its
     * ids, and whether a match says Sonarr names another episode than the file's own name.
     *
     * The provider episodes of the series are read once and each match finds its own among them by
     * service and provider id, because a join that seeks them for every match can only narrow them
     * to the series, which then reads every episode of a long series once for each match. A match
     * whose episodes the providers no longer list still counts, with no name or date.
     *
     * @return Result<array<int, array{names: list<string>, dates: list<string>, ids: array<string, list<string>>, sonarrDiffers: bool}>> by entry
     */
    private function known(int $titleId): Result
    {
        $matches = $this->runner->fetchAll(
            'SELECT m.media_entry_id, m.service, m.provider_id, m.provider_ids_json, m.proofs_json
               FROM media_entries me
               JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.provider_id IS NOT NULL AND ' . ShownEpisodeRepository::KNOWN . '
              WHERE me.media_title_id = :title_id',
            [':title_id' => [$titleId, SQLITE3_INTEGER]] + ShownEpisodeRepository::knownBindings(),
            'known episodes of a series',
            LogCategory::forClass(self::class),
        );
        if ($matches->isFailure()) {
            return $matches;
        }
        $episodes = $this->providerEpisodes($titleId);
        if ($episodes->isFailure()) {
            return $episodes;
        }
        $differs = '"' . EpisodeProof::SonarrDiffers->label() . '"';
        $known = [];
        foreach ($matches->getValue() as $row) {
            $entryId = RowCast::int($row['media_entry_id'] ?? null);
            $service = RowCast::string($row['service'] ?? null);
            $scheme = $this->titles->forType($service)?->idScheme()->value ?? '';
            $idsJson = RowCast::nullableString($row['provider_ids_json'] ?? null);
            $more = Json::decodeArrayOrEmpty($idsJson ?? '');
            $found = [];
            foreach (self::listedIds($idsJson, RowCast::string($row['provider_id'] ?? null)) as $id) {
                $found += $episodes->getValue()[$service][$id] ?? [];
            }
            ksort($found);
            $known[$entryId] ??= ['names' => [], 'dates' => [], 'ids' => [], 'sonarrDiffers' => false];
            foreach ($found === [] ? [['name' => '', 'date' => '']] : $found as $episode) {
                $known[$entryId]['names'][] = $episode['name'];
                $known[$entryId]['dates'][] = $episode['date'];
                $known[$entryId]['ids'][$scheme] = [
                    ...$known[$entryId]['ids'][$scheme] ?? [],
                    RowCast::string($row['provider_id'] ?? null),
                    ...array_values(array_map(strval(...), array_filter($more, is_scalar(...)))),
                ];
            }
            $known[$entryId]['sonarrDiffers'] = $known[$entryId]['sonarrDiffers'] || str_contains(RowCast::string($row['proofs_json'] ?? null), $differs);
        }

        return Result::successWithArray($known, '', LogLevel::Debug);
    }

    /**
     * The name and air date of each episode the providers list for a series, by service and provider
     * id, each keyed by its place in the providers' own order, by absolute number and then as stored,
     * so the episodes a match names come out in the order the providers number them.
     *
     * @return Result<array<string, array<string, array<int, array{name: string, date: string}>>>>
     */
    private function providerEpisodes(int $titleId): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT service, provider_id, name, air_date
               FROM metadataprovider_entries
              WHERE media_title_id = :title_id AND provider_id IS NOT NULL
              ORDER BY absolute_number, id',
            [':title_id' => [$titleId, SQLITE3_INTEGER]],
            'provider episodes of a series',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $episodes = [];
        foreach ($rows->getValue() as $place => $row) {
            $episodes[RowCast::string($row['service'] ?? null)][RowCast::string($row['provider_id'] ?? null)][$place] = [
                'name' => RowCast::string($row['name'] ?? null),
                'date' => RowCast::string($row['air_date'] ?? null),
            ];
        }

        return Result::successWithArray($episodes, '', LogLevel::Debug);
    }

    /**
     * The provider ids a match names, each once: the values its list of ids holds where it has one,
     * and its one provider id otherwise.
     *
     * @return list<string>
     */
    private static function listedIds(?string $idsJson, string $providerId): array
    {
        if ($idsJson === null) {
            return [$providerId];
        }
        $listed = Json::decodeValue($idsJson, $error);
        $ids = [];
        foreach (is_array($listed) ? $listed : [$listed] as $id) {
            if (is_string($id) || is_int($id)) {
                $ids[(string) $id] = true;
            } elseif (is_bool($id)) {
                $ids[$id ? '1' : '0'] = true;
            }
        }

        return array_map(strval(...), array_keys($ids));
    }

    /**
     * Why no match proves the episode each file holds, for a media server's cell, by
     * {@see ShownEpisodeRepository::PROVED}: '' where one does, {@see HeldEpisode::BY_NUMBER} where
     * a sure match rests on the file's number alone or on that and a server's ID, and none for a
     * file no match is sure of. Beside it, the ids of the matches that prove the episode and why
     * each provider's match that proves nothing does not, {@see HeldEpisode::TO_CHECK} for one that
     * waits for a person before {@see HeldEpisode::BY_NUMBER}, by scheme, which
     * {@see HeldEpisode::whyNotKnown()} compares with what a server shows, and the episode's place in
     * the library, such as `1:2`.
     *
     * @return Result<array<int, array{why: string, ids: array<string, list<string>>, whyNot: array<string, string>, place: string}>> by entry
     */
    private function proved(int $titleId): Result
    {
        $rows = $this->runner->fetchAll(
            /* sql-identifier: PROVED is a literal constant */
            "SELECT m.media_entry_id, mv.number || ':' || me.number AS place, m.service, m.provider_id, m.provider_ids_json, CASE WHEN " . ShownEpisodeRepository::PROVED . " THEN 1 ELSE 0 END AS proved,
                    CASE WHEN m.joined = 1 AND m.state IN ('sure', 'person') THEN 1 ELSE 0 END AS sure
               FROM media_entries me
               JOIN media_volumes mv ON mv.id = me.media_volume_id
               JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.provider_id IS NOT NULL
              WHERE me.media_title_id = :title_id",
            [':title_id' => [$titleId, SQLITE3_INTEGER]] + ShownEpisodeRepository::provedBindings(),
            'proved episodes of a series',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $proved = [];
        foreach ($rows->getValue() as $row) {
            $entryId = RowCast::int($row['media_entry_id'] ?? null);
            $scheme = $this->titles->forType(RowCast::string($row['service'] ?? null))?->idScheme()->value ?? '';
            $of = $proved[$entryId] ?? ['proved' => false, 'sure' => false, 'ids' => [], 'whyNot' => [], 'place' => RowCast::string($row['place'] ?? null)];
            $isProved = RowCast::int($row['proved'] ?? null) === 1;
            $isSure = RowCast::int($row['sure'] ?? null) === 1;
            $of['proved'] = $of['proved'] || $isProved;
            $of['sure'] = $of['sure'] || $isSure;
            if ($isProved) {
                $more = Json::decodeArrayOrEmpty(RowCast::string($row['provider_ids_json'] ?? null));
                $of['ids'][$scheme] = [...$of['ids'][$scheme] ?? [], RowCast::string($row['provider_id'] ?? null), ...array_values(array_map(strval(...), array_filter($more, is_scalar(...))))];
            } elseif ($isSure) {
                $of['whyNot'][$scheme] ??= HeldEpisode::BY_NUMBER;
            } else {
                $of['whyNot'][$scheme] = HeldEpisode::TO_CHECK;
            }
            $proved[$entryId] = $of;
        }

        return Result::successWithArray(array_map(static fn(array $of): array => [
            'why'    => $of['proved'] ? '' : ($of['sure'] ? HeldEpisode::BY_NUMBER : HeldEpisode::TO_CHECK),
            'ids'    => $of['ids'],
            'whyNot' => array_diff_key($of['whyNot'], $of['ids']),
            'place'  => $of['place'],
        ], $proved), '', LogLevel::Debug);
    }

    /**
     * The names of the episodes each file's own name gives where Sonarr has it under another episode
     * and no person decided which it holds: its match waits for review with Sonarr Differs.
     *
     * @return Result<array<int, list<string>>> by entry
     */
    private function disputed(int $titleId): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT m.media_entry_id, e.name
               FROM media_entries me
               JOIN metadataprovider_entry_matches m ON m.media_entry_id = me.id AND m.state = 'review' AND instr(COALESCE(m.proofs_json, ''), :differs) > 0
               JOIN metadataprovider_entries e ON e.media_title_id = me.media_title_id AND e.service = m.service
                    AND e.provider_id IN (SELECT ids.value FROM json_each(COALESCE(m.provider_ids_json, json_array(m.provider_id))) ids)
              WHERE me.media_title_id = :title_id AND e.name IS NOT NULL AND e.name <> ''",
            [':title_id' => [$titleId, SQLITE3_INTEGER], ':differs' => ['"' . EpisodeProof::SonarrDiffers->label() . '"', SQLITE3_TEXT]],
            'episodes the files of a series are named for where Sonarr has them under others',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $disputed = [];
        foreach ($rows->getValue() as $row) {
            $disputed[RowCast::int($row['media_entry_id'] ?? null)][] = RowCast::string($row['name'] ?? null);
        }

        return Result::successWithArray(array_map(self::filled(...), $disputed), '', LogLevel::Debug);
    }

    /**
     * The IDs of every episode the providers list for a series, by ID scheme, such as tmdb, whether
     * or not a file holds it, because Tabularr keeps each provider's whole series. Set Episode Order
     * compares an order's list with them to tell the series' own show from another one.
     *
     * @return Result<array<string, list<string>>>
     */
    public function seriesIds(int $titleId): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT /* bulk-read-allow: the episodes of one series */ DISTINCT service, provider_id FROM metadataprovider_entries
              WHERE media_title_id = :title_id AND provider_id IS NOT NULL AND provider_id <> ''",
            [':title_id' => [$titleId, SQLITE3_INTEGER]],
            'episode IDs of a series',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $ids = [];
        foreach ($rows->getValue() as $row) {
            $scheme = $this->titles->forType(RowCast::string($row['service'] ?? null))?->idScheme()->value ?? '';
            if ($scheme !== '') {
                $ids[$scheme][] = RowCast::string($row['provider_id'] ?? null);
            }
        }

        return Result::successWithArray($ids, '', LogLevel::Debug);
    }

    /**
     * The keys of the names the providers give the episodes of a series, {@see HeldEpisode::$seriesKeys}.
     *
     * @return Result<array<string, true>>
     */
    private function seriesKeys(int $titleId): Result
    {
        $rows = $this->runner->fetchAll(
            "SELECT DISTINCT name FROM metadataprovider_entries WHERE media_title_id = :title_id AND name IS NOT NULL AND name <> ''",
            [':title_id' => [$titleId, SQLITE3_INTEGER]],
            'episode names of a series',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $keys = [];
        foreach ($rows->getValue() as $row) {
            $name = EpisodeName::read(RowCast::string($row['name'] ?? null));
            if (!$name->generic && $name->key !== '') {
                $keys[$name->key] = true;
            }
        }

        return Result::successWithArray($keys, '', LogLevel::Debug);
    }

    /**
     * @param list<string> $values
     * @return list<string> those that say something, each once
     */
    private static function filled(array $values): array
    {
        return array_values(array_unique(array_filter($values, static fn(string $value): bool => trim($value) !== '')));
    }
}
