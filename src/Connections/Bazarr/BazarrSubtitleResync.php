<?php

declare(strict_types=1);

namespace App\Connections\Bazarr;

use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadLookup;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadOutcome;
use App\MediaProcessing\Subtitles\Downloads\SubtitleResync;
use App\MediaProcessing\Subtitles\Downloads\SubtitleResyncProgress;
use App\MediaProcessing\Subtitles\Downloads\SubtitleResyncTicket;

/**
 * Asks Bazarr to sync a subtitle with the video's sound, as the Sync action of Bazarr's own
 * subtitle menu does: `PATCH /api/subtitles` with `action=sync`, the language, Bazarr's path of
 * the subtitle, `type` episode or movie, and the episode's or the movie's id
 * (`api/subtitles/subtitles.py`). No reference is sent, so ffsubsync reads the video's sound.
 *
 * Bazarr queues the sync and answers at once, from 1.5.4 on, and writes a sync row into the
 * subtitle's history when ffsubsync has rewritten the file. The sync has ended when a sync row
 * newer than the one held before the request names the path, or when Bazarr's job queue holds no
 * sync that is pending or running, as when ffsubsync could not read the sound and Bazarr wrote no
 * row. Bazarr 1.6 names each sync job "Syncing" and the subtitle's path, and 1.5 names every sync
 * job "Subtitles synchronization", so on 1.5 any sync in the queue keeps the wait going.
 */
final readonly class BazarrSubtitleResync implements SubtitleResync
{
    /** The names Bazarr gives a sync job: 1.6's begins with the first and names the path, and 1.5's is the second. */
    private const array SYNC_JOB_NAMES = ['Syncing ', 'Subtitles synchronization'];

    public function __construct(
        private BazarrSubtitleHistory $history,
        private BazarrApi $api,
    ) {}

    public function types(): array
    {
        return ['bazarr'];
    }

    public function resync(Connection $connection, SubtitleDownloadLookup $lookup): Result
    {
        $found = $this->history->rowsOf($connection, $lookup);
        if ($found->isFailure()) {
            return $found;
        }
        $rows = $found->getValue();
        if ($rows->outcome !== SubtitleDownloadOutcome::Found || $rows->download() === null) {
            return Result::successWithObject(new SubtitleResyncTicket($rows->outcome === SubtitleDownloadOutcome::Found ? SubtitleDownloadOutcome::NotListed : $rows->outcome), 'Bazarr was not asked to sync a subtitle its history does not list.', LogLevel::Debug);
        }
        $newestSync = self::newestSync($rows->rows);
        $sent = $this->api->sendForm('PATCH', $connection, 'subtitles', [
            'action' => 'sync',
            'language' => $rows->languageCode(),
            'path' => $rows->bazarrPath(),
            'type' => $rows->series ? 'episode' : 'movie',
            'id' => $rows->mediaId(),
            'forced' => $rows->flag('forced') ? 'True' : 'False',
            'hi' => $rows->flag('hi') ? 'True' : 'False',
        ], 'Bazarr queued the sync.');
        if ($sent->isFailure()) {
            return $sent;
        }

        return Result::successWithObject(new SubtitleResyncTicket(SubtitleDownloadOutcome::Found, $newestSync === null ? '' : self::syncMarker($newestSync)), 'Bazarr queued the sync.', LogLevel::Debug);
    }

    public function progress(Connection $connection, SubtitleDownloadLookup $lookup, SubtitleResyncTicket $ticket): Result
    {
        $found = $this->history->rowsOf($connection, $lookup);
        if ($found->isFailure()) {
            return $found;
        }
        $newestSync = self::newestSync($found->getValue()->rows);
        if ($newestSync !== null && self::syncMarker($newestSync) !== $ticket->syncBefore) {
            $shift = BazarrSubtitleHistory::shiftOf($newestSync);

            return Result::successWithObject($shift === null ? SubtitleResyncProgress::endedWithoutSync() : SubtitleResyncProgress::synced($shift), 'Bazarr synced the subtitle.', LogLevel::Debug);
        }
        $jobs = $this->api->get($connection, 'system/jobs');
        if ($jobs->isFailure()) {
            return $jobs;
        }
        $list = is_array($jobs->getValue()['data'] ?? null) ? $jobs->getValue()['data'] : [];
        foreach ($list as $job) {
            if (!is_array($job) || !in_array(Cast::toString($job['status'] ?? ''), ['pending', 'running'], true)) {
                continue;
            }
            $name = Cast::toString($job['job_name'] ?? '');
            foreach (self::SYNC_JOB_NAMES as $syncName) {
                if (str_starts_with($name, $syncName)) {
                    return Result::successWithObject(SubtitleResyncProgress::running(), 'Bazarr still syncs a subtitle.', LogLevel::Debug);
                }
            }
        }

        return Result::successWithObject(SubtitleResyncProgress::endedWithoutSync(), 'Bazarr runs no sync and wrote none for the subtitle.', LogLevel::Debug);
    }

    /**
     * What tells one sync row from another: its time and its sentence, because Bazarr's history
     * answers no id of its own rows.
     *
     * @param array<mixed> $row
     */
    public static function syncMarker(array $row): string
    {
        return Cast::toString($row['parsed_timestamp'] ?? $row['timestamp'] ?? '') . '|' . Cast::toString($row['description'] ?? '');
    }

    /**
     * @param list<array<mixed>> $rows
     * @return array<mixed>|null
     */
    private static function newestSync(array $rows): ?array
    {
        foreach ($rows as $row) {
            if (Cast::toInt($row['action'] ?? -1) === BazarrSubtitleHistory::SYNC_ACTION) {
                return $row;
            }
        }

        return null;
    }
}
