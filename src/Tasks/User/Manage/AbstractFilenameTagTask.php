<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\Library\Release\ReleaseFactsParser;
use App\MediaManager\MediaManagerFileReaders;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\MediaManagerTitleTagger;
use App\MediaManager\MediaManagerTitleTaggers;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\RunTitles;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\StartsRunFromTitles;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\TaskOptionValidator;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;

/**
 * Puts a tag on a file's series or movie in Sonarr or Radarr. Add Release Group Tags tags the
 * release group Sonarr or Radarr records for the file, and Add Streaming Service Tags tags the
 * streaming service the file name gives. Each reads only the list it declares, so the other kind
 * never comes into it. Add Locking Tags extends this class for how it reads a title's tags, its
 * files, and the Opt-Out Tag, and works a title at a time with tags and release profiles of its own.
 *
 * The release group comes from Sonarr's or Radarr's own record of the file, which a library scan
 * keeps in `mediamanager_files`, because a group read from the file name can be wrong, and a
 * title Sonarr or Radarr does not hold cannot carry a tag anyway. A file whose stored record
 * holds no group, as a file imported a second before its import trigger started the run has,
 * is looked up in Sonarr or Radarr itself.
 */
abstract class AbstractFilenameTagTask extends AbstractBatchProcessor implements TaskOptionValidator, RunStartProcessorInterface
{
    use StartsRunFromTitles;

    /**
     * What Sonarr or Radarr answered this run for each title's files, keyed by the title's folder,
     * or by the file's folder when Tabularr knows no title for it, with null where it holds no
     * item for the title and false where it did not answer. A run asks once a title, so a
     * manager that does not answer costs one wait a title.
     *
     * @var array<string, array<string, string>|false|null>
     */
    private array $askedGroups = [];

    /**
     * The titles whose tags Sonarr or Radarr did not answer for this run, keyed as
     * `$askedGroups` is, so the title's later files fail without another wait.
     *
     * @var array<string, true>
     */
    private array $unansweredTags = [];

    /**
     * The media managers a file of this run already failed for, by name. The run's message names
     * each once, so only its first file is a warning, and the rest are in the task log.
     *
     * @var array<string, true>
     */
    private array $failedConnections = [];

    /**
     * The tags a dry run would leave on each title it would change, keyed as `$askedGroups` is.
     * A dry run writes nothing, so the title's later files read these in place of the tags Sonarr
     * or Radarr still holds, and a tag the run would add is counted once, as a real run adds it.
     *
     * @var array<string, list<string>>
     */
    private array $projectedTags = [];

    /** @var list<string> */
    public const array DEFAULT_TAG_LIST = [];

    /** A title the user tagged with this in Sonarr or Radarr is never auto-tagged. */
    public const string DEFAULT_OPT_OUT_TAG = 'dont-auto-tag';

    /**
     * Removing a tag a person may have set by hand is the riskier choice, so a title keeps every
     * listed tag it carries unless the run asks for the extra ones to go.
     */
    public const bool DEFAULT_REMOVE_DUPLICATES = false;

    /** The option of Add Release Group Tags that removes all but the first listed group tag. */
    public const string REMOVE_DUPLICATE_GROUPS = 'remove_duplicate_release_group_tags';

    /** The option of Add Streaming Service Tags that removes all but the first listed service tag. */
    public const string REMOVE_DUPLICATE_SERVICES = 'remove_duplicate_streaming_service_tags';

    #[SkipReason(when: 'No Sonarr or Radarr connection has a root folder over the file\'s path.', blocked: true)]
    protected const string NO_MEDIA_MANAGER = 'No media manager covers this title';

    #[SkipReason(when: 'The title carries the *Opt-Out Tag* in Sonarr or Radarr, compared without regard to case.')]
    protected const string OPTED_OUT = 'The title has the opt-out tag {tag}';

    #[SkipReason(when: 'Sonarr or Radarr answers the first tag change without applying it, as when it finds no title at the file\'s folder. Its answer follows the reason.', blocked: true)]
    protected const string TAG_NOT_TAKEN = 'The media manager did not take the tag change';

    /**
     * The failure of a file whose release group Sonarr or Radarr did not answer for, which a retry
     * can fix. The line after it names the connection.
     */
    private const string NO_ANSWER = 'The media manager did not answer when Tabularr asked for the release group of this file';

    /**
     * The failure of a file whose title's tags Sonarr or Radarr did not answer for, which a retry
     * can fix. Read as no tags, the title would pass over its Opt-Out Tag. The line after it names
     * the connection.
     */
    protected const string NO_TAGS_ANSWER = 'The media manager did not answer when Tabularr asked for the tags of this title';

    public function __construct(
        Config           $config,
        LoggerInterface  $logger,
        ResultHandler    $resultHandler,
        protected readonly MediaManagerPathRouter $router,
        private readonly MediaManagerTitleTaggers $taggers,
        protected readonly ReleaseFactsParser $releaseFactsParser,
        protected readonly TaskRunOptions $taskRunOptions,
        private readonly BatchLogPresenter $presenter,
        private readonly MediaManagerSatelliteRepository $mediaManagerFiles,
        private readonly MediaManagerFileReaders $fileReaders,
        private readonly StringUtils $stringUtils,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** Whether the task tags release groups, rather than streaming services. */
    abstract protected function tagsReleaseGroups(): bool;

    /**
     * Why a file Sonarr or Radarr records no release group for gets no tag, or null for a task that
     * reads something else. Each task declares its own reason, because its manual page lists every
     * reason the task and its parents declare.
     */
    protected function withoutReleaseGroup(string $filePath): ?TaskSkip
    {
        return null;
    }

    #[\Override]
    public function beforeBatch(BatchContext $batch): void
    {
        // This task reports per title, so the per-file banner stays off. Banner visibility
        // is per-run state, and the presenter resets it at every run start.
        $this->presenter->setShowItemPath(false);
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $filePath = $taskRunFile->getRealPath();
        $filename = basename($filePath);

        $this->logger->verbose("Processing file: " . LogText::name($filename));

        // Fetch the current tags once.
        $tagger = $this->tagger($filePath, 'getTags');
        if ($tagger === null) {
            return ItemResult::skipped(TaskSkip::of(self::NO_MEDIA_MANAGER));
        }
        $title = self::titleKey($taskRunFile);
        $currentTags = isset($this->unansweredTags[$title]) ? null : ($this->projectedTags[$title] ?? $tagger->tagLabels($filePath));
        if ($currentTags === null) {
            $this->unansweredTags[$title] = true;

            $connection = $this->router->connectionName($filePath);

            return Result::dependencyFailure(self::NO_TAGS_ANSWER . "\n" . $connection . ' gave no answer.', $this->failureLevel($connection));
        }

        $this->logger->debug(sprintf(
            'Current tags on title (%s): %s',
            CountFormatter::format(count($currentTags)),
            implode(', ', $currentTags) ?: '(none)',
        ));

        $optOutTag = $this->optOutTagAmong($currentTags);
        if ($optOutTag !== null) {
            return ItemResult::skipped(TaskSkip::of(self::OPTED_OUT, tag: $optOutTag), null);
        }

        // Deduplicate the task's own tags. When more than one listed tag is already on the
        // title, the one listed first is kept and the rest are removed. This is a repair step
        // for tags applied by hand or by a defect, and it does nothing under normal operation.
        $removedTags = [];
        if ($this->optionEnabled($this->tagsReleaseGroups() ? self::REMOVE_DUPLICATE_GROUPS : self::REMOVE_DUPLICATE_SERVICES, self::DEFAULT_REMOVE_DUPLICATES)) {
            $currentTags = $this->deduplicateTags($currentTags, $removedTags);
        }

        $releaseGroup = $this->tagsReleaseGroups() ? $this->recordedReleaseGroup($taskRunFile) : null;
        if ($releaseGroup === false) {
            $connection = $this->router->connectionName($filePath);

            return Result::dependencyFailure(self::NO_ANSWER . "\n" . $connection . ' gave no answer.', $this->failureLevel($connection));
        }
        $added = $this->tagsReleaseGroups()
            ? $this->processReleaseGroup($releaseGroup, $filePath, $currentTags)
            : $this->processStreamingService($this->releaseFactsParser->parse($filename, $this->streamingServices())->streamingService, $filePath, $currentTags);
        $addedTags = $added === null ? [] : [$added];

        $noGroup = $addedTags === [] && $removedTags === [] && $releaseGroup === null ? $this->withoutReleaseGroup($filePath) : null;
        if ($noGroup !== null) {
            return ItemResult::unchanged($noGroup);
        }
        if ($addedTags === [] && $removedTags === []) {
            $this->logger->verbose('No new tag was added for this title.');
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markEvaluated()->report($this->tagReport([], [], $currentTags, $filePath))->build(),
            );
        }

        // A dry run wrote nothing to Servarr, so it reports the projection rather than
        // facts. Recording a fact here would put a change into the durable event log that
        // never happened.
        if ($this->runOptions->isDryRun()) {
            $this->projectedTags[$title] = array_values(array_unique([...$currentTags, ...$addedTags]));

            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()->report($this->tagReport($addedTags, $removedTags, $currentTags, $filePath))->build(),
            );
        }

        $builder = new ProcessOutcomeBuilder();
        $accepted = ['removeTag' => [], 'addTag' => []];
        foreach (['removeTag' => $removedTags, 'addTag' => $addedTags] as $operation => $tags) {
            foreach ($tags as $tag) {
                $result = ($operation === 'addTag' ? $tagger->addTag($filePath, $tag) : $tagger->removeTag($filePath, $tag))
                    ->log($this->resultHandler, __METHOD__);
                if ($result->isFailure()) {
                    if ($accepted['removeTag'] === [] && $accepted['addTag'] === []) {
                        return Result::commandFailure('Could not update the tags')->withCause($result);
                    }
                    return $this->partialTagFailure($result, $builder, $accepted['addTag'], $accepted['removeTag'], $tag, $operation === 'addTag');
                }
                if (!$result->getValue()) {
                    if ($accepted['removeTag'] === [] && $accepted['addTag'] === []) {
                        return ItemResult::skipped(TaskSkip::of(self::TAG_NOT_TAKEN)->withDetail(FileReportDetail::output($result->getMessage())));
                    }
                    return $this->partialTagFailure($result, $builder, $accepted['addTag'], $accepted['removeTag'], $tag, $operation === 'addTag');
                }
                $accepted[$operation][] = $tag;
                $builder->recordMetadataChange($operation === 'addTag'
                    ? MetadataChangeFact::mediaManagerTagAdded($tag)
                    : MetadataChangeFact::mediaManagerTagRemoved($tag));
            }
        }
        $this->logger->info('Updated the tags for ' . LogText::path($filePath) . '.');

        // The tags are the change. They leave the file's bytes untouched, so there is no
        // FileReplacement to show for it. The facts above are this item's evidence, and
        // without them a run that pinned two tags reports "1 file processed", which is
        // indistinguishable from a no-op.
        return Result::successWithObject($builder->report($this->tagReport($addedTags, $removedTags, $currentTags, $filePath))->build());
    }

    /**
     * The Opt-Out Tag of the run in lowercase, when the title carries it, else null.
     *
     * @param list<string> $currentTags
     */
    protected function optOutTagAmong(array $currentTags): ?string
    {
        $optOutTag = strtolower(trim(Cast::toString(
            $this->taskRunOptions->get('opt_out_tag', self::DEFAULT_OPT_OUT_TAG),
            self::DEFAULT_OPT_OUT_TAG,
        )));
        if ($optOutTag === '' || !in_array($optOutTag, array_map(strtolower(...), $currentTags), true)) {
            return null;
        }
        $this->logger->verbose("Found '" . $optOutTag . "'. The title is skipped.");

        return $optOutTag;
    }

    /**
     * The failed outcome of a tag update that stopped after an accepted change. It lists the
     * accepted tags and the one that was not applied.
     *
     * @param Result<bool> $result
     * @param list<string> $added
     * @param list<string> $removed
     * @return Result<ProcessOutcome>
     */
    private function partialTagFailure(Result $result, ProcessOutcomeBuilder $builder, array $added, array $removed, string $tag, bool $adding): Result
    {
        $failure = Result::commandFailure('Could not update the tags')->withCause($result)
            ->log($this->resultHandler, __METHOD__);
        $report = FileReport::failure($failure);
        foreach ($this->tagRows($added, $removed, []) as $row) {
            $report = $report->withDetail($row);
        }
        $report = $report->withDetail(FileReportDetail::tags($adding ? 'Not added' : 'Not removed', [['text' => $tag]], FileReportTagTone::Fact));

        return Result::successWithObject($builder->markFailed()->report($report)->build());
    }

    /**
     * The release group Sonarr or Radarr records for the file, null when it records none or
     * does not track the file, or false when it did not answer. A run of library files names each
     * file's row, and a file a run reached by path alone is looked up by it. When Tabularr's
     * stored copy holds no group for the file, as for a file the media manager imported a second
     * before its import trigger started this run, the media manager is asked for the title's
     * files, once a run.
     */
    private function recordedReleaseGroup(TaskRunFile $file): string|false|null
    {
        $path = $file->getRealPath();
        $mediaFileId = $file->getMediaFileId();
        if ($mediaFileId === null || $mediaFileId < 1) {
            $found = $this->mediaManagerFiles->findMediaFileIdByPath($path)->log($this->resultHandler, __METHOD__);
            $mediaFileId = $found->isSuccess() ? $found->getValue() : 0;
        }
        $stored = $mediaFileId > 0 ? trim($this->mediaManagerFiles->findFileByMediaFileId($mediaFileId)->releaseGroup ?? '') : '';
        if ($stored !== '') {
            return $stored;
        }

        $recordedGroups = $this->titleFiles($file);
        if ($recordedGroups === false) {
            return false;
        }
        foreach ($recordedGroups ?? [] as $recordedPath => $group) {
            if (self::namesFile((string) $recordedPath, $path)) {
                $this->logger->verbose(sprintf(
                    'Tabularr holds no release group for the file yet, so %s was asked, and it records "%s".',
                    $this->router->connectionName($path),
                    $group,
                ));

                return $group === '' ? null : $group;
            }
        }

        return null;
    }

    /**
     * The release group Sonarr or Radarr records for each file of the file's title by the file's
     * path, asked for once a title in a run. The answers other than a list are those of
     * {@see askedReleaseGroups()}.
     *
     * @return array<string, string>|false|null
     */
    protected function titleFiles(TaskRunFile $file): array|false|null
    {
        $title = self::titleKey($file);
        if (!array_key_exists($title, $this->askedGroups)) {
            $this->askedGroups[$title] = $this->askedReleaseGroups($title, $file->getRealPath());
        }

        return $this->askedGroups[$title];
    }

    /**
     * The release group Sonarr or Radarr records for each file of the title, null when it holds
     * no item for the title, or false when it did not answer. Its file list answers null for both
     * of the last two, so the paths of the title's files, whose answer tells a title it does not
     * hold from a request that got no answer, are asked for only then.
     *
     * @return array<string, string>|false|null
     */
    private function askedReleaseGroups(string $title, string $path): array|false|null
    {
        $reader = $this->router->serviceFor($this->fileReaders, $path, 'getFilesByTitlePath');
        $groups = $reader?->fileReleaseGroups($path);
        if ($reader === null || $groups !== null) {
            return $groups;
        }
        $known = $reader->knownFilePaths($title)->log($this->resultHandler, __METHOD__);

        // A folder with no external id is refused as an invalid argument, which is no lost request.
        return $known->isFailure() && !$known->isInvalidArgumentFailure() ? false : null;
    }

    /** Each run asks Sonarr or Radarr afresh. */
    #[\Override]
    public function beforeRunOfTitles(RunTitles $titles, ?\Closure $report = null): void
    {
        $this->askedGroups = [];
        $this->unansweredTags = [];
        $this->projectedTags = [];
        $this->failedConnections = [];
    }

    /** A warning for the first file a media manager failed in this run, and debug for the rest. */
    protected function failureLevel(string $connectionName): LogLevel
    {
        $first = !isset($this->failedConnections[$connectionName]);
        $this->failedConnections[$connectionName] = true;

        return $first ? LogLevel::Warning : LogLevel::Debug;
    }

    /** The key of the file's title in this run: the title's folder, or the file's folder when Tabularr knows no title for it. */
    protected static function titleKey(TaskRunFile $file): string
    {
        return $file->getTitlePath() ?? dirname($file->getRealPath());
    }

    /**
     * Whether the path the media manager records names the file at `$path`: a path relative to
     * the title folder that ends the file's path, or a full path with the file's name, because
     * the media manager's full path is its own and can differ from this machine's before the name.
     */
    private static function namesFile(string $recordedPath, string $path): bool
    {
        $recorded = PathNormalizer::toUnix($recordedPath);
        $local = PathNormalizer::toUnix($path);
        if (str_starts_with($recorded, '/') || preg_match('~^[A-Za-z]:/~', $recorded) === 1) {
            return basename($recorded) === basename($local);
        }

        return str_ends_with($local, '/' . ltrim($recorded, '/'));
    }

    /**
     * Keeps the task's own tag that comes first in its list, Release Groups to Tag or Streaming
     * Services to Tag, and removes the other listed ones when the title carries more than one. It
     * returns the updated tag list.
     *
     * @param list<string> $currentTags The labels on the title.
     * @param list<string> $removedTags Out-param: labels removed (or, on a dry run, that would be).
     * @return list<string>
     */
    private function deduplicateTags(array $currentTags, array &$removedTags = []): array
    {
        $kind = $this->tagsReleaseGroups() ? 'release group' : 'streaming service';
        $listed = $this->tagsReleaseGroups() ? $this->releaseGroups() : array_values(array_unique(array_map(static fn(string $service): string => strtolower(trim($service)), $this->streamingServices())));

        $carried = array_map(strtolower(...), $currentTags);
        $found = array_values(array_filter($listed, static fn(string $tag): bool => in_array($tag, $carried, true)));

        if (count($found) <= 1) {
            $this->logger->debug(sprintf(
                'The title carries %s of the listed %s tags (%s), so no tag is a duplicate.',
                CountFormatter::format(count($found)),
                $kind,
                implode(', ', $found) ?: 'none',
            ));
            return $currentTags;
        }

        // Keep the first one and remove the rest.
        $keep = $found[0];
        $toRemove = array_slice($found, 1);

        $this->logger->info(sprintf(
            'Found %s %s tags on title: [%s]. Keeping "%s", removing: [%s].',
            CountFormatter::format(count($found)),
            $kind,
            implode(', ', $found),
            $keep,
            implode(', ', $toRemove),
        ));

        foreach ($toRemove as $tagLabel) {
            if ($this->runOptions->isDryRun()) {
                $this->logger->info("Dry run: would remove duplicate tag '" . LogText::name($tagLabel) . "'.");
                $removedTags[] = $tagLabel;
                continue;
            }
            $this->logger->verbose("Removing duplicate tag: '" . LogText::name($tagLabel) . "'");

            $removedTags[] = $tagLabel;
        }

        // Rebuild currentTags without the removed labels, so everything downstream sees a
        // clean state.
        $removeSet = array_flip($toRemove);
        return array_values(array_filter(
            $currentTags,
            static fn(string $t): bool => !isset($removeSet[strtolower($t)]),
        ));
    }

    /**
     * @param list<string> $currentTags
     * @return string|null The tag added (or, on a dry run, that would be); null when none was.
     */
    private function processReleaseGroup(?string $releaseGroup, string $filePath, array $currentTags): ?string
    {
        $releaseGroups = $this->releaseGroups();

        if ($releaseGroup === null) {
            return null;
        }

        $tagToAdd = $this->stringUtils->toSlug('-' . $releaseGroup);

        if (!in_array($tagToAdd, $releaseGroups, true)) {
            $this->logger->debug("Release group '$tagToAdd' not in allowed list (" . implode(', ', $releaseGroups) . ").");
            return null;
        }

        $this->logger->verbose("Release group '$tagToAdd' is in the allowed list.");

        if ($this->hasConflictingLockingTag($currentTags, $releaseGroups, $tagToAdd)) {
            $this->logger->verbose("Title already has a different release group locking tag. Skipping '$tagToAdd'.");
            return null;
        }

        return $this->addTagIfNotExists($filePath, $tagToAdd, 'release group', $currentTags);
    }

    /**
     * @param list<string> $currentTags
     * @return string|null The tag added (or, on a dry run, that would be); null when none was.
     */
    private function processStreamingService(?string $service, string $filePath, array $currentTags): ?string
    {
        $streamingServices = $this->streamingServices();

        if ($service === null) {
            return null;
        }

        $tagToAdd = strtolower($service);

        if (!in_array($tagToAdd, $streamingServices, true)) {
            $this->logger->debug("Streaming service '$tagToAdd' not in allowed list.");
            return null;
        }

        $this->logger->verbose("Streaming service '$tagToAdd' is in the allowed list.");

        if ($this->hasConflictingLockingTag($currentTags, $streamingServices, $tagToAdd)) {
            $this->logger->verbose("Title already has a different streaming service tag. Skipping '$tagToAdd'.");
            return null;
        }

        return $this->addTagIfNotExists($filePath, $tagToAdd, 'streaming service', $currentTags);
    }

    /** @param list<string> $currentTags
     * @param string[] $allowedList
     */
    private function hasConflictingLockingTag(array $currentTags, array $allowedList, string $tagToAdd): bool
    {
        foreach ($currentTags as $tag) {
            $existing = strtolower($tag);
            if (in_array($existing, $allowedList, true) && $existing !== $tagToAdd) {
                $this->logger->debug(sprintf(
                    'Conflict: existing tag "%s" is in the allowed list and differs from "%s".',
                    $existing,
                    $tagToAdd,
                ));
                return true;
            }
        }
        $this->logger->debug(sprintf('No conflicting locking tag found for "%s".', $tagToAdd));
        return false;
    }

    /**
     * Plans a missing tag for the caller to apply and record after acceptance.
     * @param list<string> $currentTags
     */
    private function addTagIfNotExists(string $filePath, string $tagToAdd, string $type, array $currentTags): ?string
    {
        foreach ($currentTags as $tag) {
            if (strtolower($tag) === $tagToAdd) {
                $this->logger->debug("Tag '$tagToAdd' already exists on the title, so it is skipped.");
                return null;
            }
        }

        $this->logger->verbose("Adding $type tag: '$tagToAdd'");

        if ($this->runOptions->isDryRun()) {
            $this->logger->info("Dry run: would add tag '$tagToAdd'");
            return $tagToAdd; // Reported as a projection by the caller, never as a fact.
        }

        return $tagToAdd;
    }

    /**
     * The tagger of the media manager that covers the file, looked up for each call. `$operation`
     * names the call in the debug line for a file no media manager covers.
     */
    protected function tagger(string $filePath, string $operation): ?MediaManagerTitleTagger
    {
        return $this->router->serviceFor($this->taggers, $filePath, $operation);
    }

    /**
     * The accepted tags, or the same projection on a dry run.
     *
     * @param list<string> $added
     * @param list<string> $removed
     * @param list<string> $kept
     */
    private function tagReport(array $added, array $removed, array $kept, string $path): FileReport
    {
        $allowed = $this->tagsReleaseGroups() ? $this->releaseGroups() : $this->streamingServices();
        $kept = array_values(array_filter($kept, static fn(string $tag): bool => in_array(strtolower($tag), $allowed, true)));
        $name = $this->router->connectionName($path);
        $dry = $this->runOptions->isDryRun();
        $summary = $kept === [] ? 'No tag applies to this file' : 'The title already has its tag';
        if ($added !== []) {
            $summary = ($dry ? 'Would add ' : 'Added ') . CountFormatter::withNoun(count($added), 'tag', 'tags') . ' in ' . $name;
        } elseif ($removed !== []) {
            $summary = ($dry ? 'Would remove ' : 'Removed ') . CountFormatter::withNoun(count($removed), 'duplicate tag', 'duplicate tags') . ' in ' . $name;
        }
        $report = FileReport::summary($summary);
        foreach ($this->tagRows($added, $removed, $kept) as $row) {
            $report = $report->withDetail($row);
        }
        return $report;
    }

    /**
     * The tag rows shared by complete and partial tag updates.
     *
     * @param list<string> $added
     * @param list<string> $removed
     * @param list<string> $kept
     * @return list<FileReportDetail>
     */
    private function tagRows(array $added, array $removed, array $kept): array
    {
        $rows = [];
        foreach ([['Added', $added, FileReportTagTone::Added], ['Removed', $removed, FileReportTagTone::Removed], ['Tags', $added === [] && $removed === [] ? $kept : [], FileReportTagTone::Kept]] as [$label, $tags, $tone]) {
            if ($tags !== []) {
                $rows[] = FileReportDetail::tags($label, array_map(static fn(string $tag): array => ['text' => $tag], $tags), $tone);
            }
        }
        return $rows;
    }

    private function optionEnabled(string $key, bool $default): bool
    {
        return Cast::toBool($this->taskRunOptions->get($key, $default), $default);
    }

    /** @return list<string> */
    private function streamingServices(): array
    {
        return $this->taskRunOptions->getStringList('streaming_services', self::DEFAULT_TAG_LIST);
    }

    /**
     * The listed release groups as tags, in their listed order and in lowercase, each with the
     * leading hyphen every comparison in this task expects. An entry typed without it gains it here.
     * A tag holds only letters, digits, and hyphens, so the group `E.N.D` is the tag `-e-n-d`, as
     * Sonarr and Radarr answer it, and a group with none of them has no tag.
     *
     * @return list<string>
     */
    private function releaseGroups(): array
    {
        $groups = $this->taskRunOptions->getStringList('release_groups', self::DEFAULT_TAG_LIST);

        $normalized = [];
        foreach ($groups as $group) {
            $group = trim($group);
            $tag = $this->stringUtils->toSlug(str_starts_with($group, '-') ? $group : '-' . $group);
            if ($tag !== '-' && !in_array($tag, $normalized, true)) {
                $normalized[] = $tag;
            }
        }

        return $normalized;
    }
}
