<?php

declare(strict_types=1);

namespace App\Connections\Bazarr;

use App\Config\Model\MediaKind;
use App\Config\Model\PathMapper;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadLookup;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadOutcome;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRefusal;
use App\MediaProcessing\Subtitles\Downloads\SubtitleReadDeadline;
use App\MediaProcessing\Subtitles\Downloads\SubtitleSyncShift;

/**
 * Finds the rows of Bazarr's history that name one subtitle, which the download history, the
 * blacklist, and the sync all start from.
 *
 * Bazarr keys its history by Sonarr's episode id and Radarr's movie id, through
 * `GET /api/episodes/history?episodeid=` and `GET /api/movies/history?radarrid=`, newest first.
 * Each row names the subtitle at Bazarr's own path, after Bazarr's path mappings, which this
 * connection's path mappings turn into the path on this machine. The newest row of a download
 * action for the subtitle's path is the download: 1 is Bazarr's own search, 2 a person's choice
 * in its manual search, 3 an upgrade, and 4 an upload (`HistoryIcon.tsx`). Action 5 is a sync,
 * whose description names the offset and the frame rate factor ffsubsync found
 * (`subtitles/tools/subsyncer.py`), and a translation and a deletion write rows of their own.
 *
 * When the rows of the ids Tabularr holds do not name the path, the newest rows of the whole
 * history are read once. A download of the path under another id there means Bazarr follows
 * another Sonarr or Radarr than the one Tabularr reads, so nothing is taken from it.
 *
 * {@see self::rowsOfAll()} finds many subtitles in one pass. It reads the newest rows of the whole
 * history once for the episodes and once for the movies, because that answer is the same for
 * every subtitle of a pass, and it asks the history of one episode or one movie only for a
 * subtitle that answer does not hold under an id Tabularr holds.
 */
final readonly class BazarrSubtitleHistory
{
    /** How many rows of one episode's or one movie's history are read, newest first. */
    private const int ROWS_PER_ID = 50;

    /** How many rows of the whole history are read to find a download under another id. */
    private const int RECENT_ROWS = 200;

    /** The actions of a download, by Bazarr's number. */
    public const array DOWNLOAD_ACTIONS = [1, 2, 3, 4];

    /** Bazarr's action number of a sync. */
    public const int SYNC_ACTION = 5;

    /** Bazarr's sentence of a sync, as subsyncer.py writes it at 1.5.4 and 1.6.2. */
    private const string SYNC_WORDS = '/offset of (-?\d+(?:\.\d+)?) seconds and a framerate scale factor of (-?\d+(?:\.\d+)?)/';

    public function __construct(private BazarrApi $api, private ResultHandler $resultHandler) {}

    /**
     * The rows of the subtitle the lookup names, newest first, from the history of the first of
     * its ids whose rows name the path, else from the recent history.
     *
     * @return Result<BazarrSubtitleRows> a failure when Bazarr did not answer
     */
    public function rowsOf(Connection $connection, SubtitleDownloadLookup $lookup): Result
    {
        $series = $lookup->kind === MediaKind::Series;
        $mapper = (new PathMapper($connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
        $ofIds = $this->rowsUnderIds($connection, $lookup, $mapper);
        if ($ofIds->isFailure()) {
            return $ofIds;
        }
        if ($ofIds->getValue() !== null) {
            return Result::successWithObject($ofIds->getValue(), self::sentence(SubtitleDownloadOutcome::Found), LogLevel::Debug);
        }
        $recent = $this->api->get($connection, self::route($series), ['length' => self::RECENT_ROWS]);
        if ($recent->isFailure()) {
            return $recent;
        }
        $rows = self::fromRecent(self::rowsOfPath($recent->getValue(), $mapper, $lookup->subtitlePath), $lookup, $series);

        return Result::successWithObject($rows, self::sentence($rows->outcome), LogLevel::Debug);
    }

    /**
     * The rows of each of these subtitles, newest first, by the key of its lookup, with one read
     * of the whole history for the episodes among them and one for the movies.
     *
     * A subtitle the whole history holds a download of under an id Tabularr holds is found there,
     * and the rows of the same path under other ids are left out, as its own id's history leaves
     * them out. Any other subtitle is looked for in the history of each of its ids, and is not
     * listed, or listed under another id, only when none of them names it. When Bazarr stops
     * answering partway, the subtitles not yet answered are left out of the answer, so a Bazarr
     * that is away costs a pass one wait and not one wait for every subtitle. A subtitle whose
     * own history Bazarr answers with an error is left out alone, and the pass goes on with the
     * next, so one subtitle Bazarr fails on does not keep every subtitle after it unread. Once `$deadline`
     * has passed, a subtitle that needs another request is left out too, after the first subtitle
     * was answered, so a pass always answers at least one subtitle and a slow Bazarr holds the
     * background runner only a little past the deadline.
     *
     * @param array<int, SubtitleDownloadLookup> $lookups
     * @return Result<array<int, BazarrSubtitleRows>> a failure when Bazarr did not answer the whole history
     */
    public function rowsOfAll(Connection $connection, array $lookups, ?SubtitleReadDeadline $deadline = null): Result
    {
        $mapper = (new PathMapper($connection->pathMappings))->withRefusalLog($this->resultHandler, __METHOD__);
        /** @var array<string, array<mixed>> $recentOf the newest rows of the whole history, by route */
        $recentOf = [];
        $found = [];
        foreach ($lookups as $key => $lookup) {
            $series = $lookup->kind === MediaKind::Series;
            $route = self::route($series);
            $timeUp = $found !== [] && $deadline !== null && $deadline->passed();
            if (!isset($recentOf[$route])) {
                if ($timeUp) {
                    break;
                }
                $recent = $this->api->get($connection, $route, ['length' => self::RECENT_ROWS]);
                if ($recent->isFailure()) {
                    return $recent;
                }
                $recentOf[$route] = $recent->getValue();
            }
            $inRecent = self::rowsOfPath($recentOf[$route], $mapper, $lookup->subtitlePath);
            $held = array_values(array_filter(
                $inRecent,
                static fn(array $row): bool => in_array(Cast::toString($row[self::idField($series)] ?? ''), $lookup->remoteIds, true),
            ));
            if (self::download($held) !== null) {
                $found[$key] = new BazarrSubtitleRows(SubtitleDownloadOutcome::Found, $held, $series);
                continue;
            }
            if ($timeUp && $lookup->remoteIds !== []) {
                break;
            }
            $ofIds = $this->rowsUnderIds($connection, $lookup, $mapper);
            if ($ofIds->isFailure() && self::answeredWithAnError($ofIds)) {
                continue;
            }
            if ($ofIds->isFailure()) {
                break;
            }
            $found[$key] = $ofIds->getValue() ?? self::fromRecent($inRecent, $lookup, $series);
        }

        return Result::successWithArray($found, 'Read Bazarr\'s history for ' . count($found) . ' subtitles.', LogLevel::Debug);
    }

    /**
     * The rows of the subtitle in the history of the first of its ids whose rows hold a download
     * of its path, or null when none does.
     *
     * @return Result<BazarrSubtitleRows|null> a failure when Bazarr did not answer
     */
    private function rowsUnderIds(Connection $connection, SubtitleDownloadLookup $lookup, PathMapper $mapper): Result
    {
        $series = $lookup->kind === MediaKind::Series;
        foreach ($lookup->remoteIds as $remoteId) {
            $rows = $this->api->get($connection, self::route($series), [$series ? 'episodeid' : 'radarrid' => $remoteId, 'length' => self::ROWS_PER_ID]);
            if ($rows->isFailure()) {
                return $rows;
            }
            $ofPath = self::rowsOfPath($rows->getValue(), $mapper, $lookup->subtitlePath);
            if (self::download($ofPath) !== null) {
                return Result::successWithNullableObject(new BazarrSubtitleRows(SubtitleDownloadOutcome::Found, $ofPath, $series), BazarrSubtitleRows::class, self::sentence(SubtitleDownloadOutcome::Found), LogLevel::Debug);
            }
        }

        return Result::successWithNullableObject(null, BazarrSubtitleRows::class, 'Bazarr lists the subtitle under none of its IDs.', LogLevel::Debug);
    }

    /**
     * What the rows of the subtitle's path in the newest rows of the whole history say, once the
     * history of none of its ids named it.
     *
     * @param list<array<mixed>> $ofPath
     */
    private static function fromRecent(array $ofPath, SubtitleDownloadLookup $lookup, bool $series): BazarrSubtitleRows
    {
        $download = self::download($ofPath);
        if ($download === null) {
            return new BazarrSubtitleRows(SubtitleDownloadOutcome::NotListed, [], $series);
        }
        $answeredId = Cast::toString($download[self::idField($series)] ?? '');
        if ($lookup->remoteIds !== [] && !in_array($answeredId, $lookup->remoteIds, true)) {
            return new BazarrSubtitleRows(SubtitleDownloadOutcome::OtherIds, [], $series);
        }

        return new BazarrSubtitleRows(SubtitleDownloadOutcome::Found, $ofPath, $series);
    }

    /**
     * Whether Bazarr answered the request with an error of its own, such as HTTP 500 for the
     * history of one episode, which the requests about other subtitles may not share, rather than
     * not answering or refusing the key, which every request shares.
     *
     * @param Result<mixed> $failure
     */
    private static function answeredWithAnError(Result $failure): bool
    {
        $reason = $failure->getFailureReason();

        return $reason === SubtitleManagerRefusal::Errored || $reason === SubtitleManagerRefusal::Declined;
    }

    private static function route(bool $series): string
    {
        return $series ? 'episodes/history' : 'movies/history';
    }

    /** The field of a history row that holds Sonarr's episode id or Radarr's movie id. */
    private static function idField(bool $series): string
    {
        return $series ? 'sonarrEpisodeId' : 'radarrId';
    }

    private static function sentence(SubtitleDownloadOutcome $outcome): string
    {
        return match ($outcome) {
            SubtitleDownloadOutcome::Found => 'Bazarr lists the subtitle.',
            SubtitleDownloadOutcome::OtherIds => 'Bazarr lists the subtitle under another ID.',
            SubtitleDownloadOutcome::NotListed => 'Bazarr lists no download of the subtitle.',
        };
    }

    /**
     * The newest row of a download action among rows of one subtitle, newest first.
     *
     * @param list<array<mixed>> $rows
     * @return array<mixed>|null
     */
    public static function download(array $rows): ?array
    {
        foreach ($rows as $row) {
            if (in_array(Cast::toInt($row['action'] ?? -1), self::DOWNLOAD_ACTIONS, true)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The newest sync row among rows of one subtitle, newest first, that came after its
     * download, or null when Bazarr synced the subtitle only before its newest download wrote it
     * again, or never.
     *
     * @param list<array<mixed>> $rows
     * @return array<mixed>|null
     */
    public static function syncAfterDownload(array $rows): ?array
    {
        foreach ($rows as $row) {
            $action = Cast::toInt($row['action'] ?? -1);
            if ($action === self::SYNC_ACTION) {
                return $row;
            }
            if (in_array($action, self::DOWNLOAD_ACTIONS, true)) {
                return null;
            }
        }

        return null;
    }

    /**
     * What a sync row says ffsubsync did, or null for a row whose sentence does not name it.
     *
     * @param array<mixed> $row
     */
    public static function shiftOf(array $row): ?SubtitleSyncShift
    {
        if (preg_match(self::SYNC_WORDS, Cast::toString($row['description'] ?? ''), $match) !== 1) {
            return null;
        }

        return new SubtitleSyncShift((int) round((float) $match[1] * 1000), (float) $match[2]);
    }

    /**
     * The rows of an answer whose subtitle is at this path on this machine, in the answer's
     * order, newest first.
     *
     * @param array<mixed> $answer
     * @return list<array<mixed>>
     */
    private static function rowsOfPath(array $answer, PathMapper $mapper, string $localPath): array
    {
        $rows = is_array($answer['data'] ?? null) ? $answer['data'] : [];
        $ofPath = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $path = Cast::toString($row['subtitles_path'] ?? '');
            if ($path === '') {
                continue;
            }
            foreach ($mapper->toLocalCandidates($path) as $candidate) {
                if (PathNormalizer::equalsOnDisk($candidate, $localPath)) {
                    $ofPath[] = $row;
                    break;
                }
            }
        }

        return $ofPath;
    }
}
