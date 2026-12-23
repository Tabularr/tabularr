<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MediaTitleOwedMerges;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Merge\ScanOwedMergeRepository;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Housekeeping\NfoRowSweeper;
use Override;

/**
 * Re-materializes every canonical `media_titles`, `media_entries` and `media_volumes`
 * column under the current `metadata.source_precedence`, in a background subprocess.
 *
 * It is launched when the user reorders the metadata priority list and when a library path stops
 * reading its NFO files, whose rows {@see NfoRowSweeper} deletes first. It repays the merges titles
 * are owed first, through {@see MediaTitleOwedMerges}.
 *
 * A connection turned on or off, on the Connections page, by Setup, by a settings file import, or by
 * a restore, owes a merge of only the titles it holds, so it launches a run with
 * {@see OWED_ONLY} on, which repays those merges once and merges no other title. On a library of
 * such titles of a large library a whole run merged them twice and took 85 to 108 seconds. It dates no file:
 * the files of a media server turned on or off take their File Added date from
 * {@see RebuildFileAddedDatesSystemTask}, which the same change queues first. The merge is purely
 * local, makes no API calls and is idempotent, so it is safe to re-run and safe to skip
 * when one already waits in the queue. It walks the whole library, which is why it is a task rather
 * than a web request. See {@see \App\Web\Services\RebuildTitleMetadataTaskLauncher} for the
 * session-lock freeze that made the inline version unusable.
 *
 * It takes no target paths. Precedence is a library-wide setting, so a scoped re-merge
 * would leave the rest of the library materialized under the old order, and canonical
 * columns that disagree with each other are worse than a slow rebuild.
 *
 * A merge that changed a title tells open pages, which read their rows again.
 *
 * A whole-library merge also repays every scan that died owing one, so it settles the debts
 * it read before it started. See {@see ScanOwedMergeRepository}.
 */
class RebuildTitleMetadataSystemTask implements ExecutableTask
{
    /** The option that limits a run to the titles owed a merge. */
    public const string OWED_ONLY = 'owed_only';

    public function __construct(
        private readonly MetadataMergeService     $metadataMergeService,
        private readonly MetadataSourcePrecedence $precedence,
        private readonly LoggerInterface          $logger,
        private readonly ScanOwedMergeRepository $scanOwedMergeRepository,
        private readonly MercurePublisher $mercure,
        private readonly ResultHandler $resultHandler,
        private readonly NfoRowSweeper $nfoRowSweeper,
        private readonly MediaTitleOwedMerges $owedMerges,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $order = implode(', ', array_map(
            static fn(MetadataSource $source): string => $source->label(),
            $this->precedence->resolve(),
        ));

        if (Cast::toBool($context->getConfig()[self::OWED_ONLY] ?? SettingsRegistry::SYSTEM_REBUILD_TITLE_METADATA_OWED_ONLY)) {
            return $this->repayOwed($order, $reporter);
        }

        $this->logger->verbose('Re-merging canonical metadata under: ' . $order, LogCategory::forClass(self::class));
        $reporter->emit('running', 5, 'Every title takes its details again in the order ' . $order . '.', null, 'info');

        $swept = $this->nfoRowSweeper->run();
        if ($swept->isFailure()) {
            $this->logger->warning('What NFO files gave could not be cleared: ' . $swept->getMessage(), LogCategory::forClass(self::class));
        }

        // A title owed a merge, because a metadata provider connection was turned on or off or a
        // source's data went, is merged and settled first, so its debt does not wait for the next scan.
        $repaid = $this->owedMerges->repay();
        if ($repaid->isFailure()) {
            $this->logger->warning('The titles owed a merge could not all be merged first: ' . $repaid->getMessage(), LogCategory::forClass(self::class));
        }

        // Read before the merge starts, so a debt recorded while it runs is left for a later
        // merge that reads after that scan's satellite writes.
        $abandonedDebts = $this->scanOwedMergeRepository->findAbandoned($context->getJobId());

        $mergeResult = $this->metadataMergeService->mergeAll();
        if ($mergeResult->isFailure()) {
            $reporter->emit('failed', 0, FailedRunLine::of('Rebuilding the title metadata', 'the titles keep the metadata they had', 'Rebuild Title Metadata', $mergeResult), null, 'error');
            return $mergeResult;
        }

        if ($abandonedDebts->isSuccess() && $abandonedDebts->getValue() !== []) {
            $settled = $this->scanOwedMergeRepository->settle($abandonedDebts->getValue());
            if ($settled->isFailure()) {
                $this->logger->warning('Owed merges could not be settled: ' . $settled->getMessage(), LogCategory::forClass(self::class));
            }
        }

        if ($mergeResult->getValue() > 0) {
            $this->mercure->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forCatalog())->log($this->resultHandler, __METHOD__);
        }

        // The order is a list of every source, which the progress line above names, so the
        // closing line, which names at most three of a list, leaves it to Metadata Priority.
        // The titles changed are the run's count, which the results bar shows.
        $outcome = new SystemTaskOutcome(NameMark::fromStars('The details were taken again in the order of *Metadata Priority*.'), $mergeResult->getValue() > 0, count: SystemTaskCount::all($mergeResult->getValue(), 'title', 'titles', 'changed'));
        $message = $outcome->terminalMessage();

        $this->logger->debug($message, LogCategory::forClass(self::class));

        return Result::successWithObject(
            $outcome,
            $message,
            $mergeResult->getValue() > 0 ? LogLevel::Info : LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Merges only the titles owed a merge, once each, which is what a connection turned on or off
     * needs, and tells open pages when it merged any.
     *
     * @return Result<TaskOutcome|null>
     */
    private function repayOwed(string $order, TaskProgressReporter $reporter): Result
    {
        $reporter->emit('running', 5, 'Merging again the titles waiting for a merge, under ' . $order . '.', null, 'info');
        $repaid = $this->owedMerges->repay(static function (int $titles) use ($reporter, $order): bool {
            $reporter->emit('running', 50, sprintf('Merged %s waiting for a merge under %s.', CountFormatter::withNoun($titles, 'title', 'titles'), $order), null, 'info');

            return !$reporter->isCancelRequested();
        });
        if ($repaid->isFailure()) {
            $reporter->emit('failed', 0, FailedRunLine::of('Merging the titles waiting for a merge', 'some of them still wait', 'Rebuild Title Metadata', $repaid), null, 'error');

            return $repaid;
        }
        if ($repaid->getValue() > 0) {
            $this->mercure->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forCatalog())->log($this->resultHandler, __METHOD__);
        }
        // The titles merged are the run's count, which the results bar shows.
        $outcome = new SystemTaskOutcome($repaid->getValue() === 0 ? '' : 'The merge took the details in the order ' . $order . '.', $repaid->getValue() > 0, count: SystemTaskCount::all($repaid->getValue(), 'title', 'titles', 'merged again'));

        return Result::successWithObject($outcome, $outcome->terminalMessage(), $repaid->getValue() > 0 ? LogLevel::Info : LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
