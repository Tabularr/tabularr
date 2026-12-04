<?php

declare(strict_types=1);

namespace App\Connections\Bazarr;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadLookup;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadOutcome;
use App\MediaProcessing\Subtitles\Downloads\SubtitleRejection;

/**
 * Blacklists a subtitle Bazarr downloaded, as the blacklist button of Bazarr's own History page
 * does: `POST /api/episodes/blacklist` with the series and episode ids, or
 * `POST /api/movies/blacklist` with the movie id, and the provider, the subtitle's id at the
 * provider, its language, and its path from the download's history row.
 *
 * Bazarr then deletes the file, records the provider and the id so no search takes them again,
 * and starts a search for the next best subtitle (`api/episodes/blacklist.py`). Bazarr 1.5 runs
 * that search inside the request, so the request waits up to
 * {@see SettingsRegistry::BAZARR_BLACKLIST_TIMEOUT_SECONDS}, and 1.6 queues it. From 1.6.0
 * Bazarr refuses a path it has not indexed for the episode with "Subtitles file not found or
 * permission issue.", which it does in the seconds between a download and its index, and the
 * caller asks once more after a wait.
 */
final readonly class BazarrSubtitleRejection implements SubtitleRejection
{
    public function __construct(
        private BazarrSubtitleHistory $history,
        private BazarrApi $api,
    ) {}

    public function types(): array
    {
        return ['bazarr'];
    }

    public function reject(Connection $connection, SubtitleDownloadLookup $lookup): Result
    {
        $found = $this->history->rowsOf($connection, $lookup);
        if ($found->isFailure()) {
            return $found;
        }
        $rows = $found->getValue();
        $download = $rows->download();
        if ($rows->outcome !== SubtitleDownloadOutcome::Found || $download === null) {
            return Result::successWithObject($rows->outcome === SubtitleDownloadOutcome::Found ? SubtitleDownloadOutcome::NotListed : $rows->outcome, 'Bazarr was not asked to blacklist a subtitle its history does not list.', LogLevel::Debug);
        }
        $ids = $rows->series
            ? ['seriesid' => Cast::toString($download['sonarrSeriesId'] ?? ''), 'episodeid' => $rows->mediaId()]
            : ['radarrid' => $rows->mediaId()];
        $sent = $this->api->sendForm('POST', $connection, $rows->series ? 'episodes/blacklist' : 'movies/blacklist', [
            ...$ids,
            'provider' => Cast::toString($download['provider'] ?? ''),
            'subs_id' => Cast::toString($download['subs_id'] ?? ''),
            'language' => $rows->languageCode(),
            'subtitles_path' => $rows->bazarrPath(),
        ], 'Bazarr blacklisted the subtitle.', SettingsRegistry::BAZARR_BLACKLIST_TIMEOUT_SECONDS);
        if ($sent->isFailure()) {
            return $sent;
        }

        return Result::successWithObject(SubtitleDownloadOutcome::Found, 'Bazarr blacklisted the subtitle and searches for another.', LogLevel::Debug);
    }
}
