<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Library\Merge\MediaTitleOwedMerges;
use App\MetadataProvider\Calibration\CalibrationAnswerRepository;
use App\MetadataProvider\Calibration\CalibrationRunRepository;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderEpisodeRepository;
use App\MetadataProvider\Repositories\MetadataProviderMatchRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;

/**
 * Deletes every metadata provider title, season and episode row last fetched more than
 * {@see SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS} ago, for any connection, enabled or not,
 * with the names that connection wrote, and merges the titles again.
 *
 * TMDB's API terms forbid keeping its data for more than six months. The daily refresh keeps an
 * answering provider's rows younger than that, and this removes what a disabled connection or a
 * provider that stopped answering left behind. The merge runs so no canonical column keeps a value
 * only the deleted rows supplied. Each delete owes its titles that merge in its own transaction,
 * so a sweep stopped between the two, or a merge that failed, leaves the debt, and the next sweep
 * or scan repays it first. Confirmed matches and chosen orders stay, because they are the user's
 * decisions.
 *
 * Metadata Matches candidates and the matcher calibration's answers and results hold provider data
 * too, so an attempt in review made before the same cutoff goes with its candidates, and the
 * title is searched again by the next pass that searches. Calibration answers fetched and runs
 * started before it go as well, and so does a conversion absence no pass reads any more.
 */
class MetadataProviderExpiry
{
    public function __construct(
        private readonly MetadataProviderTitleRepository $rows,
        private readonly MetadataProviderEpisodeRepository $episodes,
        private readonly MediaTitleOwedMerges $owedMerges,
        private readonly MetadataProviderMatchRepository $matches,
        private readonly CalibrationAnswerRepository $calibrationAnswers,
        private readonly CalibrationRunRepository $calibrationRuns,
        private readonly MetadataProviderConversionAbsenceRepository $conversionAbsences,
        private readonly EpisodeOrderRepository $episodeOrders,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return Result<int> titles whose provider data was deleted */
    public function run(): Result
    {
        $cutoff = DbClock::fromTimestamp((int) DbClock::parse(DbClock::now()) - SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS * 86400);
        $repaid = $this->owedMerges->repay();
        if ($repaid->isFailure()) {
            return $repaid;
        }

        $titles = [];
        foreach ([$this->rows->deleteFetchedBefore(...), $this->episodes->deleteFetchedBefore(...)] as $delete) {
            do {
                $batch = $delete($cutoff, SettingsRegistry::METADATA_PROVIDER_TITLE_CHUNK);
                if ($batch->isFailure()) {
                    return $batch;
                }
                $titleIds = $batch->getValue();
                $merged = $this->owedMerges->repay();
                if ($merged->isFailure()) {
                    return $merged;
                }
                $titles += array_fill_keys($titleIds, true);
            } while ($titleIds !== []);
        }

        $review = $this->matches->deleteReviewBefore($cutoff);
        if ($review->isFailure()) {
            return $review;
        }
        if ($review->getValue() > 0) {
            $this->logger->info(sprintf(
                NameMark::fromStars('Deleted %s waiting in *Metadata Matches* since more than %d days ago, to be searched again.'),
                CountFormatter::withNoun($review->getValue(), 'title', 'titles'),
                SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS,
            ), LogCategory::forClass(self::class));
        }
        foreach ([$this->episodeOrders->deleteFetchedBefore($cutoff), $this->calibrationAnswers->deleteExpired(), $this->calibrationRuns->deleteStartedBefore($cutoff), $this->conversionAbsences->deleteAskedBefore($cutoff)] as $deleted) {
            if ($deleted->isFailure()) {
                return $deleted;
            }
        }

        if ($titles !== []) {
            $this->logger->info(sprintf(
                'Deleted the metadata provider data of %s, fetched more than %d days ago.',
                CountFormatter::withNoun(count($titles), 'title', 'titles'),
                SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS,
            ), LogCategory::forClass(self::class));
        }

        return Result::successWithInt(count($titles), 'Expired metadata provider data deleted.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
