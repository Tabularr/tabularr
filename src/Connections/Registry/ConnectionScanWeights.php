<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\SettingsRegistry;

/**
 * A connection type's relative share of a library scan's progress bar, one number per shape of
 * scan, because a plain scan, Scan & Update and a deep update spend their time very
 * differently.
 *
 * The numbers mean nothing alone. The scan plan normalizes them across the phases one scan
 * runs. A type that declares none gets {@see SettingsRegistry::SCAN_PHASE_DEFAULT_WEIGHT} in
 * every shape, so a new type is never made to calibrate five numbers before it can be scanned.
 */
final readonly class ConnectionScanWeights
{
    /**
     * Time in microseconds a connection type's wave-2 passes take per held album when its
     * module measures none, which sizes its share of the scan's progress bar. It is the slowest
     * measured, Emby's 7 min over 4,600 albums in a large library's first scan once its album
     * pages stopped asking for children, 97 ms per album.
     */
    public const int DEFAULT_HELD_ALBUM_MICROSECONDS = 97_000;

    /**
     * Time in microseconds a metadata provider's scan pass takes per title it fetches that is not
     * a series, when its module measures none. It is TheTVDB's, the slower of the two measured:
     * a large library's first scan of 2026-11-17 fetched every title, and its time less the series'
     * at their cost is about 63 ms a movie for TheTVDB and 45 ms for TMDB.
     */
    public const int DEFAULT_TITLE_MICROSECONDS = 63_000;

    /**
     * Time in microseconds a media manager's owed read pass takes per title when its module
     * measures none. It is Radarr's, 7 titles in 0.15 s on a large library's repeat scan of
     * 2026-11-20.
     */
    public const int DEFAULT_OWED_READ_MICROSECONDS = 21_000;

    /**
     * Time in microseconds a media manager's forced pass takes per title of its kind when its
     * module measures none. It is Sonarr's: a large library's Scan & Update of 2026-11-24 read about
     * 2,170 series in about 3.5 min, and an earlier one about 2,170 in about 3.6 min.
     */
    public const int DEFAULT_FORCED_TITLE_MICROSECONDS = 98_000;

    /**
     * Time in microseconds a metadata provider's scan pass takes per series it fetches, its
     * episodes with it, when its module measures none. It is TMDB's, the slower of the two:
     * a large library's Scan & Update of 2026-11-24 fetched about 2,170 series in about 6.3 min from
     * TMDB and about 4.5 min from TheTVDB.
     */
    public const int DEFAULT_SERIES_TITLE_MICROSECONDS = 174_000;

    /**
     * @param int $plainScan A scan that walks the files and fills only what it changed.
     * @param int $update Scan & Update, which refreshes every title in scope.
     * @param int $deepUpdate Deep Scan & Update, which also re-reads every media server library in full.
     * @param int $rereadMediaInfo Re-read MediaInfo, which re-reads every file and then refreshes the sources.
     * @param int $baseline Any other combination of gates.
     * @param int $heldAlbumMicroseconds The time a scan's wave-2 passes take per music album
     *        wave 1 held back, measured in a large library's first scan.
     * @param int $titleMicroseconds The time a metadata provider's scan pass takes per title it
     *        owes and fetches that is not a series, which sizes its share of the bar.
     * @param int $owedReadMicroseconds The time a media manager's owed read pass takes per title
     *        it reads in wave 2.
     * @param int $forcedTitleMicroseconds The time a media manager's forced pass takes per title
     *        of its kind, which sizes Scan & Update's and a deep scan's bar.
     * @param int $seriesTitleMicroseconds The time a metadata provider's scan pass takes per
     *        series it owes and fetches, its episodes with it, or 0 for {@see $titleMicroseconds}.
     * @param int $owedArtistListMicroseconds The time a media manager's owed read pass takes once,
     *        on top of its titles, when a title it owes has no artist an earlier read stored, so the
     *        pass reads the service's whole artist list, or 0 for a type that reads no such list.
     * @param float $recheckRequestsPerTitle The requests a metadata provider's pass sends for each
     *        title that is not a series when it asks about every title in scope, as a deep scan
     *        does, which the provider's rate limiter spaces out, so they price that pass.
     * @param float $recheckRequestsPerSeries The same for each series, its seasons and episodes with it.
     */
    public function __construct(
        public int $plainScan = SettingsRegistry::SCAN_PHASE_DEFAULT_WEIGHT,
        public int $update = SettingsRegistry::SCAN_PHASE_DEFAULT_WEIGHT,
        public int $deepUpdate = SettingsRegistry::SCAN_PHASE_DEFAULT_WEIGHT,
        public int $rereadMediaInfo = SettingsRegistry::SCAN_PHASE_DEFAULT_WEIGHT,
        public int $baseline = SettingsRegistry::SCAN_PHASE_DEFAULT_WEIGHT,
        public int $heldAlbumMicroseconds = self::DEFAULT_HELD_ALBUM_MICROSECONDS,
        public int $titleMicroseconds = self::DEFAULT_TITLE_MICROSECONDS,
        public int $owedReadMicroseconds = self::DEFAULT_OWED_READ_MICROSECONDS,
        public int $forcedTitleMicroseconds = self::DEFAULT_FORCED_TITLE_MICROSECONDS,
        public int $seriesTitleMicroseconds = self::DEFAULT_SERIES_TITLE_MICROSECONDS,
        public int $owedArtistListMicroseconds = 0,
        public float $recheckRequestsPerTitle = 1.0,
        public float $recheckRequestsPerSeries = 1.0,
    ) {}

    /** The time a metadata provider's scan pass takes per series it fetches. */
    public function seriesTitleCost(): int
    {
        return $this->seriesTitleMicroseconds > 0 ? $this->seriesTitleMicroseconds : $this->titleMicroseconds;
    }
}
