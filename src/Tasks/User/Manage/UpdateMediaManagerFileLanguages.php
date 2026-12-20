<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\SameFileOnDisk;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaManager\MediaManagerFileLanguageEditors;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\Models\MediaManagerLanguageFile;
use App\MediaProcessing\Metadata\Analyzers\MediaInfoAnalyzer;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Logging\BatchLogPresenter;

#[ReadsConnections(through: [ConnectionRunWatch::class], one: 'its file languages were not updated', many: 'their file languages were not updated')]
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Metadata,
    changeVerb   : 'updated',
    key          : '1d5e6e3f',
    label        : 'Set Audio Languages in Media Manager',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    changesConnectedApps : true,
    description  : 'The audio languages Sonarr or Radarr lists for each file are set to the ones MediaInfo reads.',
    icon         : 'fa-globe',
    category     : 'connections',
    defaults     : [
        'check_file_use'          => false,
        'include_extensions'      => ['@video', '@disc'],
        'allow_partial_languages' => self::DEFAULT_ALLOW_PARTIAL_LANGUAGES,
    ],
    optionsSchema: [
        [
            'key'         => 'allow_partial_languages',
            'type'        => 'checkbox',
            'label'       => 'Allow Partial Language Updates',
            'description' => 'A file with an audio language Sonarr or Radarr has no name for is updated with the languages it does name. When this is off, such a file is left unchanged.',
        ],
    ],
    mutatesFiles : false,
    deprecated   : 'Sonarr and Radarr keep a hand-set language, and no request hands it back to the file.',
    requiredConnections: [ConnectionRole::MediaManager],
    connectionKinds: [MediaKind::Series, MediaKind::Movie],
    toolsFor: [
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
)]
class UpdateMediaManagerFileLanguages extends AbstractBatchProcessor
{
    /** A partial language list would drop a language the file really has from Sonarr's record. */
    public const bool DEFAULT_ALLOW_PARTIAL_LANGUAGES = false;

    #[SkipReason(when: 'The file is outside the title its batch read. A run in title batches, the task\'s default, never gives it.')]
    private const string NOT_IN_UPDATE = 'Not part of the language update';

    #[SkipReason(when: 'Sonarr or Radarr knows the title but has no file in it, as before its first import.', blocked: true)]
    private const string NO_FILE_RECORDS = '{manager} has no file records for this title';

    #[SkipReason(when: 'The file\'s MediaInfo lists no audio track with a language.', blocked: true)]
    private const string NO_AUDIO_LANGUAGES = 'The MediaInfo has no audio languages';

    #[SkipReason(when: 'Sonarr or Radarr has a name for none of the file\'s audio languages, so there is nothing to set.', blocked: true)]
    private const string NO_NAMEABLE_LANGUAGE = '{manager} has no name for {languages}';

    #[SkipReason(when: 'Sonarr or Radarr has a name for some of the file\'s audio languages but not all, the record lacks one it can name, and *Allow Partial Language Updates* is off.')]
    private const string PARTIAL_REFUSED = '{manager} has no name for {languages}, so nothing is set while *Allow Partial Language Updates* is off';

    public function __construct(
        Config                $config,
        LoggerInterface       $logger,
        ResultHandler         $resultHandler,
        private readonly TitlePathResolver     $titlePathResolver,
        private readonly MediaManagerPathRouter          $router,
        private readonly MediaManagerFileLanguageEditors $editors,
        private readonly MediaInfoService      $mediainfoService,
        private readonly MediaInfoAnalyzer     $mediaInfoAnalyzer,
        private readonly DisplayUtils          $displayUtils,
        private readonly BatchLogPresenter     $presenter,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly LanguageUtils $languageUtils,
        /** The run's watch of its connections. Optional for the tests that build the task without one, and the container names it. */
        private readonly ?ConnectionRunWatch $runWatch = null,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    /**
     * Returns the per-file decision prepared for this title.
     *
     * @return Result<ProcessOutcome>
     */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $outcome = $this->getCurrentBatchContext()->getOutcome($taskRunFile);
        return $outcome === null
            ? ItemResult::skipped(TaskSkip::of(self::NOT_IN_UPDATE), null)
            : Result::successWithObject($outcome);
    }

    #[\Override]
    public function beforeBatch(BatchContext $batch): void
    {
        // This task reports per title, so the per-file banner stays off. Banner visibility
        // is per-run state, and the presenter resets it at every run start.
        $this->presenter->setShowItemPath(false);

        $taskRunFiles = $batch->getTaskRunFiles();
        if ($taskRunFiles === []) {
            return;
        }

        $titlePath = $this->titlePathResolver->getTitlePath($taskRunFiles[0]->getRealPath());
        $name = $this->router->connectionName($titlePath);
        $managerKey = $this->router->connectionKey($titlePath);
        $editor = $this->router->serviceFor($this->editors, $titlePath, 'getFilesByTitlePath');
        $servarrFiles = $editor?->languageFiles($titlePath);
        if ($editor === null || $servarrFiles === null) {
            $report = FileReport::summary($editor === null ? 'No media manager owns this title' : $name . ' returned no files for this title')
                ->causedByConnection($editor !== null && $this->runWatch?->couldNotRead($managerKey) === true);
            foreach ($taskRunFiles as $mi) {
                $batch->setOutcome($mi, ProcessOutcome::failed()->withReport($report));
            }
            return;
        }

        if ($servarrFiles === []) {
            $this->logger->info('No ARR file records found for title path: ' . LogText::path($titlePath));
            foreach ($taskRunFiles as $mi) {
                $batch->setOutcome($mi, ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_FILE_RECORDS, manager: $name)));
            }
            return;
        }

        $matched = $this->matchArrFiles($servarrFiles, $titlePath, $taskRunFiles);
        $changes = [];
        $languagesByFileId = [];
        $vocabulary = null;
        $vocabularyRead = false;

        /** @var array<int, TaskRunFile> $pendingItemsByFileId */
        $pendingItemsByFileId = [];

        foreach ($taskRunFiles as $taskRunFile) {
            $servarrFile = $matched[$taskRunFile->getRealPath()] ?? null;
            if ($servarrFile === null) {
                $this->logger->verbose(['Skipping: no ARR file record matched:', $taskRunFile->getRealPath()]);
                $batch->setOutcome($taskRunFile, ProcessOutcome::failed()->withReport(FileReport::summary($name . ' has no record of this file')));
                continue;
            }

            $mediainfoResult = $this->mediainfoService->getMediaInfoWithInMemoryFallback($taskRunFile)
                ->log($this->resultHandler, __METHOD__);
            if ($mediainfoResult->isFailure()) {
                $batch->setOutcome($taskRunFile, ProcessOutcome::failed()->withReport(FileReport::summary('Could not read the MediaInfo')->withDetail(FileReportDetail::output($mediainfoResult->getMessage()))));
                continue;
            }

            $mediaInfoLanguages = $this->mediaInfoAnalyzer->getAudioLanguages($mediainfoResult->getValue());
            $servarrLanguages = $servarrFile->languages;

            if ($this->languagesMatch($mediaInfoLanguages, $servarrLanguages)) {
                $this->logger->verbose('No updates needed.');
                $batch->setOutcome($taskRunFile, ProcessOutcome::evaluated()->withReport(FileReport::summary($name . ' already has ' . $this->languageNames($mediaInfoLanguages))));
                continue;
            }

            if ($mediaInfoLanguages === []) {
                $this->logger->warning(['Skipping: MediaInfo did not return any audio languages for:', $taskRunFile->getRealPath()]);
                $batch->setOutcome($taskRunFile, ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_AUDIO_LANGUAGES)));
                continue;
            }

            // Read once per title, and only when a file needs a change.
            if (!$vocabularyRead) {
                $vocabulary = $editor->languageVocabulary($titlePath);
                $vocabularyRead = true;
            }
            if ($vocabulary === null) {
                $batch->setOutcome($taskRunFile, ProcessOutcome::failed()->withReport(FileReport::summary($name . ' did not list the languages it names')
                    ->causedByConnection($this->runWatch?->couldNotRead($managerKey) === true)));
                continue;
            }

            $payloadLanguages = $vocabulary->nameable(array_values($mediaInfoLanguages));
            $unmapped = $vocabulary->unnameable(array_values($mediaInfoLanguages));
            $allowPartial = Cast::toBool(
                $this->taskRunOptions->get('allow_partial_languages', self::DEFAULT_ALLOW_PARTIAL_LANGUAGES),
                self::DEFAULT_ALLOW_PARTIAL_LANGUAGES,
            );
            // A record that already holds every language the media manager can name is up to
            // date whatever Allow Partial Language Updates says, so the option is named only
            // when it keeps a record from changing.
            $partialRefused = $unmapped !== [] && !$allowPartial
                && !$this->languagesMatch($payloadLanguages, $servarrLanguages);
            if ($payloadLanguages === [] || $partialRefused) {
                $this->logger->warning(
                    ['Skipping: one or more MediaInfo languages could not be mapped to ARR for:', $taskRunFile->getRealPath()],
                );
                $skip = $payloadLanguages === []
                    ? TaskSkip::of(self::NO_NAMEABLE_LANGUAGE, manager: $name, languages: $this->languageNames($unmapped))
                    : TaskSkip::of(self::PARTIAL_REFUSED, manager: $name, languages: $this->languageNames($unmapped));
                $batch->setOutcome($taskRunFile, ProcessOutcome::skipped()->withReport($skip));
                continue;
            }

            // The record holds what the media manager names, so a record holding all of it is
            // up to date. That covers a partial update and a track tagged `nb` that Sonarr
            // records as Norwegian.
            if ($this->languagesMatch($payloadLanguages, $servarrLanguages)) {
                $batch->setOutcome($taskRunFile, ProcessOutcome::evaluated()->withReport(FileReport::summary($name . ' already has ' . $this->languageNames($payloadLanguages))));
                continue;
            }

            $changes[] = [
                'fileId'    => $servarrFile->fileId,
                'languages' => array_values($mediaInfoLanguages),
            ];
            $pendingItemsByFileId[$servarrFile->fileId] = $taskRunFile;
            $languagesByFileId[$servarrFile->fileId] = $this->languageNames($payloadLanguages);

            $this->presenter->infoFilePath(
                $this->displayUtils->color("dark gray")
                . $taskRunFile->getRealPath()
                . $this->displayUtils->colorReset(),
            );

            $this->logger->verbose(sprintf(
                'Language mismatch: Servarr [%s] -> MediaInfo [%s]',
                implode(', ', $servarrLanguages),
                implode(', ', $mediaInfoLanguages),
            ));
        }

        if ($changes === [] || $vocabulary === null) {
            return;
        }

        foreach ($pendingItemsByFileId as $fileId => $taskRunFile) {
            $batch->setOutcome($taskRunFile, ProcessOutcome::failed()->withReport(FileReport::summary('Could not update the file languages in ' . $name)
                ->causedByConnection($this->runWatch?->couldNotRead($managerKey) === true)));
        }
        $results = $editor->updateLanguages($titlePath, $vocabulary, $changes);
        if ($results === null) {
            foreach ($pendingItemsByFileId as $taskRunFile) {
                $batch->setOutcome($taskRunFile, (new ProcessOutcomeBuilder())->markFailed()->report(FileReport::summary('Could not update the file languages in ' . $name))->build());
            }
            return;
        }

        foreach ($results as $result) {
            foreach ($result['fileIds'] as $fileId) {
                if (!isset($pendingItemsByFileId[$fileId])) {
                    continue;
                }

                $taskRunFile = $pendingItemsByFileId[$fileId];
                if (!$result['success']) {
                    $batch->setOutcome($taskRunFile, (new ProcessOutcomeBuilder())->markFailed()->report(FileReport::summary('Could not update the file languages in ' . $name))->build());
                    continue;
                }

                // A dry run sent nothing to Servarr, so it reports the projection instead.
                if ($this->runOptions->isDryRun()) {
                    $batch->setOutcome($taskRunFile, (new ProcessOutcomeBuilder())->markWouldChange()->report(FileReport::summary('Would set the language to ' . $languagesByFileId[$fileId] . ' in ' . $name))->build());
                    continue;
                }

                // The corrected language is this task's output, changing the Servarr
                // record rather than the file, so it is recorded as a metadata fact rather
                // than left as a bare evaluated no-op. `matched` is finder vocabulary and
                // would not be rendered here.
                $batch->setOutcome($taskRunFile, (new ProcessOutcomeBuilder())
                    ->report(FileReport::summary('Set the language to ' . $languagesByFileId[$fileId] . ' in ' . $name))
                    ->recordMetadataChange(MetadataChangeFact::mediaManagerFieldUpdated('language'))
                    ->build());
            }
        }
    }

    /**
     * The record of each file that has one, by the file's path. A record's full path counts
     * first and its path under the title folder second.
     *
     * A media manager on another machine can spell a file in another case, so a record counts
     * for such a file too, unless another file is spelled as the record says, in the run or on
     * the disk alone. Such a file's languages are its own, and the record is not.
     *
     * @param list<MediaManagerLanguageFile> $servarrFiles
     * @param TaskRunFile[] $taskRunFiles
     * @return array<string, MediaManagerLanguageFile>
     */
    private function matchArrFiles(array $servarrFiles, string $titlePath, array $taskRunFiles): array
    {
        $byFull = [];
        $byRelative = [];
        foreach ($servarrFiles as $servarrFile) {
            if ($servarrFile->path !== '') {
                $byFull[$this->normalizePath($servarrFile->path)] = $servarrFile;
            }
            if ($servarrFile->relativePath !== '') {
                $byRelative[$this->normalizePath($servarrFile->relativePath)] = $servarrFile;
                $byFull[$this->normalizePath(rtrim($titlePath, '/\\') . '/' . ltrim($servarrFile->relativePath, '/\\'))] = $servarrFile;
            }
        }

        $full = [];
        $relative = [];
        foreach ($taskRunFiles as $taskRunFile) {
            $path = $taskRunFile->getRealPath();
            $full[$path] = $this->normalizePath($path);
            $relative[$path] = $this->normalizePath($this->titlePathResolver->getRelativePath($path));
        }
        $fullInOtherCase = array_change_key_case(array_diff_key($byFull, array_flip($full)));
        $relativeInOtherCase = array_change_key_case(array_diff_key($byRelative, array_flip($relative)));

        $matched = [];
        foreach ($full as $path => $fullPath) {
            $record = $byFull[$fullPath] ?? $byRelative[$relative[$path]] ?? null;
            if ($record === null) {
                $record = $fullInOtherCase[strtolower($fullPath)] ?? $relativeInOtherCase[strtolower($relative[$path])] ?? null;
                if ($record !== null && SameFileOnDisk::namesAnotherFile($this->pathOfRecord($record, $titlePath), $path)) {
                    $record = null;
                }
            }
            if ($record !== null) {
                $matched[$path] = $record;
            }
        }

        return $matched;
    }

    /** Where a record's file is on this machine, spelled as the media manager spells it. */
    private function pathOfRecord(MediaManagerLanguageFile $record, string $titlePath): string
    {
        return $record->relativePath !== ''
            ? PathNormalizer::join($titlePath, ltrim(PathNormalizer::toUnix($record->relativePath), '/'))
            : $record->path;
    }

    /**
     * @param array<int, string> $left
     * @param array<int, string> $right
     */
    private function languagesMatch(array $left, array $right): bool
    {
        $normalizedLeft = $this->uniqueLanguages($left);
        $normalizedRight = $this->uniqueLanguages($right);
        sort($normalizedLeft);
        sort($normalizedRight);

        return $normalizedLeft === $normalizedRight;
    }

    /**
     * @param array<int, string> $languages
     * @return array<int, string>
     */
    private function uniqueLanguages(array $languages): array
    {
        $result = [];

        foreach ($languages as $language) {
            if (!is_string($language) || $language === '' || in_array($language, $result, true)) {
                continue;
            }

            $result[] = $language;
        }

        return $result;
    }

    /** @param array<int, string> $languages */
    private function languageNames(array $languages): string
    {
        $names = array_map($this->languageUtils->displayName(...), array_values($languages));
        return implode(', ', $names) ?: 'no audio language';
    }

    private function normalizePath(string $path): string
    {
        return trim(PathNormalizer::toUnix($path), '/');
    }
}
