<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionScanWeights;
use App\Library\Extensions\FileTypeService;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanWorkload;
use App\MediaInfo\MediaInfoParseSpeed;
use App\MediaManager\MediaManagerReadPace;
use App\MetadataProvider\MetadataProviderRateLimiter;

/**
 * What each step of a scan that walks the files costs in seconds, from the costs production's
 * first scans and its Scan & Update measured. {@see ScanProgressReporter} sizes the bar with it.
 *
 * A forced pass, as Scan & Update and a deep scan run, reads every title in scope rather than
 * what the walk changed: a media manager each title of its kind at its type's cost per title,
 * and a media server each file at its type's walk cost. A metadata provider fetches a series
 * and any other title at their own costs.
 *
 * A file's cost depends on its class. Production walked and read its audio files two to three
 * times faster than its video files, and it walked music first, so one cost for every file put
 * the bar 12 points ahead. Media info's costs were measured with 8 workers at Standard parse
 * speed. They scale with the configured count, and Fast divides them by
 * {@see SettingsRegistry::SCAN_MEDIA_INFO_FAST_SPEEDUP}, except after a walk slower than its
 * estimate, see {@see withMediaInfoSlowdown()}.
 */
final readonly class ScanCostModel
{
    public const string AUDIO = 'audio';

    public const string VIDEO = 'video';

    public const string OTHER = 'other';

    /**
     * @param bool $inDetail Whether the scan reads its files in detail whatever `$parseSpeed`
     *        says, as a scan that finds few new files does while Detailed MediaInfo is Automatic.
     * @param int $detailedUpTo The most new files a scan reads in detail whatever `$parseSpeed`
     *        says, {@see \App\MediaInfo\DetailedMediaInfoMode::detailedScanLimit()}, so the first
     *        estimate of a scan that finds that many or fewer prices them at the detailed cost.
     * @param float $mediaInfoSlowdown How many times its cost media info takes per file, 1 until
     *        a walk slower than its estimate says the files sit on a slow share.
     */
    public function __construct(
        private int                 $mediaInfoWorkers = SettingsRegistry::SCAN_MEDIA_INFO_COST_WORKERS,
        private MediaInfoParseSpeed $parseSpeed = MediaInfoParseSpeed::Standard,
        private bool                $inDetail = false,
        private int                 $detailedUpTo = 0,
        private float               $mediaInfoSlowdown = 1.0,
    ) {}

    /** The number of media info reads at once these costs reckon with. */
    public function mediaInfoWorkers(): int
    {
        return max(1, $this->mediaInfoWorkers);
    }

    /** The same costs with media info read `$workers` files at once. */
    public function withMediaInfoWorkers(int $workers): self
    {
        return new self(max(1, $workers), $this->parseSpeed, $this->inDetail, $this->detailedUpTo, $this->mediaInfoSlowdown);
    }

    /** The same costs with media info read in detail, or at the configured level again. */
    public function readingInDetail(bool $inDetail): self
    {
        return new self($this->mediaInfoWorkers, $this->parseSpeed, $inDetail, $this->detailedUpTo, $this->mediaInfoSlowdown);
    }

    /** How many times its cost media info takes per file, see {@see withMediaInfoSlowdown()}. */
    public function mediaInfoSlowdown(): float
    {
        return $this->mediaInfoSlowdown;
    }

    /**
     * The same costs with media info taking `$slowdown` times its cost per file, which a walk
     * slower than its estimate sets, because the reads that follow come from the same share.
     *
     * A slowdown prices each read from its Standard cost, even at Fast, because a read over a slow
     * share is network round trips, which Fast does not save. A lab guest's Samba share with 20 ms
     * added each way read a file in 437 ms at Standard and 544 ms at Fast, one at a time, so Fast's
     * ninth of the Standard price put the bar far ahead of the reads. A fast disk keeps Fast's price.
     */
    public function withMediaInfoSlowdown(float $slowdown): self
    {
        return new self($this->mediaInfoWorkers, $this->parseSpeed, $this->inDetail, $this->detailedUpTo, max(1.0, $slowdown));
    }

    /** The cost class of a file by its extension: audio, video, or other. */
    public static function fileClass(string $path): string
    {
        return match (FileTypeService::getCategory(pathinfo($path, PATHINFO_EXTENSION))) {
            FileTypeService::CATEGORY_AUDIO => self::AUDIO,
            FileTypeService::CATEGORY_VIDEO => self::VIDEO,
            default => self::OTHER,
        };
    }

    public static function isAudio(string $path): bool
    {
        return self::fileClass($path) === self::AUDIO;
    }

    /** Seconds the walk's comparison takes for a workload's files. */
    public function reconcileSeconds(ScanWorkload $workload): float
    {
        return self::seconds(
            $workload->newAudioFiles * SettingsRegistry::SCAN_RECONCILE_AUDIO_FILE_COST_MICROSECONDS
            + ($workload->newVideoFiles + $workload->newOtherFiles) * SettingsRegistry::SCAN_RECONCILE_OTHER_FILE_COST_MICROSECONDS
            + ($workload->knownAudioFiles + $workload->knownOtherFiles + $workload->unwalkedFiles) * SettingsRegistry::SCAN_RECONCILE_KNOWN_FILE_COST_MICROSECONDS,
        );
    }

    /**
     * Seconds the walk's comparison takes per audio file and per other file of a slice, its new
     * and known files averaged, so the slice's files earn exactly its {@see reconcileSeconds()}.
     *
     * @return array{float, float} [audio, other]
     */
    public function reconcileFileSeconds(ScanWorkload $slice): array
    {
        $other = $slice->newVideoFiles + $slice->newOtherFiles;

        return [
            self::average(
                $slice->newAudioFiles * SettingsRegistry::SCAN_RECONCILE_AUDIO_FILE_COST_MICROSECONDS
                + $slice->knownAudioFiles * SettingsRegistry::SCAN_RECONCILE_KNOWN_FILE_COST_MICROSECONDS,
                $slice->newAudioFiles + $slice->knownAudioFiles,
            ),
            self::average(
                $other * SettingsRegistry::SCAN_RECONCILE_OTHER_FILE_COST_MICROSECONDS
                + $slice->knownOtherFiles * SettingsRegistry::SCAN_RECONCILE_KNOWN_FILE_COST_MICROSECONDS,
                $other + $slice->knownOtherFiles,
            ),
        ];
    }

    /** Seconds media info takes per file of the class with the configured workers, parse speed, and slowdown. */
    public function mediaInfoFileSeconds(bool $audio): float
    {
        $cost = $audio
            ? SettingsRegistry::SCAN_MEDIA_INFO_AUDIO_FILE_COST_MICROSECONDS
            : SettingsRegistry::SCAN_MEDIA_INFO_VIDEO_FILE_COST_MICROSECONDS;
        $speed = $this->inDetail ? MediaInfoParseSpeed::detailed() : $this->parseSpeed;
        $speedup = $speed === MediaInfoParseSpeed::Fast && $this->mediaInfoSlowdown <= 1.0 ? SettingsRegistry::SCAN_MEDIA_INFO_FAST_SPEEDUP : 1;

        return self::seconds($cost * SettingsRegistry::SCAN_MEDIA_INFO_COST_WORKERS / max(1, $this->mediaInfoWorkers) / $speedup * $this->mediaInfoSlowdown);
    }

    /**
     * Seconds a metadata provider's pass takes over the titles it counted, of which it owes and
     * fetches at most `$owed`, `$seriesShare` of them series. Every other title it holds and
     * passes by at {@see SettingsRegistry::SCAN_PROVIDER_HELD_TITLE_COST_MICROSECONDS}, which is
     * most of a repeat scan's count. A pass with titles to count adds its opening reads.
     */
    public function providerSeconds(ScanPhase $phase, int $titles, int $owed, float $seriesShare = 0.0, bool $everyTitle = false): float
    {
        if ($titles <= 0) {
            return 0.0;
        }
        $fetched = min($titles, max(0, $owed));
        $share = min(1.0, max(0.0, $seriesShare));
        [$series, $other] = self::providerTitleCosts($phase, $everyTitle);

        return self::seconds(
            $fetched * ($share * $series + (1.0 - $share) * $other)
            + ($titles - $fetched) * SettingsRegistry::SCAN_PROVIDER_HELD_TITLE_COST_MICROSECONDS,
        ) + $this->fixedSeconds($phase);
    }

    /**
     * Seconds a metadata provider's pass takes to fetch `$series` series and `$others` other
     * titles that are not music. `$everyTitle` says the pass asks about every title in scope.
     */
    private function providerFetchSeconds(ScanPhase $phase, int $series, int $others, bool $everyTitle = false): float
    {
        [$seriesCost, $otherCost] = self::providerTitleCosts($phase, $everyTitle);

        return self::seconds(max(0, $series) * $seriesCost + max(0, $others) * $otherCost);
    }

    /**
     * The microseconds a metadata provider's pass takes to fetch a series and another title. A
     * pass that fetches only the titles due takes its type's measured costs. A pass that asks
     * about every title in scope, as a deep scan's does, takes as long as its rate limiter spaces
     * out its requests, which are {@see ConnectionScanWeights::$recheckRequestsPerSeries} and
     * {@see ConnectionScanWeights::$recheckRequestsPerTitle} at
     * {@see MetadataProviderRateLimiter::REQUESTS_PER_SECOND}: on the lab's large copy 50 ms a
     * movie and about 200 ms a series, where the due costs price a TheTVDB series at 123 ms.
     *
     * @return array{float, float}
     */
    private static function providerTitleCosts(ScanPhase $phase, bool $everyTitle): array
    {
        $weights = $phase->scanWeights();
        if (!$everyTitle) {
            return [(float) $weights->seriesTitleCost(), (float) $weights->titleMicroseconds];
        }
        $request = 1_000_000 / MetadataProviderRateLimiter::REQUESTS_PER_SECOND;

        return [$weights->recheckRequestsPerSeries * $request, $weights->recheckRequestsPerTitle * $request];
    }

    /**
     * Seconds each forced media manager and media server lane takes over its first pass, beside
     * media info, keyed by phase value. A media manager reads every title of its kind in scope,
     * the new music left for wave 2 with its media info. A media server reads every file in
     * scope, its music left for wave 2 when the walk found new music.
     *
     * @param array<string, int> $knownTitles The database's titles in scope by {@see MediaKind} value.
     * @return array<string, float>
     */
    public function forcedFirstPassSeconds(ScanPlan $plan, ScanWorkload $workload, array $knownTitles): array
    {
        $seconds = [];
        foreach ($plan->phases as $phase) {
            if (!$phase->isLaneable() || !$plan->forces($phase)) {
                continue;
            }
            $kind = $phase->libraryKind();
            if ($kind !== null) {
                $titles = ($knownTitles[$kind->value] ?? 0) + match ($kind) {
                    MediaKind::Series => $workload->newSeriesTitles,
                    MediaKind::Movie => $workload->newOtherTitles - $workload->newSeriesTitles,
                    MediaKind::Music => 0,
                };
                $seconds[$phase->value] = self::seconds(max(0, $titles) * $phase->scanWeights()->forcedTitleMicroseconds);
                continue;
            }
            $files = $workload->knownOtherFiles + $workload->newVideoFiles + $workload->newOtherFiles + $workload->unwalkedFiles
                + ($workload->newAudioFiles > 0 ? 0 : $workload->knownAudioFiles);
            $seconds[$phase->value] = self::seconds($files * $phase->forcedFileMicroseconds());
        }

        return $seconds;
    }

    /**
     * Seconds a step takes before its first unit: the unlisted-file check's opening reads and a
     * metadata provider's opening reads and searches. Any other step has none.
     *
     * The unlisted-file check opens what each media server of `$plan` read, its folders, its
     * library marks and the files it has not listed, at
     * {@see SettingsRegistry::SCAN_UNLISTED_SERVER_COST_MICROSECONDS} a server, and a check with
     * no media server, or no plan given, opens almost nothing. Guest 949's check of a Music
     * library with Lidarr alone took 5 ms, where one fixed price for every check put the bar 45
     * points behind the time. The files a server is owed for a library an earlier scan left
     * unsettled are priced apart, by {@see ScanWorkloadCounter::fillSeconds()}, because only the
     * database can count them.
     */
    public function fixedSeconds(ScanPhase $phase, ?ScanPlan $plan = null): float
    {
        return match (true) {
            $phase === ScanPhase::unlisted() => self::seconds(SettingsRegistry::SCAN_UNLISTED_SERVER_COST_MICROSECONDS * self::mediaServersIn($plan)),
            $phase->metadataProviderType() !== null => self::seconds(SettingsRegistry::SCAN_PROVIDER_FIXED_COST_MICROSECONDS),
            default => 0.0,
        };
    }

    /** The media server steps of `$plan`, or 0 with no plan. */
    private static function mediaServersIn(?ScanPlan $plan): int
    {
        if ($plan === null) {
            return 0;
        }

        return count(array_filter(ScanPhase::mediaServers(), $plan->includes(...)));
    }

    /**
     * Seconds the media servers' lanes take over a first pass of `$titles` titles, while media
     * info beside them reads at {@see mediaInfoBesideServerLanes()} times its cost.
     */
    public function serverLaneFirstPassSeconds(int $titles): float
    {
        return self::seconds(
            SettingsRegistry::SCAN_SERVER_LANE_FIRST_PASS_FIXED_COST_MICROSECONDS
            + max(0, $titles) * SettingsRegistry::SCAN_SERVER_LANE_FIRST_PASS_TITLE_COST_MICROSECONDS,
        );
    }

    /** How many times its cost media info takes per file while the media servers' lanes run. */
    public function mediaInfoBesideServerLanes(): float
    {
        return SettingsRegistry::SCAN_MEDIA_INFO_BESIDE_SERVER_LANES_SLOWDOWN;
    }

    /**
     * Seconds media info takes over work that costs `$seconds`, when the media servers' lanes
     * run beside it for the first `$window` seconds of it.
     */
    public function besideServerLanes(float $seconds, float $window): float
    {
        $slowdown = $this->mediaInfoBesideServerLanes();
        if ($seconds * $slowdown <= $window) {
            return $seconds * $slowdown;
        }

        return $window + $seconds - $window / $slowdown;
    }

    /**
     * How many times media info's estimate of a workload with `$newFiles` new files grows when
     * the walk's slowdown goes from this one to `$slowdown`. It is more than the ratio of the two
     * slowdowns when the reads are at Fast, which a slowdown prices from the Standard cost.
     */
    public function mediaInfoSlowdownScale(float $slowdown, int $newFiles): float
    {
        $costs = $this->pricedFor($newFiles);
        $before = $costs->mediaInfoFileSeconds(false);

        return $before > 0.0 ? $costs->withMediaInfoSlowdown($slowdown)->mediaInfoFileSeconds(false) / $before : 1.0;
    }

    /** These costs for a scan that finds `$newFiles` new files, in detail when it reads that few in detail. */
    private function pricedFor(int $newFiles): self
    {
        return $newFiles > 0 && $newFiles <= $this->detailedUpTo ? $this->readingInDetail(true) : $this;
    }

    /**
     * Seconds media info takes over the workload's new files. A plan with a media server runs
     * its lane beside media info over the new titles, or for `$serverWindow` seconds when its
     * pass is forced.
     */
    private function mediaInfoSeconds(ScanPlan $plan, ScanWorkload $workload, float $serverWindow): float
    {
        $costs = $this->pricedFor($workload->newAudioFiles + $workload->newVideoFiles);
        $seconds = $workload->newAudioFiles * $costs->mediaInfoFileSeconds(true)
            + $workload->newVideoFiles * $costs->mediaInfoFileSeconds(false);
        foreach (ScanPhase::mediaServers() as $server) {
            if ($plan->includes($server)) {
                return $this->besideServerLanes($seconds, max($serverWindow, $this->serverLaneFirstPassSeconds($workload->newTitles())));
            }
        }

        return $seconds;
    }

    /**
     * Seconds the media servers' lanes run their first pass beside media info: the longest of
     * their forced passes, or 0 when none is forced.
     *
     * @param array<string, float> $firstPasses See {@see forcedFirstPassSeconds()}.
     */
    public static function serverWindow(array $firstPasses): float
    {
        $window = 0.0;
        foreach ($firstPasses as $phase => $seconds) {
            if (ScanPhase::tryFrom($phase)?->mediaServerType() !== null) {
                $window = max($window, $seconds);
            }
        }

        return $window;
    }

    /**
     * Seconds each phase of the plan is expected to take for a workload, keyed by phase value.
     *
     * A media manager or media server phase is sized by the music albums it walks after media
     * info, which is all the time it adds while media info is the long pole. A forced lane's
     * first pass beside media info is {@see forcedFirstPassSeconds()}. A metadata provider owes
     * every new title that is not music, and one whose pass asks about every title, as a deep
     * scan's does, the database's movies and series in scope too, at its requests a title. The
     * unlisted-file check and each provider add the time their opening reads take.
     *
     * A media manager with a pace in `$paces`, keyed by phase value, reads the new albums at it:
     * each new artist folder, each new album, and the artist list once, which a pace that never
     * read the list prices at the type's constant.
     *
     * @param array<string, int> $knownTitles The database's titles in scope by {@see MediaKind} value.
     * @param array<string, MediaManagerReadPace> $paces
     * @return array<string, float>
     */
    public function estimates(ScanPlan $plan, ScanWorkload $workload, array $knownTitles = [], array $paces = []): array
    {
        $serverWindow = self::serverWindow($this->forcedFirstPassSeconds($plan, $workload, $knownTitles));
        $estimates = [];
        foreach ($plan->phases as $phase) {
            $estimates[$phase->value] = match (true) {
                $phase === ScanPhase::reconcile() => $this->reconcileSeconds($workload),
                $phase === ScanPhase::mediaInfo() => $this->mediaInfoSeconds($plan, $workload, $serverWindow),
                // A pass that asks about every title fetches the database's titles in scope too.
                $phase->metadataProviderType() !== null => $plan->forces($phase)
                    ? $this->providerFetchSeconds(
                        $phase,
                        ($knownTitles[MediaKind::Series->value] ?? 0) + $workload->newSeriesTitles,
                        ($knownTitles[MediaKind::Movie->value] ?? 0) + $workload->newOtherTitles - $workload->newSeriesTitles,
                        true,
                    )
                    : $this->providerFetchSeconds($phase, $workload->newSeriesTitles, $workload->newOtherTitles - $workload->newSeriesTitles),
                // A walk finds out how many it owes, and the pass counts them before it reads one.
                $phase === ScanPhase::nfo() => 0.0,
                $phase->isLaneable() && isset($paces[$phase->value]) => $paces[$phase->value]->seconds(
                    $workload->newMusicArtists,
                    $workload->newMusicTitles,
                    $workload->newMusicTitles > 0,
                    $phase->scanWeights()->owedArtistListMicroseconds,
                ),
                $phase->isLaneable() => self::seconds($workload->newMusicTitles * $phase->scanWeights()->heldAlbumMicroseconds),
                $phase === ScanPhase::unlisted() => $workload->newFiles() * ($this->unitSeconds($phase) ?? 0.0),
                // A forced pass merges every title in scope, and until a source says what it changed
                // none counts as changed.
                $phase === ScanPhase::merge() => $this->mergeSeconds(
                    $workload->newTitles() + ($plan->forcesAny() ? array_sum($knownTitles) : 0),
                    0.0,
                    1.0,
                ),
                default => $workload->newTitles() * ($this->unitSeconds($phase) ?? 0.0),
            } + $this->fixedSeconds($phase, $plan);
        }

        return $estimates;
    }

    /**
     * Seconds the merge takes over `$titles` titles, `$changed` of them titles a source changed
     * this run, which hold `$filesPerTitle` files each on average. The merge reads a title no
     * source changed and leaves it, at {@see SettingsRegistry::SCAN_MERGE_TITLE_COST_MICROSECONDS},
     * and writes a changed title again with each of its files, at
     * {@see SettingsRegistry::SCAN_MERGE_CHANGED_TITLE_COST_MICROSECONDS} and
     * {@see SettingsRegistry::SCAN_MERGE_CHANGED_FILE_COST_MICROSECONDS} a file.
     */
    public function mergeSeconds(int $titles, float $changed, float $filesPerTitle): float
    {
        $titles = max(0, $titles);
        $changed = min((float) $titles, max(0.0, $changed));

        return self::seconds(
            ($titles - $changed) * SettingsRegistry::SCAN_MERGE_TITLE_COST_MICROSECONDS
            + $changed * (SettingsRegistry::SCAN_MERGE_CHANGED_TITLE_COST_MICROSECONDS + max(1.0, $filesPerTitle) * SettingsRegistry::SCAN_MERGE_CHANGED_FILE_COST_MICROSECONDS),
        );
    }

    /**
     * Seconds one counted unit of a phase costs, for a phase whose own count replaces its
     * estimate once it reports one, or null for a phase whose estimate stands.
     */
    public function unitSeconds(ScanPhase $phase): ?float
    {
        return match (true) {
            $phase === ScanPhase::companions() => self::seconds(SettingsRegistry::SCAN_COMPANION_TITLE_COST_MICROSECONDS),
            $phase === ScanPhase::nfo() => self::seconds(SettingsRegistry::SCAN_NFO_FILE_COST_MICROSECONDS),
            $phase === ScanPhase::unlisted() => self::seconds(SettingsRegistry::SCAN_UNLISTED_FILE_COST_MICROSECONDS),
            $phase === ScanPhase::merge() => self::seconds(SettingsRegistry::SCAN_MERGE_TITLE_COST_MICROSECONDS),
            $phase->metadataProviderType() !== null => self::seconds($phase->scanWeights()->titleMicroseconds),
            default => null,
        };
    }

    private static function seconds(int|float $microseconds): float
    {
        return $microseconds / 1_000_000;
    }

    private static function average(int $microseconds, int $files): float
    {
        return $files > 0 ? self::seconds($microseconds / $files) : 0.0;
    }
}
