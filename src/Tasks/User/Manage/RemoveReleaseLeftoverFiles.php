<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Core\Files\FolderListing;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Cleanup\TrashFolder;
use App\Library\Extensions\ExtensionGroups;
use App\Library\Files\SampleVideoFacts;
use App\Library\Files\TrashRecordHint;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\NarrowsFoundFilesInterface;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\NarrowsInBuffers;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Moves to the trash the files a release brought that are not media and that no player or media
 * manager reads, such as a release's `.txt`, `.url`, and `.exe` files and its sample video.
 *
 * The kinds of file it takes are the run's Required Extensions. A video among them goes only when
 * it is a sample: its name starts or ends with the word "sample", or it sits in a `Sample` folder
 * inside its title folder, MediaInfo read it no longer than Longest Sample, and no media manager or
 * media server lists it. A file that Plex, Jellyfin, Emby, Kodi, Sonarr, Radarr, Lidarr, or Bazarr
 * reads stays whatever the list says: an NFO file, a subtitle, a picture, an audio file, a disc
 * image, a playlist, a cue sheet, a `.plexmatch`, and a file named after a video or an audio file
 * beside it, as Plex and Jellyfin read a track's lyrics from a `.txt` of its name.
 *
 * A `Sample` folder the run emptied goes too. A person starts it, never a schedule or a trigger, and a dry run lists what it would move, with a
 * check box for each. It asks no connection to rescan, because no connected app lists what it
 * moves, and Restore Backup Copy brings a file back from the trash.
 *
 * @return Result<ProcessOutcome>
 */
#[Task(
    key          : 'c68ca265',
    label        : 'Remove Release Leftover Files',
    writesFiles  : true,
    schedulable  : Schedulable::NeedsAJudgment,
    triggerable  : Triggerable::NeedsAJudgment,
    description  : 'Files a release brought that no player or media manager reads, such as .txt, .url, and .exe files and sample videos, are moved to the trash. NFO files, subtitles, pictures, and audio files stay.',
    changeVerb   : 'trashed',
    icon         : 'fa-hand-sparkles',
    category     : 'manage',
    defaults     : [
        'include_extensions'          => self::DEFAULT_EXTENSIONS,
        'skip_processed'              => false,
        self::OPTION_LONGEST_SAMPLE   => self::DEFAULT_LONGEST_SAMPLE_MINUTES,
    ],
    optionsSchema: [
        [
            'key'         => self::OPTION_LONGEST_SAMPLE,
            'type'        => 'number',
            'label'       => 'Longest Sample',
            'description' => 'A video named or filed as a sample is moved only when it is no longer than this, so an episode or a movie with the word sample in its name stays.',
            'min'         => 1,
            'max'         => 60,
            'unit'        => 'minutes',
        ],
    ],
    mutatesFiles : true,
    // Nothing a connected app lists is moved, so no connection has anything to rescan, and the
    // version tag is a change to a file that stays.
    hiddenSharedOptions: ['ask_connections_to_rescan', 'rename_in_media_manager', 'update_version_tag'],
    sharedOptionDescriptions: [
        'include_extensions' => 'The kinds of file this task moves to the trash. A video goes only when it is a sample, and an NFO file, a subtitle, a picture, an audio file, a disc image, a playlist, or a cue sheet stays whatever this list says. The extension groups you can pick here are defined on the Scanning page.',
    ],
    removesFiles : true,
    removesOnlyWhatItFinds: true,
    // A file of a disc's tree is part of the disc, never a release's leftover.
    leavesDiscTreesWhole: true,
)]
class RemoveReleaseLeftoverFiles extends AbstractBatchProcessor implements NarrowsFoundFilesInterface
{
    use NarrowsInBuffers;

    public const string OPTION_LONGEST_SAMPLE = 'longest_sample_minutes';

    /** A release's sample runs a minute or two, and Sonarr takes a video under five minutes of a half-hour episode for one. */
    public const int DEFAULT_LONGEST_SAMPLE_MINUTES = 5;

    /**
     * The kinds of file a release brings that no player or media manager reads: notes and links,
     * programs and shortcuts, download files, checksums, and repair and scene files, with the
     * videos a sample can be.
     *
     * @var list<string>
     */
    public const array DEFAULT_EXTENSIONS = [
        '@video',
        'txt', 'url', 'website', 'lnk', 'exe', 'bat', 'cmd', 'scr',
        'nzb', 'torrent', 'sfv', 'md5', 'sha1', 'sha256', 'par2', 'srr', 'srs', 'diz',
    ];

    /** The extension groups whose files a player or media manager reads, which never go. */
    private const array READ_GROUPS = ['audio', 'subtitle', 'image', 'disc'];

    /**
     * Files a player, a media server, or a media manager reads that no group above names: NFO
     * files Kodi, Jellyfin, Emby, Sonarr, and Radarr write, the `.plexmatch` and `.plexignore` Plex
     * reads, the `.ignore` Jellyfin reads, playlists, cue sheets, and the `.bif` previews Plex and
     * Emby read.
     */
    private const array READ_EXTENSIONS = ['nfo', 'xml', 'plexmatch', 'plexignore', 'ignore', 'lrc', 'cue', 'm3u', 'm3u8', 'pls', 'bif'];

    /** The folder names a release keeps its sample in, in lower case. */
    private const array SAMPLE_FOLDERS = ['sample', 'samples'];

    #[SkipReason(when: 'A player, a media server, or a media manager reads this kind of file, such as an NFO file, a subtitle, a picture, or an audio file, so it stays whatever Required Extensions says.')]
    private const string READ_BY_AN_APP = 'Players and media managers read this kind of file';

    #[SkipReason(when: 'The file is named after a video or an audio file beside it, as the lyrics of a track are, so a player may read it.')]
    private const string NAMED_AFTER_MEDIA = 'The file is named after a video or an audio file beside it';

    #[SkipReason(when: 'The video\'s name does not start or end with the word sample, and it is not in a Sample folder.')]
    private const string NOT_A_SAMPLE = 'The video is not named or filed as a sample';

    #[SkipReason(when: 'Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby lists the video as one of its files, so it is no sample to them.')]
    private const string LISTED_BY_AN_APP = 'A media manager or a media server lists this video';

    #[SkipReason(when: 'MediaInfo has not read the video yet, so its length cannot tell a sample from an episode or a movie.')]
    private const string LENGTH_UNKNOWN = 'The video\'s length is not read yet';

    #[SkipReason(when: 'The video is longer than Longest Sample, so it may be an episode or a movie with the word sample in its name.')]
    private const string TOO_LONG = 'The video is longer than Longest Sample';

    /** @var array<string, true>|null The extensions of {@see READ_GROUPS} and {@see READ_EXTENSIONS}, built once a run. */
    private ?array $readExtensions = null;

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly TrashFileMover $trashFileMover,
        private readonly TitlePathResolver $titlePathResolver,
        private readonly SampleVideoFacts $sampleVideoFacts,
        private readonly ExtensionGroups $extensionGroups,
        private readonly TaskRunOptions $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * Keeps every file that is not a video, and of the videos only those named or filed as a
     * sample, so a run over a whole library counts the files it may move and not every episode.
     */
    #[\Override]
    public function beginNarrowing(): void
    {
        // The extension groups are read again for each run, because a person may change them on
        // the Scanning page while a worker that keeps this instance takes one run after another.
        $this->readExtensions = null;
    }

    #[\Override]
    public function filesAfterNarrowing(): array
    {
        return [];
    }

    #[\Override]
    public function narrowBuffer(array $files): array
    {
        return array_values(array_filter(
            $files,
            fn(string $path): bool => !SidecarFiles::isVideo(basename($path)) || $this->isNamedOrFiledAsSample($path),
        ));
    }

    /** Each trashed file is recorded in the library as it moves, as Move to Trash records it. */
    #[\Override]
    protected function afterItemSuccess(TaskRunFile $taskRunFile, BatchContext $batch): void
    {
        if ($batch->getOutcome($taskRunFile)->changed ?? false) {
            $batch->reconcileItem($taskRunFile);
        }
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $realPath = PathNormalizer::normalize($taskRunFile->getRealPath());
        $extension = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
        $why = FileReportDetail::text('A file a release brought, of a kind no player or media manager reads');
        if (SidecarFiles::isVideo(basename($realPath))) {
            $sample = $this->sampleRefusal($taskRunFile, $realPath);
            if ($sample instanceof Result) {
                return $sample;
            }
            $why = $sample;
        } elseif (isset($this->readExtensions()[$extension])) {
            return ItemResult::skippedReason(TaskSkip::of(self::READ_BY_AN_APP))->withCategory(LogCategory::forClass(self::class));
        } elseif ($this->isNamedAfterMedia($realPath)) {
            return ItemResult::skippedReason(TaskSkip::of(self::NAMED_AFTER_MEDIA))->withCategory(LogCategory::forClass(self::class));
        }

        $target = $this->trashFileMover->resolveTarget($realPath, TrashFolder::of(self::class), fromAnyFolder: true);
        if ($target->isFailure()) {
            return Result::fileSystemFailure('Could not choose the trash destination')->withCause($target);
        }
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()
                ->report(FileReport::summary('Would move to the trash')->withDetail($why))->build());
        }

        // The trash move happens from here, so the file is claimed now rather than during the checks above.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $moved = $this->trashFileMover->moveToTrash(
            $realPath,
            $target->getValue(),
            $this->transferOptions('trash', $realPath),
            new TrashRecordHint(mediaFileId: $taskRunFile->getMediaFileId() ?? 0),
        );
        if ($moved->isFailure()) {
            return Result::fileSystemFailure('Could not move the file to the trash')->withCause($moved);
        }
        $this->logger->info('Moved ' . LogText::path($realPath) . ' to the trash.', LogCategory::forClass(self::class));
        $this->removeEmptiedSampleFolder(dirname($realPath));

        return Result::successWithObject((new ProcessOutcomeBuilder())
            ->markChanged()
            ->report(FileReport::summary('Moved to the trash')->withDetail($why))
            ->withOutput(new OutputFile($target->getValue(), OutputKind::Trash))
            ->build());
    }

    /**
     * The skip of a video that is no sample, or the line that says why it is one.
     *
     * @return Result<ProcessOutcome>|FileReportDetail
     */
    private function sampleRefusal(TaskRunFile $taskRunFile, string $realPath): Result|FileReportDetail
    {
        if (!$this->isNamedOrFiledAsSample($realPath)) {
            return ItemResult::skippedReason(TaskSkip::of(self::NOT_A_SAMPLE))->withCategory(LogCategory::forClass(self::class));
        }
        $facts = $this->sampleVideoFacts->of($taskRunFile->getMediaFileId() ?? 0)->log($this->resultHandler, __METHOD__);
        if ($facts->isFailure()) {
            return Result::databaseFailure('Could not read what the library knows of the video')->withCause($facts);
        }
        ['seconds' => $seconds, 'listed' => $listed] = $facts->getValue();
        if ($listed) {
            return ItemResult::skippedReason(TaskSkip::of(self::LISTED_BY_AN_APP))->withCategory(LogCategory::forClass(self::class));
        }
        if ($seconds === null || $seconds <= 0.0) {
            return ItemResult::skippedReason(TaskSkip::of(self::LENGTH_UNKNOWN))->withCategory(LogCategory::forClass(self::class));
        }
        $longest = max(1, Cast::toInt($this->taskRunOptions->get(self::OPTION_LONGEST_SAMPLE, self::DEFAULT_LONGEST_SAMPLE_MINUTES)));
        if ($seconds > $longest * 60) {
            return ItemResult::skippedReason(TaskSkip::of(self::TOO_LONG))->withCategory(LogCategory::forClass(self::class));
        }

        return FileReportDetail::text('A sample video, ' . DurationFormatter::words((int) round($seconds)) . ' long');
    }

    /**
     * Whether the video's name starts or ends with the word sample, as `sample-movie.mkv` and
     * `Movie.2020.1080p-GROUP.sample.mkv` do, or the video sits in a `Sample` folder inside its
     * title folder. A title whose own name starts with the word, as the film `Sample (2016)` does,
     * names its videos so, and its title folder is the title's own name, so neither counts.
     */
    private function isNamedOrFiledAsSample(string $path): bool
    {
        $path = PathNormalizer::normalize($path);
        $titlePath = PathNormalizer::normalize($this->titlePathResolver->getTitlePath($path));
        $words = self::words(SidecarFiles::stem(basename($path)));
        $titleWords = $titlePath === '' ? [] : self::words(basename($titlePath));
        if ($words !== [] && $words[array_key_last($words)] === 'sample') {
            return true;
        }
        if ($words !== [] && $words[0] === 'sample' && ($titleWords[0] ?? '') !== 'sample') {
            return true;
        }
        if ($titlePath === '' || !PathNormalizer::isAncestorOrEqualOnDisk($titlePath, dirname($path)) || PathNormalizer::equalsOnDisk($titlePath, dirname($path))) {
            return false;
        }
        foreach (explode('/', substr(dirname($path), strlen($titlePath) + 1)) as $folder) {
            if (in_array(strtolower($folder), self::SAMPLE_FOLDERS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Removes the `Sample` folder the sample just left, when nothing else is in it, because the
     * folder is part of what the release brought. `rmdir()` leaves a folder that holds anything.
     */
    private function removeEmptiedSampleFolder(string $folder): void
    {
        if (!in_array(strtolower(basename($folder)), self::SAMPLE_FOLDERS, true)) {
            return;
        }
        if (@rmdir(WindowsLongPath::forPhp($folder))) {
            $this->logger->info('Removed the emptied sample folder ' . LogText::path($folder) . '.', LogCategory::forClass(self::class));
        }
    }

    /** @return list<string> The words of a name in lower case, split at every character that is not a letter or a digit. */
    private static function words(string $name): array
    {
        return preg_split('/[^a-z0-9]+/', strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Whether a video or an audio file beside the file has the same name before its extension, so a
     * player may read the file with it, as Plex and Jellyfin read a track's lyrics from a `.txt`.
     */
    private function isNamedAfterMedia(string $path): bool
    {
        $stem = SidecarFiles::stem(basename($path));
        $media = $this->mediaExtensions();
        foreach (@FolderListing::scan(WindowsLongPath::forPhp(dirname($path))) ?: [] as $entry) {
            if ($entry === basename($path) || SidecarFiles::stem($entry) !== $stem) {
                continue;
            }
            if (isset($media[strtolower(pathinfo($entry, PATHINFO_EXTENSION))])) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, true> The extensions of the video and audio groups. */
    private function mediaExtensions(): array
    {
        $groups = $this->extensionGroups->getMergedGroups();

        return array_fill_keys([...$groups['video'] ?? [], ...$groups['audio'] ?? [], ...$groups['disc'] ?? []], true);
    }

    /** @return array<string, true> */
    private function readExtensions(): array
    {
        if ($this->readExtensions === null) {
            $groups = $this->extensionGroups->getMergedGroups();
            $extensions = self::READ_EXTENSIONS;
            foreach (self::READ_GROUPS as $group) {
                $extensions = [...$extensions, ...$groups[$group] ?? []];
            }
            $this->readExtensions = array_fill_keys($extensions, true);
        }

        return $this->readExtensions;
    }
}
