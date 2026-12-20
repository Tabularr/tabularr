<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Core\ValueCatalog;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LibraryLookups;
use App\Tasks\Facts\MediaManagerFiles;
use App\Tasks\Logging\BatchLogPresenter;

/**
 * Finds video files in the media directory that Sonarr does not know about.
 *
 * It compares every file for a title path against the files Sonarr holds, asked live. A file
 * Sonarr does not hold is reported. When another file of the same episode is one Sonarr
 * holds, the report and the Tracked File column name it, because the untracked file is then a
 * copy an upgrade left behind rather than an episode Sonarr has lost.
 */
#[ReadsConnections(through: [MediaManagerFiles::class], one: 'its titles were not read', many: 'their titles were not read')]
#[Task(
    resultProfile: \App\Tasks\Execution\Models\TaskResultProfile::Finder,
    key          : '15b5854f',
    label        : 'Find Untracked Episode Files',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists episode files that Sonarr does not track.',
    icon         : 'fa-file-circle-xmark',
    category     : 'find',
    defaults     : [
        'check_file_use'   => false,
        'skip_processed'   => false,
        'include_extensions'     => ['@video'],
        'video_extensions' => self::DEFAULT_VIDEO_EXTENSIONS,
    ],
    optionsSchema: [
        [
            'key'         => 'video_extensions',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::Extension,
            'label'       => 'Extensions to Compare',
            'description' => 'Only files with these extensions are compared against Sonarr, so subtitles and artwork are never reported, and a blank list compares none. ' . SettingsPath::Scanning->value . ' defines the groups.',
        ],
    ],
    resultColumns: [
        ['key' => self::RESULT_TRACKED_FILE, 'label' => 'Tracked File', 'type' => 'text', 'scope' => 'file'],
    ],
    resultLayout: [
        ['column' => 'title.title'],
        ['column' => 'mediamanager_title.title'],
        ['result' => self::RESULT_TRACKED_FILE],
    ],
    mutatesFiles : false,
    resultWords  : ['match' => 'Untracked', 'not_match' => 'Tracked'],
    requiredConnections: [ConnectionRole::MediaManager],
    connectionKinds: [MediaKind::Series],
)]
class FindUntrackedEpisodeFiles extends AbstractBatchProcessor
{
    /** @var list<string> */
    public const array DEFAULT_VIDEO_EXTENSIONS = ['@video'];

    /** The result column naming the file Sonarr tracks for an untracked file's episode. */
    public const string RESULT_TRACKED_FILE = 'tracked_file';

    /** The report of a file whose library names no media manager. */
    #[SkipReason(when: 'The library names no media manager, so no list of tracked files can be read.', blocked: true)]
    public const string NO_MEDIA_MANAGER = 'No media manager is set for this library';

    #[SkipReason(when: 'The file belongs to a movie or a music title, and only Sonarr tracks episode files.')]
    private const string NOT_SERIES = 'This task checks episode files only';

    #[SkipReason(when: 'The file\'s extension is not in *Extensions to Compare*, so a subtitle or an image is never reported.')]
    private const string OUTSIDE_EXTENSIONS = 'The file is outside *Extensions to Compare*';

    #[SkipReason(when: 'Sonarr lists the file as the episode\'s file.')]
    private const string TRACKED = '{manager} tracks this file';

    #[SkipReason(when: 'The title is a copy in another root folder, and Sonarr holds its series at the other folder. Its answer follows the reason.', blocked: true)]
    public const string HELD_ELSEWHERE = '{manager} holds this title at another folder';

    private readonly BatchLogPresenter $presenter;

    public function __construct(
        Config              $config,
        LoggerInterface     $logger,
        ResultHandler       $resultHandler,
        private readonly MediaManagerFiles $mediaManagerFiles,
        private readonly LibraryLookups    $libraryLookups,
        private readonly DisplayUtils      $displayUtils,
        BatchLogPresenter   $presenter,
        private readonly TaskRunOptions    $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
        $this->presenter = $presenter;
    }

    #[\Override]
    public function getDefaultBatchMode(): string
    {
        return BatchMode::TITLE;
    }

    /**
     * Check every file for this title path against Sonarr. It is called once per title
     * path, with every file for that path.
     */
    #[\Override]
    public function beforeBatch(BatchContext $batch): void
    {
        $taskRunFiles = $batch->getTaskRunFiles();
        $this->logger->debug('Entering ' . __METHOD__);

        if (empty($taskRunFiles)) {
            $this->logger->debug('No items provided to titleLevelProcess, returning.');
            return;
        }

        // Keep the per-file path printing off, because this task logs its own summary and
        // details.
        $this->presenter->setShowItemPath(false);

        $firstItem = $taskRunFiles[0];
        $titlePath = $this->libraryLookups->titlePath($firstItem->getRealPath());
        $this->logger->debug('Computed titlePath: ' . LogText::path($titlePath));

        // This processor is Sonarr-specific, so it handles series alone.
        if ($this->libraryLookups->mediaKind($firstItem->getRealPath()) !== MediaKind::Series) {
            $this->logger->debug('Path is not a series; FindUntrackedEpisodeFiles is Sonarr-specific. Skipping titlePath: ' . LogText::path($titlePath));
            foreach ($taskRunFiles as $taskRunFile) {
                $batch->setOutcome($taskRunFile, ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NOT_SERIES)));
            }
            return;
        }

        // A library with no media manager has nothing to track its files, so its files are
        // not compared rather than reported as untracked.
        $manager = $this->mediaManagerFiles->managerName($titlePath);
        if ($manager === null) {
            foreach ($taskRunFiles as $taskRunFile) {
                $batch->setOutcome($taskRunFile, ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NO_MEDIA_MANAGER)));
            }
            return;
        }

        // This returns the Sonarr RelativePath values for this series path.
        $known = $this->mediaManagerFiles->knownFilePaths($titlePath);
        // A copy in a second root folder tracks none of its files, because Sonarr tracks them at
        // the folder it holds the series at. The connection logged that at info.
        if ($this->mediaManagerFiles->heldElsewhere($known)) {
            foreach ($taskRunFiles as $taskRunFile) {
                $batch->setOutcome($taskRunFile, ProcessOutcome::skipped()->withReport(
                    TaskSkip::of(self::HELD_ELSEWHERE, manager: $manager)->withDetail(FileReportDetail::output($known->getMessage())),
                ));
            }
            return;
        }
        $unresolved = $known->isSuccess() ? null : $this->unresolvedSeries($known);
        $this->resultHandler->log($unresolved ?? $known, __METHOD__);
        $knownRelativePaths = $known->isSuccess() ? $known->getValue() : [];
        $knownCount = count($knownRelativePaths);

        if ($knownCount > 0) {
            // Show a sample of at most 10, for debugging.
            $sample = array_slice($knownRelativePaths, 0, 10);
            $this->logger->debug('Sample knownRelativePaths: ' . PHP_EOL . implode(PHP_EOL, array_map('strval', $sample)));
        } else {
            $this->logger->debug('No knownRelativePaths returned for this titlePath.');
        }

        $relativePaths = [];
        foreach ($taskRunFiles as $taskRunFile) {
            $relativePaths[$this->libraryLookups->relativePath($taskRunFile->getRealPath())] = $taskRunFile->getRealPath();
        }
        $tracked = self::trackedOf($relativePaths, $knownRelativePaths, $titlePath);

        $videoExtensions = $this->videoExtensions();
        $processed = 0;
        $skippedNonVideo = 0;
        $orphansFound = 0;

        foreach ($taskRunFiles as $taskRunFile) {
            $processed++;

            $ext = $taskRunFile->getExtension();
            if (!in_array(strtolower($ext), $videoExtensions, true)) {
                $skippedNonVideo++;
                $batch->setOutcome($taskRunFile, ProcessOutcome::skipped()->withReport(TaskSkip::of(self::OUTSIDE_EXTENSIONS)));
                $this->logger->debug('Skipping non-video file: ' . LogText::path($taskRunFile->getRealPath()) . ' (ext: ' . $ext . ')');
                continue;
            }

            if ($unresolved !== null) {
                $batch->setOutcome($taskRunFile, ProcessOutcome::failed()->withReport(FileReport::failure($unresolved)));
                continue;
            }

            $relativePath = $this->libraryLookups->relativePath($taskRunFile->getRealPath());
            $this->logger->debug('Checking video file: ' . LogText::path($taskRunFile->getRealPath()));
            $this->logger->debug(' -> relativePath: ' . LogText::path($relativePath));

            if (!isset($tracked[$relativePath])) {
                $orphansFound++;

                $this->presenter->infoFilePath(
                    $this->displayUtils->color("dark gray")
                    . $taskRunFile->getRealPath()
                    . $this->displayUtils->colorReset(),
                );

                $this->logger->info(LogText::path($taskRunFile->getRealPath()));
                $this->logger->debug('Marked as orphan (not present in Sonarr known paths): ' . LogText::path($relativePath));

                // Mark the orphan as a match. It is set here in the title-level pass, and
                // the base processItem's no-op does not overwrite an existing outcome, so
                // this becomes the file's job_files status of 'found'.
                $trackedTwins = $knownCount === 0 ? [] : $this->trackedTwinsOf($taskRunFile->getRealPath(), $knownRelativePaths, $relativePaths, $titlePath);
                if ($trackedTwins === []) {
                    $batch->setOutcome($taskRunFile, ProcessOutcome::matched()->withReport(FileReport::summary($manager . ' does not track this file')));
                    continue;
                }

                $trackedNames = implode(', ', array_map(basename(...), $trackedTwins));
                $several = count($trackedTwins) > 1;
                $this->logger->info('Superseded by the tracked ' . ($several ? 'files ' : 'file ') . implode(', ', $trackedTwins));
                $this->recordFileResult($taskRunFile, null, [self::RESULT_TRACKED_FILE => $trackedNames]);
                $batch->setOutcome($taskRunFile, ProcessOutcome::matched()->withReport(
                    FileReport::summary($manager . ($several ? ' tracks other files for these episodes' : ' tracks another file for this episode'))
                        ->withDetail(FileReportDetail::text(($several ? 'Tracked files: ' : 'Tracked file: ') . $trackedNames)),
                ));
            } else {
                $this->logger->debug('File is known to Sonarr: ' . LogText::path($relativePath));
                $batch->setOutcome($taskRunFile, ProcessOutcome::unchanged(TaskSkip::of(self::TRACKED, manager: $manager)));
            }
        }

        $this->logger->debug(sprintf(
            'titleLevelProcess summary for "%s": processed=%d, skippedNonVideo=%d, orphansFound=%d, knownCount=%s',
            LogText::path($titlePath),
            $processed,
            $skippedNonVideo,
            $orphansFound,
            CountFormatter::format($knownCount),
        ));

        if ($orphansFound === 0) {
            $this->logger->debug('No orphaned files found for titlePath: ' . LogText::path($titlePath));
        }

        $this->logger->debug('Exiting ' . __METHOD__);
    }

    /**
     * The failure each video file of a series reports when its files could not be compared.
     * The first line is fixed so the monitor groups every such series, and the lookup's own
     * message, which names the connection and the id, follows as output.
     *
     * @param Result<list<string>> $known
     * @return Result<never>
     */
    private function unresolvedSeries(Result $known): Result
    {
        if ($known->isNoOp()) {
            return Result::commandFailure('Sonarr has no series for this folder', LogLevel::Info)->withCause($known);
        }

        return Result::commandFailure('Sonarr could not be asked about this series', LogLevel::Warning)->withCause($known);
    }

    /**
     * The files Sonarr tracks. Sonarr on another machine can spell a file in another case, so a
     * file counts under such a spelling too, unless another file is spelled that way, in the run
     * or on the disk alone.
     *
     * @param array<string, string> $files Each file's path under the title folder, mapped to its path.
     * @param list<string> $known Sonarr's relative paths.
     * @return array<string, string> The tracked ones of `$files`.
     */
    private static function trackedOf(array $files, array $known, string $titlePath): array
    {
        $spelled = array_fill_keys($known, true);
        $otherCase = [];
        foreach (array_diff_key($spelled, $files) as $path => $_) {
            $otherCase[strtolower((string) $path)] = (string) $path;
        }

        return array_filter(
            $files,
            static function (string $file, int|string $path) use ($spelled, $otherCase, $titlePath): bool {
                $record = $otherCase[strtolower((string) $path)] ?? null;

                return isset($spelled[$path])
                    || ($record !== null && !self::isAnotherFile(PathNormalizer::join($titlePath, $record), $file));
            },
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /** Whether `$name` is on the disk as a file other than `$file`, by device and inode. */
    private static function isAnotherFile(string $name, string $file): bool
    {
        $named = @stat(WindowsLongPath::forPhp($name));
        $own = $named === false ? false : @stat(WindowsLongPath::forPhp($file));

        return $named !== false && $own !== false && $named['ino'] !== 0
            && ($named['dev'] !== $own['dev'] || $named['ino'] !== $own['ino']);
    }

    /**
     * The paths of the live files Sonarr tracks for the episodes of `$path`, or none unless it tracks a
     * file for each of them.
     *
     * A person deletes a file whose episodes Sonarr has in other files, so a file of two episodes
     * beside a tracked file of one of them has none, because the other episode would go with it. One
     * file that holds them all is named alone. A file whose episode did not resolve has none.
     *
     * @param list<string> $known Sonarr's relative paths.
     * @param array<string, string> $files The run's files in this title, as {@see trackedOf()} takes them.
     * @return list<string>
     */
    private function trackedTwinsOf(string $path, array $known, array $files, string $titlePath): array
    {
        ['episodes' => $missing, 'files' => $siblings] = $this->libraryLookups->episodeSiblings($path);
        $relative = [];
        foreach (array_keys($siblings) as $siblingPath) {
            $relative[$siblingPath] = $this->libraryLookups->relativePath($siblingPath);
        }
        $tracked = self::trackedOf($files + array_flip($relative), $known, $titlePath);
        $siblings = array_filter($siblings, static fn(string $siblingPath): bool => isset($tracked[$relative[$siblingPath] ?? '']), ARRAY_FILTER_USE_KEY);
        uasort($siblings, static fn(array $a, array $b): int => count($b) <=> count($a));
        $twins = [];
        foreach ($siblings as $siblingPath => $holds) {
            if (array_intersect($missing, $holds) !== []) {
                $twins[] = $siblingPath;
                $missing = array_diff($missing, $holds);
            }
        }

        return $missing === [] ? $twins : [];
    }

    /**
     * The extensions compared against Sonarr, with every `@group` expanded. An unknown group
     * expands to nothing and is logged, so the run reports no orphans rather than guessing.
     *
     * @return list<string>
     */
    private function videoExtensions(): array
    {
        $expanded = $this->libraryLookups->expandExtensions($this->taskRunOptions->getList('video_extensions', self::DEFAULT_VIDEO_EXTENSIONS));
        foreach ($expanded['unknown_groups'] as $group) {
            $this->logger->warning('Unknown extension group "@' . $group . '" in Extensions to Compare.', LogCategory::forClass(self::class));
        }
        return $expanded['extensions'];
    }
}
