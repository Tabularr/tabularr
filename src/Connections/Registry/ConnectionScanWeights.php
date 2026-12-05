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
     * @param int $plainScan A scan that walks the files and fills only what it changed.
     * @param int $update Scan & Update, which refreshes every title in scope.
     * @param int $deepUpdate Deep Scan & Update, which also re-reads every media server library in full.
     * @param int $rereadMediaInfo Re-read MediaInfo, which re-reads every file and then refreshes the sources.
     * @param int $baseline Any other combination of gates.
     * @param int $heldAlbumMicroseconds The time a scan's wave-2 passes take per music album
     *        wave 1 held back, measured in production's first scan.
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
        public int $heldAlbumMicroseconds = SettingsRegistry::SCAN_HELD_ALBUM_DEFAULT_COST_MICROSECONDS,
        public int $titleMicroseconds = SettingsRegistry::SCAN_PROVIDER_TITLE_DEFAULT_COST_MICROSECONDS,
        public int $owedReadMicroseconds = SettingsRegistry::SCAN_OWED_READ_DEFAULT_COST_MICROSECONDS,
        public int $forcedTitleMicroseconds = SettingsRegistry::SCAN_FORCED_TITLE_DEFAULT_COST_MICROSECONDS,
        public int $seriesTitleMicroseconds = SettingsRegistry::SCAN_PROVIDER_SERIES_TITLE_DEFAULT_COST_MICROSECONDS,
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
