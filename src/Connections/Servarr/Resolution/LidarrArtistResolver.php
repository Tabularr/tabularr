<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Resolution;

use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Repositories\MediaManagerArtistFolderRepository;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Progress\LineChange;
use App\Core\Progress\NullWorkProgress;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * Decides which Lidarr artists each local album title might belong to.
 *
 * An artist is a hypothesis and `trackfile.path` is the verdict, and that is the contract
 * every edit here preserves. Downstream,
 * {@see \App\Connections\Servarr\Sync\LidarrSyncAdapter::syncLidarrArtists()} joins a Lidarr album
 * to a local media_title by exact normalized path equality on `trackfile.path`, so a wrongly
 * nominated artist produces no match rather than a wrong decoration. That is what makes it
 * safe for this class to return a candidate set rather than a single winner, because
 * widening nomination can only add matches or waste one API call. If that join becomes
 * fuzzy, this design's safety argument goes with it and the tiers below become a ranked
 * resolution rather than a union.
 *
 * The union exists because Lidarr's `artist.path` is a naming intent, where Organize would
 * move the files, rather than a location. Files stay where they were imported, so a library
 * organized by Picard, beets or a hand-built tree disagrees with it. The disagreement is not
 * only spelling: Picard writes a folder per credit, so one artist owns files in many folders,
 * such as `A$AP Ferg`, `FERG` and `A$AP Ferg feat. Future`, and one folder holds albums by
 * several artists. No name normalizer bridges that, and only identity or file paths can.
 * Four independent tiers are unioned:
 *
 *  - T1, the path, maps `dirname(title_path)` to `artist.path`.
 *  - T2, the MusicBrainz artist id, maps `media_titles.musicbrainz_artist_id` and the album
 *    artist ids the title's files carry in their tags to `artist.foreignArtistId`. The tags
 *    answer before the merge writes the column, which a first scan does after this pass. It
 *    resolves the bulk of the gap, and because it is per title it also handles a folder
 *    holding several artists.
 *  - The release group tier asks `GET /album?foreignAlbumId=` for a title's MusicBrainz
 *    release group id, one request per album, and takes the artist Lidarr files it under.
 *    It runs only when it costs fewer requests than T3 would.
 *  - T3, the track-file folder index, probes `GET /trackfile?artistId=` and indexes the
 *    folders the files live in. It is ground truth, covers untagged files and MusicBrainz
 *    artist duplicates where Picard and Lidarr picked different entities for the same
 *    person, and is cached in `mediamanager_artist_folders`. The artist walk sends the same
 *    request, so {@see recordWalkedArtist()} fills the cache from it and T3 probes only the
 *    artists the walk does not read. The fresh cache is read for every folder, so a folder
 *    T1 places under one artist still nominates a second artist whose files live there.
 *
 * The tiers are not ranked. Ranking T2 above T1 lets one bad tag move a title off an artist
 * that matches by path, and a union has no such failure mode.
 *
 * See docs/MEDIA_MANAGERS.md "How a Lidarr album finds its artist".
 *
 * @phpstan-import-type MediaTitleRow from MediaManagerSatelliteRepository
 * @phpstan-type ArtistBucket array{artist: array<string, mixed>, titles: list<MediaTitleRow>}
 */
class LidarrArtistResolver
{
    public function __construct(
        private readonly MediaManagerArtistFolderRepository $artistFolderRepository,
        private readonly MediaManagerSatelliteRepository        $mediaManagerSatelliteRepository,
        private readonly LidarrTrackFileClient         $lidarrTrackFileClient,
        private readonly MediaWriteTransaction         $mediaWriteTransaction,
        private readonly ResultHandler                 $resultHandler,
        private readonly LoggerInterface               $logger,
        private readonly LidarrAlbumClient             $lidarrAlbumClient,
    ) {}

    /**
     * Groups the given album titles under every Lidarr artist that might own them.
     *
     * A title may appear under more than one artist, which is the point; see the class
     * docblock. Titles no tier could place are returned separately, so the caller accounts
     * for them once rather than once per artist bucket.
     *
     * The caller walks every returned bucket and hands each walk's track files to
     * {@see recordWalkedArtist()}, so T3 skips those artists. It hands the placed titles no walk
     * reached to {@see placeUnreached()} and walks the artists it returns. It then hands the
     * unplaced titles still unanswered to {@see settleUnanswered()}, which writes the negatives
     * this pass earned.
     *
     * @param ServarrCatalog $artistMap the artists keyed by service path key, from ServarrBulkClient
     * @param list<MediaTitleRow> $titles
     * @param bool $bypassCache Force syncs ignore cached answers and re-probe, up to
     *        {@see SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_PROBE_MAX} artists. A plain pass reads
     *        the cache and probes every artist without a probe within the TTL, so the scan
     *        that finds an album places it. See docs/LIBRARY_SCAN_CONTRACT.md.
     * @param PathMapper|null $pathMapper translates local album folders into the paths Lidarr
     *        uses for them. Tier T1 compares `dirname(title_path)` against `artist.path`, and
     *        those are in different vocabularies whenever the app reaches its library by a
     *        different route than Lidarr does. With no mapper every folder falls through to
     *        the T3 probe, which is a request per artist bought to answer a question T1
     *        could have. Null is the identity mapping.
     * @return array{byArtist: array<int, ArtistBucket>, unresolvedTitleIds: list<int>, unansweredTitleIds: list<int>}
     *        `unansweredTitleIds` are the unplaced titles whose folder no probe answered, so
     *        nothing says Lidarr lacks them.
     */
    public function resolve(
        ServarrContext        $context,
        ServarrCatalog        $artistMap,
        array                 $titles,
        bool                  $bypassCache,
        ?WorkProgressListener $progress = null,
        ?PathMapper           $pathMapper = null,
    ): array {
        $progress ??= new NullWorkProgress();
        $pathMapper ??= (new PathMapper([]))->withRefusalLog($this->resultHandler, __METHOD__);
        $indexes = $this->buildIndexes($artistMap);
        $tagArtistIds = $this->mediaManagerSatelliteRepository->findTagAlbumArtistIds(
            array_map(static fn(array $titleRow): int => (int) ($titleRow['id'] ?? 0), $titles),
        );

        /** @var array<int, list<MediaTitleRow>> $candidatesByArtist */
        $candidatesByArtist = [];
        /** @var array<int, array<int, true>> $nominated title id to the artists it is a candidate under */
        $nominated = [];
        /** @var array<string, list<MediaTitleRow>> $placedByFolder */
        $placedByFolder = [];
        /** @var array<string, list<MediaTitleRow>> $unresolvedByFolder */
        $unresolvedByFolder = [];
        /** @var list<int> $unresolvedTitleIds */
        $unresolvedTitleIds = [];
        /** @var list<int> $unansweredTitleIds */
        $unansweredTitleIds = [];

        foreach ($titles as $titleRow) {
            $titlePath = Cast::toString($titleRow['title_path'] ?? '');
            if ($titlePath === '') {
                $unresolvedTitleIds[] = (int) ($titleRow['id'] ?? 0);
                continue;
            }

            $folder = PathNormalizer::normalize(dirname($titlePath));

            // T1 asks the artist index, which is keyed by Lidarr's paths, so it asks in
            // Lidarr's vocabulary. The local folder is the fallback candidate, which is what
            // an unmapped connection produces.
            $titleTagIds = $tagArtistIds[(int) ($titleRow['id'] ?? 0)] ?? [];
            $artistIds = [];
            foreach ($pathMapper->toRemoteCandidates($folder) as $remoteFolder) {
                $artistIds = $this->nominate($indexes, PathNormalizer::servicePathKey($remoteFolder), $titleRow, $titleTagIds);
                if ($artistIds !== []) {
                    break;
                }
            }

            if ($artistIds === []) {
                $unresolvedByFolder[$folder][] = $titleRow;
                continue;
            }
            $placedByFolder[$folder][] = $titleRow;
            foreach ($artistIds as $artistId) {
                self::addCandidate($candidatesByArtist, $nominated, $artistId, $titleRow);
            }
        }

        // The other tiers run only when T1 and T2 left something unplaced, so the steady
        // state costs nothing.
        if ($unresolvedByFolder !== []) {
            $folderAnswers = $this->placeUnresolvedFolders(
                $context,
                $indexes['byId'],
                $unresolvedByFolder,
                array_keys($candidatesByArtist),
                $bypassCache,
                $progress,
                $pathMapper,
            );
            $resolvedFolders = $folderAnswers['resolved'];

            foreach ($unresolvedByFolder as $folder => $folderTitles) {
                foreach ($folderTitles as $titleRow) {
                    $titleId = (int) ($titleRow['id'] ?? 0);
                    $artistIds = array_values(array_unique([
                        ...($resolvedFolders[$folder] ?? []),
                        ...($folderAnswers['byTitle'][$titleId] ?? []),
                    ]));
                    if ($artistIds === []) {
                        $unresolvedTitleIds[] = $titleId;
                        if (!isset($folderAnswers['ownedByNoArtist'][$folder])) {
                            $unansweredTitleIds[] = $titleId;
                        }
                        continue;
                    }
                    foreach ($artistIds as $artistId) {
                        self::addCandidate($candidatesByArtist, $nominated, $artistId, $titleRow);
                    }
                }
            }
        } else {
            $this->logger->debug('All titles placed by path/MBID — no track-file probe needed.', LogCategory::forClass(self::class));
        }

        // A folder T1 or T2 placed may hold another artist's files too, such as a band and a
        // person of one name. The cache is read after the probe, so this pass's probe counts.
        $this->addCachedOwners($context, $placedByFolder, $candidatesByArtist, $nominated);

        /** @var array<int, ArtistBucket> $byArtist */
        $byArtist = [];
        foreach ($candidatesByArtist as $artistId => $artistTitles) {
            $artist = $indexes['byId'][$artistId] ?? null;
            if ($artist === null) {
                // A cached folder row naming an artist the bulk map no longer carries,
                // removed from Lidarr since the probe. Its titles are unplaced rather than
                // lost, and the stale row answers nothing about them.
                foreach ($artistTitles as $titleRow) {
                    $unresolvedTitleIds[] = $titleRow['id'];
                    $unansweredTitleIds[] = $titleRow['id'];
                }
                continue;
            }
            $byArtist[$artistId] = ['artist' => $artist, 'titles' => $artistTitles];
        }

        $this->logger->verbose(sprintf(
            '%s → %s, %d unplaced.',
            CountFormatter::withNoun(count($titles), 'title', 'titles'),
            CountFormatter::withNoun(count($byArtist), 'artist bucket', 'artist buckets'),
            count($unresolvedTitleIds),
        ), LogCategory::forClass(self::class));

        // A title another candidate artist placed is not unanswered.
        $unresolved = array_values(array_unique($unresolvedTitleIds));
        $placed = [];
        foreach ($byArtist as $bucket) {
            foreach ($bucket['titles'] as $titleRow) {
                $placed[(int) ($titleRow['id'] ?? 0)] = true;
            }
        }

        return [
            'byArtist'           => $byArtist,
            'unresolvedTitleIds' => $unresolved,
            'unansweredTitleIds' => array_values(array_filter(
                array_unique($unansweredTitleIds),
                static fn(int $titleId): bool => !isset($placed[$titleId]),
            )),
        ];
    }

    /**
     * Records the folders one walked artist's track files live in, as a probe of that artist
     * would. The walk and the probe send the same request, so this answer costs nothing, and
     * an artist the walk read is fresh for T3 and for {@see settleUnanswered()}.
     *
     * @param array<int|string, mixed> $trackFiles The walk's `GET /trackfile?artistId=` response.
     */
    public function recordWalkedArtist(ServarrContext $context, int $artistId, array $trackFiles, ?PathMapper $pathMapper = null): void
    {
        $connectionId = $context->getDbId();
        if ($connectionId === null || $connectionId < 1 || $artistId < 1) {
            return;
        }

        $folders = $this->foldersOf($trackFiles, $pathMapper ?? (new PathMapper([]))->withRefusalLog($this->resultHandler, __METHOD__));
        if ($folders !== []) {
            $this->recordFolders($connectionId, $artistId, $folders, DbClock::now());
        }
    }

    /**
     * Answers the unplaced titles the walk can answer for, once every bucket has been walked.
     *
     * A title is answered when every artist with a fresh row for its folder was walked this
     * pass, because none of those artists' track files reached it. A folder no artist holds a
     * fresh row for gets a negative row, and its titles are answered, only when every artist
     * with files holds a probe within the TTL or was walked this pass. A negative written
     * before that marks a folder unknown to Lidarr while its owner was never asked.
     *
     * @param list<MediaTitleRow> $titles The unanswered titles the walk did not write.
     * @param array<int, true> $walkedArtistIds Artists whose track files the walk read without a failure.
     * @return list<int> The ids of the titles this answered.
     */
    public function settleUnanswered(ServarrContext $context, ServarrCatalog $artistMap, array $titles, array $walkedArtistIds): array
    {
        $connectionId = $context->getDbId();
        if ($connectionId === null || $connectionId < 1 || $titles === []) {
            return [];
        }

        /** @var array<string, list<int>> $titleIdsByFolder */
        $titleIdsByFolder = [];
        foreach ($titles as $titleRow) {
            $titlePath = Cast::toString($titleRow['title_path'] ?? '');
            if ($titlePath !== '') {
                $titleIdsByFolder[PathNormalizer::normalize(dirname($titlePath))][] = (int) ($titleRow['id'] ?? 0);
            }
        }
        if ($titleIdsByFolder === []) {
            return [];
        }

        $freshSince = $this->freshSince();
        $cached = $this->artistFolderRepository->findByFolders($connectionId, array_keys($titleIdsByFolder), $freshSince);

        $answered = [];
        $ownerless = [];
        // A cached row outlives the artist it names for as long as the TTL, and an artist Lidarr no
        // longer lists owns no folder.
        $listed = $cached === [] ? [] : $this->buildIndexes($artistMap)['byId'];
        foreach ($titleIdsByFolder as $folder => $titleIds) {
            $owners = array_values(array_filter(
                $cached[$folder] ?? [],
                static fn(int $artistId): bool => $artistId > MediaManagerArtistFolderRepository::NO_ARTIST && isset($listed[$artistId]),
            ));
            if ($owners === []) {
                $ownerless[] = $folder;
                continue;
            }
            $unwalked = array_filter($owners, static fn(int $artistId): bool => !isset($walkedArtistIds[$artistId]));
            if ($unwalked === []) {
                array_push($answered, ...$titleIds);
            }
        }

        if ($ownerless !== [] && $this->everyArtistAnswered($connectionId, $artistMap, $walkedArtistIds, $freshSince)) {
            $now = DbClock::now();
            $written = $this->mediaWriteTransaction->run(function () use ($connectionId, $ownerless, $now): bool {
                $result = $this->artistFolderRepository->recordNoArtist($connectionId, $ownerless, $now);
                $this->resultHandler->log($result, __METHOD__);
                return !$result->isFailure();
            });
            if ($written === true) {
                foreach ($ownerless as $folder) {
                    array_push($answered, ...$titleIdsByFolder[$folder]);
                }
            }
            $this->logger->debug(sprintf(
                'Recorded %s as unknown to Lidarr.',
                CountFormatter::withNoun(count($ownerless), 'folder', 'folders'),
            ), LogCategory::forClass(self::class));

            $pruneResult = $this->artistFolderRepository->pruneOlderThan($connectionId, $this->pruneCutoff());
            $this->resultHandler->log($pruneResult, __METHOD__);
        } elseif ($ownerless !== []) {
            $this->logger->verbose(sprintf(
                '%s still unplaced, and an artist with files has not answered within the TTL, '
                . 'so no folder is recorded as unknown to Lidarr. The next scan asks again.',
                CountFormatter::withNoun(count($ownerless), 'folder', 'folders'),
            ), LogCategory::forClass(self::class));
        }

        return array_values(array_unique($answered));
    }

    /**
     * Sorts the held albums of a pass whose artist Lidarr no longer lists, as after a person deleted
     * the artist there, into those the connection lets go and those it keeps.
     *
     * Such an album is let go once two full syncs in a row find neither it nor its artist, so a list
     * that left the artist out once empties no artist. A full sync that did not read an album, as
     * wave 1 of a parallel Scan & Update does not read an album with new files, keeps its mark, so
     * the next full sync that reads it goes on with its count. A sync is full when `$isCovered` answers true
     * for every album the connection holds. Any other, a null `$isCovered` included, counts for
     * nothing and keeps the album, and so does a sync that cannot ask Lidarr for the album itself.
     * An artist is there when Lidarr lists it by the ID the album was held under or by its
     * MusicBrainz ID, because a Lidarr whose database was built again gives every artist a new ID.
     *
     * Wave 2 of a parallel Scan & Update reads the albums wave 1 held back, and after a full wave 1
     * it counts as a full sync for them. `$countedTitleIds` names them, because wave 2 can also read
     * an album wave 1 read, whose files changed during the scan, and one Scan & Update counts no
     * album twice. Such an album is kept with the mark it has.
     *
     * Where the list holds the artist of no held album at all, every album is in the first group and
     * none is counted, because the caller keeps the titles of a connection whose answer lists none of
     * them and says so.
     *
     * @param \Closure(): ServarrCatalog $listedArtists Lidarr's artist list, asked for only when an album the connection holds was not found.
     * @param list<int> $askedTitleIds The album titles the full walk looked for.
     * @param array<int, true> $syncedTitleIds The titles the pass found.
     * @param (\Closure(int, string): bool)|null $isCovered Whether the pass asked about this held title at this folder.
     * @param list<int>|null $countedTitleIds The albums the sync counts, or null for every one it asked about.
     * @return array{letGo?: list<int>, kept?: list<int>, full?: bool} Each group that holds an album,
     *         and whether the sync counted as a full one.
     */
    public function settleAlbumsOfDeletedArtists(ServarrContext $context, \Closure $listedArtists, array $askedTitleIds, array $syncedTitleIds, ?\Closure $isCovered, ?array $countedTitleIds = null): array
    {
        $connectionId = $context->getDbId() ?? 0;
        if ($connectionId < 1) {
            return [];
        }
        $held = $this->mediaManagerSatelliteRepository->findHeldAlbums($connectionId);
        $missing = array_values(array_filter($askedTitleIds, static fn(int $titleId): bool => isset($held[$titleId]) && !isset($syncedTitleIds[$titleId])));
        $gone = $missing === [] ? [] : self::withoutListedArtist($missing, $held, $listedArtists());
        if ($isCovered === null || !array_all($held, static fn(array $album, int $titleId): bool => $isCovered($titleId, $album['title_path']))) {
            return $gone === [] ? [] : ['kept' => $gone];
        }
        if (count($gone) > 1 && count($gone) === count($held)) {
            return ['letGo' => $gone];
        }

        $counted = $countedTitleIds === null ? $gone : array_values(array_intersect($gone, $countedTitleIds));
        $releaseGroups = array_values(array_filter(array_map(static fn(int $titleId): string => $held[$titleId]['release_group'], $counted), static fn(string $id): bool => $id !== ''));
        $listed = $this->lidarrAlbumClient->getAlbumsByReleaseGroupIds($context, $releaseGroups);
        if (array_diff($releaseGroups, array_map(strval(...), array_keys($listed))) !== []) {
            return ['kept' => $gone];
        }
        $marked = array_fill_keys($this->artistFolderRepository->albumsWithoutArtist($connectionId), true);
        $letGo = [];
        $awaiting = [];
        foreach ($counted as $titleId) {
            $folder = PathNormalizer::normalize($held[$titleId]['title_path']);
            if (($listed[$held[$titleId]['release_group']] ?? null) !== []) {
                continue;
            }
            if (isset($marked[$folder])) {
                $letGo[] = $titleId;
            } else {
                $awaiting[] = $folder;
            }
        }
        // An album this pass did not count, as one wave 1 of a parallel scan held back for wave 2,
        // keeps its mark, so its count goes on at the next full sync that reads it.
        $asked = array_fill_keys($countedTitleIds === null ? $askedTitleIds : array_intersect($askedTitleIds, $countedTitleIds), true);
        foreach ($held as $titleId => $album) {
            $folder = PathNormalizer::normalize($album['title_path']);
            if (!isset($asked[$titleId]) && isset($marked[$folder])) {
                $awaiting[] = $folder;
            }
        }
        if ($marked !== [] || $awaiting !== []) {
            $this->markAlbums($connectionId, array_values(array_unique($awaiting)));
        }
        if ($gone !== []) {
            $this->logger->verbose(sprintf(
                'Lidarr no longer lists the artist of %s: %s let go, and %s kept until the next full sync.',
                CountFormatter::withNoun(count($gone), 'held album', 'held albums'),
                CountFormatter::format(count($letGo)),
                CountFormatter::format(count($gone) - count($letGo)),
            ), LogCategory::forClass(self::class));
        }

        return ['letGo' => $letGo, 'kept' => array_values(array_diff($gone, $letGo)), 'full' => true];
    }

    /**
     * Starts the count of {@see settleAlbumsOfDeletedArtists()} again for each album a pass of any
     * kind found, because its artist is back.
     *
     * @param array<int, true> $syncedTitleIds The titles the pass found.
     */
    public function restartCountOfFoundAlbums(ServarrContext $context, array $syncedTitleIds): void
    {
        $connectionId = $context->getDbId() ?? 0;
        $marked = $connectionId < 1 || $syncedTitleIds === [] ? [] : $this->artistFolderRepository->albumsWithoutArtist($connectionId);
        if ($marked === []) {
            return;
        }
        $found = [];
        foreach (array_intersect_key($this->mediaManagerSatelliteRepository->findHeldAlbums($connectionId), $syncedTitleIds) as $album) {
            $found[] = PathNormalizer::normalize($album['title_path']);
        }
        $awaiting = array_values(array_diff($marked, $found));
        if ($awaiting !== $marked) {
            $this->markAlbums($connectionId, $awaiting);
        }
    }

    /** @param list<string> $albumFolders */
    private function markAlbums(int $connectionId, array $albumFolders): void
    {
        $now = DbClock::now();
        $this->mediaWriteTransaction->run(
            fn(): bool => !$this->artistFolderRepository->markAlbumsWithoutArtist($connectionId, $albumFolders, $now)->log($this->resultHandler, __METHOD__)->isFailure(),
        );
    }

    /**
     * The titles whose artist Lidarr lists neither by the ID they were held under nor by its
     * MusicBrainz ID.
     *
     * @param list<int> $titleIds
     * @param array<int, array{title_path: string, artist_id: int, artist_mbid: string, release_group: string}> $held
     * @return list<int>
     */
    private static function withoutListedArtist(array $titleIds, array $held, ServarrCatalog $artistMap): array
    {
        $ids = [];
        $mbids = [];
        foreach ($artistMap->items() as $artist) {
            $ids[Cast::toInt($artist['id'] ?? 0)] = true;
            $mbids[strtolower(trim(Cast::toString($artist['foreignArtistId'] ?? '')))] = true;
        }

        return array_values(array_filter(
            $titleIds,
            static fn(int $titleId): bool => !isset($ids[$held[$titleId]['artist_id']])
                && ($held[$titleId]['artist_mbid'] === '' || !isset($mbids[$held[$titleId]['artist_mbid']])),
        ));
    }

    /**
     * Groups the placed titles no walk reached under the artists not yet walked that may own
     * them, for a second walk.
     *
     * A fresh cache row names each artist with files in a title's folder. While some artist
     * with files holds no fresh probe and was not walked, the cache may miss an owner, so the
     * release group tier and the T3 probe run for these folders first. An album no walk reached
     * is answered only once {@see answersEveryFolder()} holds.
     *
     * @param list<MediaTitleRow> $titles
     * @param array<int, true> $walkedArtistIds Artists whose track files the walk read without a failure.
     * @return array<int, ArtistBucket>
     */
    public function placeUnreached(
        ServarrContext        $context,
        ServarrCatalog        $artistMap,
        array                 $titles,
        array                 $walkedArtistIds,
        ?WorkProgressListener $progress = null,
        ?PathMapper           $pathMapper = null,
    ): array {
        $connectionId = $context->getDbId();
        if ($connectionId === null || $connectionId < 1 || $titles === []) {
            return [];
        }

        /** @var array<string, list<MediaTitleRow>> $byFolder */
        $byFolder = [];
        foreach ($titles as $titleRow) {
            $titlePath = Cast::toString($titleRow['title_path'] ?? '');
            if ($titlePath !== '') {
                $byFolder[PathNormalizer::normalize(dirname($titlePath))][] = $titleRow;
            }
        }
        if ($byFolder === []) {
            return [];
        }

        $artistsById = $this->buildIndexes($artistMap)['byId'];
        $freshSince = $this->freshSince();
        $owners = [];
        foreach ($this->artistFolderRepository->findByFolders($connectionId, array_map(strval(...), array_keys($byFolder)), $freshSince) as $folder => $artistIds) {
            $owners[$folder] = $artistIds;
        }
        $byTitle = [];
        if (!$this->everyArtistAnswered($connectionId, $artistMap, $walkedArtistIds, $freshSince)) {
            $found = $this->discover(
                $context,
                $connectionId,
                $artistsById,
                $byFolder,
                $walkedArtistIds,
                false,
                $progress ?? new NullWorkProgress(),
                $pathMapper ?? (new PathMapper([]))->withRefusalLog($this->resultHandler, __METHOD__),
            );
            foreach ($found['resolved'] as $folder => $artistIds) {
                $owners[$folder] = [...($owners[$folder] ?? []), ...$artistIds];
            }
            $byTitle = $found['byTitle'];
        }

        /** @var array<int, list<MediaTitleRow>> $candidatesByArtist */
        $candidatesByArtist = [];
        /** @var array<int, array<int, true>> $nominated */
        $nominated = [];
        foreach ($byFolder as $folder => $folderTitles) {
            foreach ($folderTitles as $titleRow) {
                $artistIds = [...($owners[$folder] ?? []), ...($byTitle[(int) ($titleRow['id'] ?? 0)] ?? [])];
                foreach ($artistIds as $artistId) {
                    if ($artistId > MediaManagerArtistFolderRepository::NO_ARTIST && !isset($walkedArtistIds[$artistId]) && isset($artistsById[$artistId])) {
                        self::addCandidate($candidatesByArtist, $nominated, $artistId, $titleRow);
                    }
                }
            }
        }

        /** @var array<int, ArtistBucket> $byArtist */
        $byArtist = [];
        foreach ($candidatesByArtist as $artistId => $artistTitles) {
            $byArtist[$artistId] = ['artist' => $artistsById[$artistId], 'titles' => $artistTitles];
        }
        $this->logger->verbose(sprintf(
            '%s no walk reached → %s to walk.',
            CountFormatter::withNoun(count($titles), 'placed title', 'placed titles'),
            CountFormatter::withNoun(count($byArtist), 'more artist', 'more artists'),
        ), LogCategory::forClass(self::class));

        return $byArtist;
    }

    /**
     * Whether every Lidarr artist with files was walked this pass or holds a probe within the
     * TTL, so the fresh cache names every artist with files in any folder. Only then does an
     * album no walk reached mean Lidarr has no such album.
     *
     * @param array<int, true> $walkedArtistIds
     */
    public function answersEveryFolder(ServarrContext $context, ServarrCatalog $artistMap, array $walkedArtistIds): bool
    {
        $connectionId = $context->getDbId();
        if ($connectionId === null || $connectionId < 1) {
            return false;
        }

        return $this->everyArtistAnswered($connectionId, $artistMap, $walkedArtistIds, $this->freshSince());
    }

    // Private.

    /**
     * One pass over the bulk map yields all three lookups the resolver needs. The `byId`
     * index exists because the caller consumes buckets keyed by artist id and still needs the
     * raw artist item to map album data and size its track fetch.
     *
     * @return array{byPath: array<string, int>, byMbid: array<string, int>, byId: array<int, array<string, mixed>>}
     */
    private function buildIndexes(ServarrCatalog $artistMap): array
    {
        /** @var array<string, int> $byPath */
        $byPath = [];
        /** @var array<string, int> $byMbid */
        $byMbid = [];
        /** @var array<int, array<string, mixed>> $byId */
        $byId = [];

        foreach ($artistMap->items() as $pathKey => $artist) {
            $artistId = Cast::toInt($artist['id'] ?? 0);
            if ($artistId < 1) {
                continue;
            }
            $byPath[$pathKey] = $artistId;
            $byId[$artistId] = $artist;

            $mbid = strtolower(trim(Cast::toString($artist['foreignArtistId'] ?? '')));
            if ($mbid !== '') {
                // The first writer wins. Two artists sharing a foreign id is a Lidarr-side
                // anomaly, and picking either is harmless, because the path join decides.
                $byMbid[$mbid] ??= $artistId;
            }
        }

        return ['byPath' => $byPath, 'byMbid' => $byMbid, 'byId' => $byId];
    }

    /**
     * The union of T1 and T2 for one title.
     *
     * @param array{byPath: array<string, int>, byMbid: array<string, int>, byId: array<int, array<string, mixed>>} $indexes
     * @param MediaTitleRow $titleRow
     * @param list<string> $tagArtistIds The album artist id values the title's files carry.
     * @return list<int>
     */
    private function nominate(array $indexes, string $folder, array $titleRow, array $tagArtistIds): array
    {
        $artistIds = [];

        $byPath = $indexes['byPath'][$folder] ?? 0;
        if ($byPath > 0) {
            $artistIds[$byPath] = true;
        }

        foreach ([Cast::toString($titleRow['musicbrainz_artist_id'] ?? ''), ...$tagArtistIds] as $value) {
            foreach (self::musicBrainzIds($value) as $mbid) {
                $byMbid = $indexes['byMbid'][$mbid] ?? 0;
                if ($byMbid > 0) {
                    $artistIds[$byMbid] = true;
                }
            }
        }

        return array_map(intval(...), array_keys($artistIds));
    }

    /**
     * The MusicBrainz ids one tag value holds, lowercased. Picard joins several with ` / `,
     * and other taggers with `;`.
     *
     * @return list<string>
     */
    private static function musicBrainzIds(string $value): array
    {
        $ids = [];
        foreach (preg_split('#[/;]#', $value) ?: [] as $part) {
            $id = strtolower(trim($part));
            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Adds a title to an artist's candidates once.
     *
     * @param array<int, list<MediaTitleRow>> $candidatesByArtist
     * @param array<int, array<int, true>> $nominated
     * @param MediaTitleRow $titleRow
     */
    private static function addCandidate(array &$candidatesByArtist, array &$nominated, int $artistId, array $titleRow): void
    {
        $titleId = (int) ($titleRow['id'] ?? 0);
        if (isset($nominated[$titleId][$artistId])) {
            return;
        }
        $nominated[$titleId][$artistId] = true;
        $candidatesByArtist[$artistId][] = $titleRow;
    }

    /**
     * Nominates each placed title under every artist the fresh cache records files for in its
     * folder.
     *
     * @param array<string, list<MediaTitleRow>> $placedByFolder
     * @param array<int, list<MediaTitleRow>> $candidatesByArtist
     * @param array<int, array<int, true>> $nominated
     */
    private function addCachedOwners(ServarrContext $context, array $placedByFolder, array &$candidatesByArtist, array &$nominated): void
    {
        $connectionId = $context->getDbId();
        if ($connectionId === null || $connectionId < 1 || $placedByFolder === []) {
            return;
        }

        $cached = $this->artistFolderRepository->findByFolders(
            $connectionId,
            array_map(strval(...), array_keys($placedByFolder)),
            $this->freshSince(),
        );
        $added = 0;
        foreach ($placedByFolder as $folder => $folderTitles) {
            foreach ($cached[$folder] ?? [] as $artistId) {
                if ($artistId <= MediaManagerArtistFolderRepository::NO_ARTIST) {
                    continue;
                }
                foreach ($folderTitles as $titleRow) {
                    if (!isset($nominated[(int) ($titleRow['id'] ?? 0)][$artistId])) {
                        $added++;
                    }
                    self::addCandidate($candidatesByArtist, $nominated, $artistId, $titleRow);
                }
            }
        }
        if ($added > 0) {
            $this->logger->verbose(sprintf(
                'The artist folder cache added %s to placed titles.',
                CountFormatter::withNoun($added, 'artist candidate', 'artist candidates'),
            ), LogCategory::forClass(self::class));
        }
    }

    /**
     * Places the folders T1 and T2 left, from the cache, the release group tier and T3.
     *
     * `ownedByNoArtist` holds the folders a fresh negative in the cache answers. `byTitle`
     * holds the artists the release group tier found per title. No negative is written here,
     * because the artists the caller walks have not been read yet; {@see settleUnanswered()}
     * writes them.
     *
     * @param array<int, array<string, mixed>> $artistsById
     * @param array<string, list<MediaTitleRow>> $unresolvedByFolder
     * @param list<int> $nominatedArtistIds Artists T1 and T2 nominated, which the caller walks.
     * @return array{resolved: array<string, list<int>>, ownedByNoArtist: array<string, true>, byTitle: array<int, list<int>>}
     *         `resolved` maps a folder to its artist ids and never holds the negative sentinel.
     */
    private function placeUnresolvedFolders(
        ServarrContext       $context,
        array                $artistsById,
        array                $unresolvedByFolder,
        array                $nominatedArtistIds,
        bool                 $bypassCache,
        WorkProgressListener $progress,
        PathMapper           $pathMapper,
    ): array {
        $connectionId = $context->getDbId();
        if ($connectionId === null || $connectionId < 1) {
            return ['resolved' => [], 'ownedByNoArtist' => [], 'byTitle' => []];
        }

        $freshSince = $this->freshSince();
        $folders = array_map(strval(...), array_keys($unresolvedByFolder));

        /** @var array<string, list<int>> $resolved */
        $resolved = [];
        /** @var array<string, true> $ownedByNoArtist */
        $ownedByNoArtist = [];
        $stillUnknown = $folders;

        if (!$bypassCache) {
            $cached = $this->artistFolderRepository->findByFolders($connectionId, $folders, $freshSince);
            $stillUnknown = [];
            foreach ($folders as $folder) {
                if (!isset($cached[$folder])) {
                    $stillUnknown[] = $folder;
                    continue;
                }
                // A lone sentinel is a fresh probe that found nothing, which is an answer
                // rather than a miss.
                $positive = array_values(array_filter(
                    $cached[$folder],
                    static fn(int $artistId): bool => $artistId > MediaManagerArtistFolderRepository::NO_ARTIST,
                ));
                if ($positive !== []) {
                    $resolved[$folder] = $positive;
                } else {
                    $ownedByNoArtist[$folder] = true;
                }
            }

            if ($stillUnknown === []) {
                $this->logger->debug(sprintf(
                    'All %s answered from cache.',
                    CountFormatter::withNoun(count($folders), 'unplaced folder', 'unplaced folders'),
                ), LogCategory::forClass(self::class));
                return ['resolved' => $resolved, 'ownedByNoArtist' => $ownedByNoArtist, 'byTitle' => []];
            }
        }

        // The caller walks every artist that holds a candidate, and the walk reads the same
        // track files a probe would and records them, so probing one of them is a duplicate.
        /** @var array<int, true> $walked */
        $walked = array_fill_keys($nominatedArtistIds, true);
        foreach ($resolved as $artistIds) {
            foreach ($artistIds as $artistId) {
                $walked[$artistId] = true;
            }
        }

        $found = $this->discover(
            $context,
            $connectionId,
            $artistsById,
            array_intersect_key($unresolvedByFolder, array_flip($stillUnknown)),
            $walked,
            $bypassCache,
            $progress,
            $pathMapper,
        );
        foreach ($found['resolved'] as $folder => $artistIds) {
            $resolved[$folder] = array_values(array_unique([...($resolved[$folder] ?? []), ...$artistIds]));
        }

        return ['resolved' => $resolved, 'ownedByNoArtist' => $ownedByNoArtist, 'byTitle' => $found['byTitle']];
    }

    /**
     * Finds the artists whose files live in the given folders, through the release group tier
     * and then the T3 probe of every artist with files the caller does not walk.
     *
     * @param array<int, array<string, mixed>> $artistsById
     * @param array<string, list<MediaTitleRow>> $byFolder
     * @param array<int, true> $walked Artists the caller walks, which are never probed.
     * @return array{resolved: array<string, list<int>>, byTitle: array<int, list<int>>}
     */
    private function discover(
        ServarrContext       $context,
        int                  $connectionId,
        array                $artistsById,
        array                $byFolder,
        array                $walked,
        bool                 $bypassCache,
        WorkProgressListener $progress,
        PathMapper           $pathMapper,
    ): array {
        $freshSince = $this->freshSince();
        $stillUnknown = array_map(strval(...), array_keys($byFolder));
        /** @var array<string, list<int>> $resolved */
        $resolved = [];

        $recentlyProbed = $this->artistFolderRepository->findProbedArtistIds($connectionId, $freshSince);
        $candidates = $this->candidateArtists($artistsById, $recentlyProbed, $bypassCache, $pathMapper, $walked);
        $cap = $bypassCache ? SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_PROBE_MAX : null;
        $probeCount = $cap === null ? count($candidates) : min($cap, count($candidates));

        /** @var list<MediaTitleRow> $unknownTitles */
        $unknownTitles = [];
        foreach ($byFolder as $folderTitles) {
            array_push($unknownTitles, ...$folderTitles);
        }
        $unresolvedByFolder = $byFolder;
        $byTitle = $this->placeByReleaseGroup($context, $artistsById, $unknownTitles, $probeCount);
        if ($byTitle !== []) {
            foreach ($byTitle as $artistIds) {
                foreach ($artistIds as $artistId) {
                    $walked[$artistId] = true;
                }
            }
            // A folder every title of which the lookup placed needs no probe.
            $stillUnknown = array_values(array_filter(
                $stillUnknown,
                static function (string $folder) use ($unresolvedByFolder, $byTitle): bool {
                    foreach ($unresolvedByFolder[$folder] as $titleRow) {
                        if (!isset($byTitle[(int) ($titleRow['id'] ?? 0)])) {
                            return true;
                        }
                    }
                    return false;
                },
            ));
            $candidates = array_values(array_filter(
                $candidates,
                static fn(int $artistId): bool => !isset($walked[$artistId]),
            ));
        }

        if ($stillUnknown === [] || $candidates === []) {
            return ['resolved' => $resolved, 'byTitle' => $byTitle];
        }

        if (!$bypassCache) {
            $this->logger->verbose(sprintf(
                'Probing %s without a probe within the TTL for %s.',
                CountFormatter::withNoun(count($candidates), 'Lidarr artist', 'Lidarr artists'),
                CountFormatter::withNoun(count($stillUnknown), 'folder', 'folders'),
            ), LogCategory::forClass(self::class));
        }

        $probed = $this->probeArtists(
            $context,
            $connectionId,
            $candidates,
            $cap,
            count($recentlyProbed),
            $bypassCache,
            $progress,
            $pathMapper,
        );

        $unknown = array_fill_keys($stillUnknown, true);
        foreach ($probed['folderToArtists'] as $folder => $artistIds) {
            if (!isset($unknown[$folder])) {
                continue;
            }
            $resolved[$folder] = array_values(array_unique([...($resolved[$folder] ?? []), ...$artistIds]));
        }

        // A force pass that did not reach every artist keeps, for each folder it left
        // unexplained, the answer an earlier probe cached within the TTL.
        if ($bypassCache && !$probed['reachedAll']) {
            $unreached = array_values(array_filter(
                $stillUnknown,
                static fn(string $folder): bool => !isset($resolved[$folder]),
            ));
            $cached = $unreached === []
                ? []
                : $this->artistFolderRepository->findByFolders($connectionId, $unreached, $freshSince);
            foreach ($cached as $folder => $artistIds) {
                $positive = array_values(array_filter(
                    $artistIds,
                    static fn(int $artistId): bool => $artistId > MediaManagerArtistFolderRepository::NO_ARTIST,
                ));
                if ($positive !== []) {
                    $resolved[$folder] = $positive;
                }
            }
            $this->logger->verbose(sprintf(
                NameMark::fromStars('Probe cap (%d) reached with candidates left; the next *Scan & Update* resumes where this one stopped.'),
                SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_PROBE_MAX,
            ), LogCategory::forClass(self::class));
        }

        return ['resolved' => $resolved, 'byTitle' => $byTitle];
    }

    /**
     * The release group tier: the artists Lidarr files each title's release group under.
     *
     * It runs only when every title carries a release group id and the lookups cost no more
     * requests than the probe would send. A title without an id leaves T3 to run anyway,
     * and T3 places what the lookups would. An empty answer nominates nothing, because the
     * files may sit under another release group, so T3 still asks about that title's folder.
     *
     * @param array<int, array<string, mixed>> $artistsById
     * @param list<MediaTitleRow> $titles
     * @return array<int, list<int>> title id to artist ids
     */
    private function placeByReleaseGroup(ServarrContext $context, array $artistsById, array $titles, int $probeCount): array
    {
        if ($titles === [] || $probeCount < 1) {
            return [];
        }

        /** @var array<int, string> $releaseGroupByTitle */
        $releaseGroupByTitle = [];
        foreach ($titles as $titleRow) {
            $releaseGroupId = strtolower(trim(Cast::toString($titleRow['musicbrainz_release_group_id'] ?? '')));
            if ($releaseGroupId === '') {
                return [];
            }
            $releaseGroupByTitle[(int) ($titleRow['id'] ?? 0)] = $releaseGroupId;
        }
        $releaseGroupIds = array_values(array_unique($releaseGroupByTitle));
        if (count($releaseGroupIds) > $probeCount) {
            return [];
        }

        $albumsByReleaseGroup = $this->lidarrAlbumClient->getAlbumsByReleaseGroupIds($context, $releaseGroupIds);

        /** @var array<int, list<int>> $byTitle */
        $byTitle = [];
        foreach ($releaseGroupByTitle as $titleId => $releaseGroupId) {
            $artistIds = [];
            foreach ($albumsByReleaseGroup[$releaseGroupId] ?? [] as $album) {
                $artistId = Cast::toInt($album['artistId'] ?? 0);
                if ($artistId > 0 && isset($artistsById[$artistId])) {
                    $artistIds[$artistId] = true;
                }
            }
            if ($artistIds !== []) {
                $byTitle[$titleId] = array_map(intval(...), array_keys($artistIds));
            }
        }

        $this->logger->verbose(sprintf(
            'Looked up %s in Lidarr, which placed %s of %s.',
            CountFormatter::withNoun(count($releaseGroupIds), 'release group', 'release groups'),
            CountFormatter::format(count($byTitle)),
            CountFormatter::withNoun(count($releaseGroupByTitle), 'unplaced title', 'unplaced titles'),
        ), LogCategory::forClass(self::class));

        return $byTitle;
    }

    /**
     * Whether every Lidarr artist with files holds a probe within the TTL or was walked this
     * pass, which is when the cache's silence about a folder is an answer.
     *
     * @param array<int, true> $walkedArtistIds
     */
    private function everyArtistAnswered(int $connectionId, ServarrCatalog $artistMap, array $walkedArtistIds, string $freshSince): bool
    {
        $recentlyProbed = $this->artistFolderRepository->findProbedArtistIds($connectionId, $freshSince);
        foreach ($artistMap->items() as $artist) {
            $artistId = Cast::toInt($artist['id'] ?? 0);
            if ($artistId < 1 || isset($recentlyProbed[$artistId]) || isset($walkedArtistIds[$artistId])) {
                continue;
            }
            $statistics = is_array($artist['statistics'] ?? null) ? $artist['statistics'] : [];
            if (Cast::toInt($statistics['trackFileCount'] ?? 0) >= 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * The artists a probe asks, in the order it asks them.
     *
     * Candidates are banded. Artists whose `path` matches no local album folder come first,
     * because that is where the answer usually is, and everyone else follows. Band 2 is
     * required, because a path-matched artist can own unplaced folders: artist 369 matches
     * `/Music/A$AP Ferg` and also owns `/Music/FERG` and seven `feat.` folders, and skipping
     * it writes those folders a wrong permanent negative.
     *
     * An artist probed within the TTL is skipped, or, on a force pass, queued after every
     * artist that was not. A force pass that hits the cap therefore reaches the next
     * candidates on its next run rather than probing the same first ones again. An artist the
     * caller walks is never a candidate, because the walk records its folders.
     *
     * @param array<int, array<string, mixed>> $artistsById
     * @param array<int, true> $recentlyProbed
     * @param array<int, true> $walked
     * @return list<int>
     */
    private function candidateArtists(array $artistsById, array $recentlyProbed, bool $bypassCache, PathMapper $pathMapper, array $walked): array
    {
        $alreadyProbed = $bypassCache ? [] : $recentlyProbed;
        $localFolders = $this->mediaManagerSatelliteRepository->findMusicArtistFolders();

        /** @var list<int> $band1 */
        $band1 = [];
        /** @var list<int> $band2 */
        $band2 = [];
        foreach ($artistsById as $artistId => $artist) {
            if (isset($alreadyProbed[$artistId]) || isset($walked[$artistId])) {
                continue;
            }
            $statistics = is_array($artist['statistics'] ?? null) ? $artist['statistics'] : [];
            if (Cast::toInt($statistics['trackFileCount'] ?? 0) < 1) {
                // No files on disk, so there is nothing it could own and a probe returns [].
                continue;
            }
            $artistPath = Cast::toString($artist['path'] ?? '');
            $matchesALocalFolder = false;
            foreach ($pathMapper->toLocalCandidates($artistPath) as $candidate) {
                $candidate = PathNormalizer::normalize($candidate);
                if ($candidate !== '' && isset($localFolders[$candidate])) {
                    $matchesALocalFolder = true;
                    break;
                }
            }
            if ($artistPath === '' || !$matchesALocalFolder) {
                $band1[] = $artistId;
                continue;
            }
            $band2[] = $artistId;
        }

        $candidates = [...$band1, ...$band2];
        if ($bypassCache) {
            $notRecent = static fn(int $artistId): bool => !isset($recentlyProbed[$artistId]);
            $recent = static fn(int $artistId): bool => isset($recentlyProbed[$artistId]);
            $candidates = [
                ...array_filter($candidates, $notRecent),
                ...array_filter($candidates, $recent),
            ];
        }

        return array_values($candidates);
    }

    /**
     * Probes candidate artists' track files, up to the cap when there is one, and records the
     * folders they own.
     *
     * @param list<int> $candidates From {@see candidateArtists()}.
     * @param int|null $cap The most artists to probe, or null for every candidate.
     * @return array{folderToArtists: array<string, list<int>>, reachedAll: bool}
     */
    private function probeArtists(
        ServarrContext      $context,
        int                 $connectionId,
        array               $candidates,
        ?int                $cap,
        int                 $recentlyProbedCount,
        bool                $bypassCache,
        WorkProgressListener $progress,
        PathMapper          $pathMapper,
    ): array {
        $reachedAll = $cap === null || count($candidates) <= $cap;
        $toProbe = $reachedAll ? $candidates : array_slice($candidates, 0, $cap);

        if ($toProbe === []) {
            return ['folderToArtists' => [], 'reachedAll' => $reachedAll];
        }

        $this->logger->debug(sprintf(
            '%s'
            . '(%s; %d probed this TTL, %s).',
            self::probingLine(count($toProbe)),
            CountFormatter::withNoun(count($candidates), 'candidate', 'candidates'),
            $recentlyProbedCount,
            $bypassCache ? 'queued last' : 'skipped',
        ), LogCategory::forClass(self::class));
        $probeTotal = count($toProbe);
        LineChange::before($progress);
        $progress->note(sprintf('probing Lidarr artist locations: 0 of %s artists', CountFormatter::format($probeTotal)));

        /** @var array<string, list<int>> $folderToArtists */
        $folderToArtists = [];
        $now = DbClock::now();
        $probedCount = 0;

        foreach ($toProbe as $artistId) {
            $folderList = $this->foldersOf($this->lidarrTrackFileClient->getTrackFiles($context, $artistId), $pathMapper);

            // A probe that came back empty, through a fetch failure or bulk-map drift, writes
            // nothing. No row means still unknown, so the artist is a candidate again next
            // run rather than being remembered as owning nothing.
            if ($folderList !== []) {
                foreach ($folderList as $folder) {
                    $folderToArtists[$folder][] = $artistId;
                }
                $this->recordFolders($connectionId, $artistId, $folderList, $now);
            }

            // The sweep may touch hundreds of artists and the client caches whole payloads
            // per artist. Only the artists the walk visits stay warm, and it re-fetches and
            // re-evicts those itself.
            $this->lidarrTrackFileClient->invalidate($context, $artistId);
            $probedCount++;
            $progress->note(sprintf(
                'probing Lidarr artist locations: %s of %s artists',
                CountFormatter::format($probedCount),
                CountFormatter::format($probeTotal),
            ));
        }

        return ['folderToArtists' => $folderToArtists, 'reachedAll' => $reachedAll];
    }

    /**
     * The local folders an artist's track files live in.
     *
     * They are recorded in the local vocabulary, because that is what reads them back: the
     * folder keys this cache is queried with come from `dirname(title_path)`. Storing Lidarr's
     * own path makes every probe answer a question nobody asks, so the artist is probed, the
     * row is written, and the folder stays unplaced for as long as the mapping exists.
     *
     * @param array<int|string, mixed> $trackFiles
     * @return list<string>
     */
    private function foldersOf(array $trackFiles, PathMapper $pathMapper): array
    {
        $folders = [];
        foreach ($trackFiles as $trackFile) {
            if (!is_array($trackFile)) {
                continue;
            }
            $path = Cast::toString($trackFile['path'] ?? '');
            if ($path === '') {
                continue;
            }
            $remoteFolder = PathNormalizer::normalize(dirname(dirname($path)));
            foreach ($pathMapper->toLocalCandidates($remoteFolder) as $candidate) {
                $folders[PathNormalizer::normalize($candidate)] = true;
            }
        }

        return array_map(strval(...), array_keys($folders));
    }

    /** @param list<string> $folders */
    private function recordFolders(int $connectionId, int $artistId, array $folders, string $now): void
    {
        $this->mediaWriteTransaction->run(function () use ($connectionId, $artistId, $folders, $now): bool {
            $result = $this->artistFolderRepository->recordArtistFolders($connectionId, $artistId, $folders, $now);
            $this->resultHandler->log($result, __METHOD__);
            return !$result->isFailure();
        });
    }

    /** Rows stamped before this are stale and must be re-probed. */
    private function freshSince(): string
    {
        return DbClock::fromTimestamp(time() - (SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_TTL_DAYS * 86400));
    }

    /** The housekeeping cutoff, at twice the TTL, so only long-dead rows are dropped. */
    private function pruneCutoff(): string
    {
        return DbClock::fromTimestamp(time() - (SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_TTL_DAYS * 2 * 86400));
    }

    /** The opening of the line of the Lidarr artists probed for where their files really are. */
    private static function probingLine(int $artists): string
    {
        return 'Probing ' . CountFormatter::withNoun($artists, 'Lidarr artist', 'Lidarr artists') . ' for ' . CountFormatter::noun($artists, 'its', 'their') . ' real file locations ';
    }
}
