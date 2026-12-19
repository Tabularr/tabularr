<?php

declare(strict_types=1);

namespace App\Tasks\User\Metadata;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Files\NfoWriteGate;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashCopyRole;
use App\Library\Merge\MergeExplanation;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\NfoReads\NfoReadRun;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\SearchMatchHolds;
use App\Nfo\OtherWriters\NfoOtherWriterStatus;
use App\Nfo\Scan\NfoRole;
use App\Nfo\Writing\NfoFieldName;
use App\Nfo\Writing\NfoFillRefusal;
use App\Nfo\Writing\NfoPlan;
use App\Nfo\Writing\NfoPlanKind;
use App\Nfo\Writing\NfoTargets;
use App\Nfo\Writing\NfoVideoRefusal;
use App\Nfo\Writing\NfoWriteOptions;
use App\Nfo\Writing\NfoWriter;
use App\Nfo\Writing\NfoWrittenRepository;
use App\Tasks\Batch\Contracts\ClosingNoteInterface;
use App\Tasks\Batch\Contracts\NamesRowSubjectInterface;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Contracts\SettlesFoundPathsInterface;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\NarrowsInBuffers;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\SkipsSearchMatchedTitles;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Contracts\WritesNfoFiles;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;

/**
 * Writes the NFO files that tell Plex, Jellyfin, Emby, and Kodi what a movie, a series, or an album is,
 * from the values Tabularr shows. See docs/NFO_FILES.md "Writing".
 *
 * Each video is one row of the run, and so is the `tvshow.nfo` of each series with a video in it, because
 * Plex reads no episode without one. An album's tracks are no rows, and its `album.nfo` is one.
 *
 * No door starts it while Allow Tabularr to Write NFO Files is off, and a run queued before the switch went
 * off refuses in {@see prepareDiscovery()}. See docs/NFO_FILES.md "The write switch".
 */
#[Task(
    resultProfile: TaskResultProfile::Metadata,
    changeVerb   : 'written',
    key          : '7587aec0',
    label        : 'Write NFO Files',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'A small file beside each movie and episode, and in each series and album folder, tells Plex, Jellyfin, Emby, and Kodi what it is, with the values Tabularr shows.',
    icon         : 'fa-file-code',
    category     : 'metadata',
    defaults     : [
        'include_extensions'          => ['@video', '@audio'],
        'skip_processed'        => false,
        'check_file_use'        => false,
        self::OPTION_MOVIE_NAME => self::MOVIE_NAME_VIDEO,
        self::OPTION_OTHERS     => self::OTHERS_LEAVE,
        self::OPTION_LEAVE_OUT  => self::LEAVE_OUT_NONE,
        self::OPTION_ID_CHANGES => false,
        self::OPTION_REFRESH    => true,
        self::OPTION_OWN_ONLY   => false,
        self::OPTION_POSTERS    => false,
    ],
    optionsSchema: [
        [
            'key'         => self::OPTION_MOVIE_NAME,
            'type'        => 'select',
            'label'       => 'NFO File Name for Movies',
            'description' => 'Name of the Video names the file of a movie after its video, and Same Name for Every Movie names it movie.nfo, which every player reads alike. A movie without a folder of its own always gets the name of its video. A series always gets tvshow.nfo in its folder and each episode a file named after its video, because a player reads no other names for them, so this option does not change a series.',
            'options'     => [
                ['value' => self::MOVIE_NAME_VIDEO, 'label' => 'Name of the Video'],
                ['value' => self::MOVIE_NAME_FOLDER, 'label' => 'Same Name for Every Movie'],
            ],
        ],
        [
            'key'         => self::OPTION_OTHERS,
            'type'        => 'select',
            'label'       => 'Files Written by Others',
            'description' => 'This decides what happens to an NFO file that another app or a person wrote, or changed after Tabularr wrote it. Leave Alone skips the file. Fill Missing Tags adds only the tags it lacks and keeps every byte that is there. Replace writes a new file. Fill Missing Tags and Replace both send the old file to the trash first.',
            'options'     => [
                ['value' => self::OTHERS_LEAVE, 'label' => 'Leave Alone'],
                ['value' => self::OTHERS_FILL, 'label' => 'Fill Missing Tags'],
                ['value' => self::OTHERS_REPLACE, 'label' => 'Replace'],
            ],
        ],
        [
            'key'         => self::OPTION_LEAVE_OUT,
            'type'        => 'select',
            'label'       => 'Provider to Leave Out',
            'description' => 'Values from this provider are left out of every file. The next source in ' . NameMark::OPEN . 'Metadata Priority' . NameMark::CLOSE . ', on the ' . NameMark::OPEN . SettingsPath::Metadata->value . NameMark::CLOSE . ' page, gives each value instead, and files that Tabularr wrote before are written again without the provider.',
            'options'     => [
                ['value' => self::LEAVE_OUT_NONE, 'label' => 'None'],
                ['value' => 'tmdb', 'label' => 'TMDB'],
                ['value' => 'tvdb', 'label' => 'TVDB'],
            ],
        ],
        [
            'key'         => self::OPTION_ID_CHANGES,
            'type'        => 'checkbox',
            'label'       => 'Write Changed IDs',
            'description' => 'A file keeps the IDs it was first written with, because Plex keeps watched state by them. When this is on, an ID that changed since then is written too.',
        ],
        [
            'key'         => self::OPTION_REFRESH,
            'type'        => 'checkbox',
            'label'       => 'Refresh Media Servers',
            'description' => 'Once the run is over, Plex is asked for a metadata refresh of each movie and series it wrote for in a library on an NFO agent, and Jellyfin and Emby for a library scan of the changed folders. A server whose Scan Requests is Off is not asked.',
            'folded'      => true,
        ],
        [
            'key'         => self::OPTION_POSTERS,
            'type'        => 'checkbox',
            'label'       => 'Write Poster Addresses',
            'description' => 'Each file names the address of the poster TMDB or TVDB has of its title, season, or episode, which Plex and Jellyfin fetch from there and Emby does not read. No server replaces a poster a person chose with it.',
        ],
        [
            'key'         => self::OPTION_OWN_ONLY,
            'type'        => 'checkbox',
            'label'       => 'Rewrite Own Files Only',
            'description' => 'The run writes no new file and leaves every other file alone, so only the files Tabularr wrote are brought up to date. Run once a month, it also removes TMDB\'s and TVDB\'s text from those files soon after Tabularr stops keeping that text.',
        ],
    ],
    leavesDiscTreesWhole: true,
    hiddenSharedOptions: ['ask_connections_to_rescan', 'rename_in_media_manager', 'update_version_tag'],
    notice       : [
        'message' => 'Jellyfin, Emby, and Kodi read NFO files as they are. Plex reads them only in a library set to Plex NFO Movie or Plex NFO Series. Kodi reads every tag of an album.nfo, Jellyfin reads some, and Plex and Emby read none.',
        'type'    => 'info',
    ],
    connectionKinds: [MediaKind::Movie, MediaKind::Series, MediaKind::Music],
    targetNotices: true,
)]
final class WriteNfoFiles extends AbstractBatchProcessor implements SettlesFoundPathsInterface, RunCompletionProcessorInterface, ClosingNoteInterface, WritesNfoFiles, NamesRowSubjectInterface
{
    use NarrowsInBuffers;
    use SkipsSearchMatchedTitles;

    public const string OPTION_MOVIE_NAME = 'movie_file_name';
    public const string OPTION_OTHERS = 'files_written_by_others';
    public const string OPTION_LEAVE_OUT = 'provider_to_leave_out';
    public const string OPTION_ID_CHANGES = 'write_id_changes';
    public const string OPTION_REFRESH = 'refresh_media_servers';
    public const string OPTION_OWN_ONLY = 'rewrite_own_files_only';
    public const string OPTION_POSTERS = 'write_poster_addresses';

    public const string MOVIE_NAME_VIDEO = 'video';
    public const string MOVIE_NAME_FOLDER = 'folder';
    public const string OTHERS_LEAVE = 'leave';
    public const string OTHERS_REPLACE = 'replace';
    public const string OTHERS_FILL = 'fill';
    public const string LEAVE_OUT_NONE = 'none';

    #[SkipReason(when: 'The video is an extra, or belongs to no movie or series of the library.')]
    private const string NOT_COVERED = 'It is not a movie or an episode';

    #[SkipReason(when: 'The tracks of the album folder name more than one album, so one file would speak for all of them.', blocked: true)]
    private const string SEVERAL_ALBUMS = 'Its folder holds more than one album';

    #[SkipReason(when: 'The track lies where an album would have a folder of its own, so no album file speaks for it alone.', blocked: true)]
    private const string NO_ALBUM_FOLDER = 'It has no album folder of its own';

    #[SkipReason(when: 'The video holds no season and episode number, and a player reads no NFO file that says another number than the file\'s name.', blocked: true)]
    private const string NO_NUMBERS = 'It has no season and episode number';

    #[SkipReason(when: 'No source and no file name gives the title or the episode a name.', blocked: true)]
    private const string NO_VALUES = 'Nothing names it';

    #[SkipReason(when: 'Another app or a person wrote the file, or changed it since Tabularr did, and *Files Written by Others* is *Leave Alone*.', blocked: true)]
    private const string SOMEONE_ELSES = 'Its NFO file was written by someone else';

    #[SkipReason(when: 'Another Tabularr installation, such as a server on the same share, wrote the file and nobody changed it since. *Files Written by Others* decides, as for any other app.', blocked: true)]
    private const string ANOTHER_INSTALLATION = 'Another Tabularr installation wrote its NFO file';

    #[SkipReason(when: 'The file holds lockdata or another lock, which asks every program to leave the file as it is. It stays under every option.', blocked: true)]
    private const string LOCKED = 'Its NFO file is locked';

    #[SkipReason(when: 'A link, a folder, or a file larger than 1 MB is where the NFO file would be.', blocked: true)]
    private const string NOT_A_FILE = 'Something else is where its NFO file would be';

    #[SkipReason(when: 'The file Tabularr wrote holds these values already.')]
    private const string SAME = 'Its NFO file says this already';

    #[SkipReason(when: '*Rewrite Own Files Only* is on, and Tabularr wrote no NFO file here, or somebody wrote or changed the one there.')]
    private const string NOT_OWN = 'Tabularr did not write its NFO file';

    #[SkipReason(when: '*Fill Missing Tags* is on, and the file somebody else wrote holds every tag Tabularr would add.')]
    private const string FULL = 'Its NFO file has every tag already';

    #[SkipReason(when: '*Fill Missing Tags* is on, and the file cannot be read whole, so a tag could land in the wrong place.', blocked: true)]
    private const string NOT_WHOLE = 'Its NFO file cannot be read whole';

    #[SkipReason(when: '*Fill Missing Tags* is on, and the file is in an encoding Tabularr does not write back, such as UTF-16, or a value holds a character its encoding cannot.', blocked: true)]
    private const string ENCODING = 'Its NFO file\'s encoding cannot hold the tags';

    /** The tags a result names before it counts them. */
    private const int TAGS_NAMED = 3;

    /** @var array<string, array{string, NfoRole}> the title folder and the role of each series and album file of this run, by its path */
    private array $folderFiles = [];

    /** What the run's end says of the media servers, or ''. */
    private string $closing = '';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly TitlePathResolver $titlePathResolver,
        private readonly MediaTypeClassifier $mediaTypeClassifier,
        private readonly NfoTargets $targets,
        private readonly NfoWriter $writer,
        private readonly WritePolicy $writePolicy,
        private readonly MetadataProviderTitlesRegistry $providers,
        private readonly TrashPathProvider $trashPaths,
        private readonly TrashCopyRepository $trashCopies,
        private readonly NfoOtherWriterStatus $otherWriters,
        private readonly TaskRegistry $taskRegistry,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly NfoReadRun $reads,
        private readonly NfoWrittenRepository $written,
        private readonly SearchMatchHolds $searchMatchHolds,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * Refuses the run while Allow Tabularr to Write NFO Files is off. The launch refuses it already, so
     * only a job queued while the switch was on, or a run of `bin/run.php` that reached the worker, gets
     * here.
     */
    #[\Override]
    public function prepareDiscovery(): Result
    {
        if (!NfoWriteGate::isOpen($this->getConfig())) {
            return Result::invalidArgumentFailure(NfoWriteGate::taskRefusal($this->taskRegistry->get($this->taskRegistry->keyFor(self::class))?->getLabel() ?? 'Write NFO Files'), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return parent::prepareDiscovery();
    }

    /**
     * Every video, the series file of each series before its first one, and the album file of each album
     * in place of its tracks. A track without an album folder of its own stays, to say so.
     */
    #[\Override]
    public function beginNarrowing(): void
    {
        $this->folderFiles = [];
        $this->closing = '';
        $this->reads->begin();
        $this->writer->forget();
        // Status says what they answer, for a run nobody started by hand.
        $this->otherWriters->ask();
    }

    #[\Override]
    public function filesAfterNarrowing(): array
    {
        return [];
    }

    #[\Override]
    public function narrowBuffer(array $files): array
    {
        $found = [];
        foreach ($files as $file) {
            $titlePath = $this->titlePathResolver->getTitlePath($file);
            $kind = $this->mediaTypeClassifier->getMediaKind($file);
            $inFolder = $titlePath !== '' && $titlePath !== $file;
            if ($inFolder && ($kind === MediaKind::Series || $kind === MediaKind::Music)) {
                [$folderFile, $role] = $kind === MediaKind::Series ? [NfoTargets::seriesFile($titlePath), NfoRole::Series] : [NfoTargets::albumFile($titlePath), NfoRole::Album];
                if (!isset($this->folderFiles[$folderFile])) {
                    $this->folderFiles[$folderFile] = [$titlePath, $role];
                    $found[] = $folderFile;
                }
                if ($kind === MediaKind::Music) {
                    continue;
                }
            }
            $found[] = $file;
        }

        return $this->writeOptions()->ownOnly ? $this->ownOnly($found) : $found;
    }

    /**
     * The paths whose NFO file the database knows as Tabularr's, so a run over every library opens no other.
     * A library path where the database knows none, as after a reinstall, has the marks of its files read,
     * so the files an earlier installation of this home wrote are kept current too.
     *
     * @param list<string> $found
     * @return list<string>
     */
    private function ownOnly(array $found): array
    {
        $candidates = [];
        foreach ($found as $path) {
            $candidates[$path] = isset($this->folderFiles[$path]) ? [$path] : [NfoRole::pathNamedAfter($path), dirname($path) . '/movie.nfo'];
        }
        $own = $this->written->ownAmong(array_merge(...array_values($candidates)))->log($this->resultHandler, __METHOD__);
        if ($own->isFailure()) {
            return $found;
        }
        $known = $own->getValue();
        $unknown = [];
        foreach ($found as $path) {
            $root = $this->libraryRootOf(isset($this->folderFiles[$path]) ? $this->folderFiles[$path][0] : $path);
            if ($root !== '' && !array_any($candidates[$path], static fn(string $nfo): bool => isset($known[$nfo]))) {
                $unknown[$root][] = $path;
            }
        }
        $holding = $unknown === [] ? null : $this->written->rootsHoldingOwn(array_keys($unknown))->log($this->resultHandler, __METHOD__);
        // A database that does not answer has no mark read, as before.
        $fresh = $holding === null || $holding->isFailure() ? [] : array_diff_key($unknown, array_flip($holding->getValue()));
        foreach ($fresh as $paths) {
            foreach ($paths as $path) {
                if (array_any($candidates[$path], $this->writer->isOwn(...))) {
                    $known[$candidates[$path][0]] = true;
                }
            }
        }

        return array_values(array_filter($found, static fn(string $path): bool => array_any($candidates[$path], static fn(string $nfo): bool => isset($known[$nfo]))));
    }

    /** The library path a file or a title folder lies in, or ''. */
    private function libraryRootOf(string $path): string
    {
        $titlePath = $this->titlePathResolver->getTitlePath($path);
        $below = $this->titlePathResolver->getTitlePathBelowRoot($path);

        return $titlePath === '' || $below === '' || !str_ends_with($titlePath, '/' . $below) ? '' : substr($titlePath, 0, -strlen($below) - 1);
    }

    /** Hands what the run wrote to the media servers. */
    #[\Override]
    public function afterRun(): void
    {
        $this->closing = $this->reads->end();
    }

    #[\Override]
    public function closingNote(): string
    {
        return $this->closing;
    }

    /** Notes a written file for the media servers to read, where the run asks them to. */
    private function wrote(NfoPlan $plan): void
    {
        if ($this->runOptions->isDryRun() || !$plan->kind->writes() || !Cast::toBool($this->taskRunOptions->get(self::OPTION_REFRESH, true))) {
            return;
        }
        $target = $plan->target;
        // No media server is asked of an album yet: Jellyfin alone reads its file, and its reader asks of movies and series.
        if ($target->role === NfoRole::Album) {
            return;
        }
        $movie = $target->role === NfoRole::Movie;
        $this->reads->wrote(
            $target->titleId,
            $movie ? MediaKind::Movie : MediaKind::Series,
            $target->titlePath,
            $movie ? dirname($target->path) : $target->titlePath,
            $target->path,
        );
    }

    /**
     * The series or album a folder file's row stands for, because a `tvshow.nfo` names the whole
     * series and an `album.nfo` the whole album. A video's row stands for its video.
     */
    #[\Override]
    public function rowSubject(string $path): string
    {
        [$titlePath] = $this->folderFiles[$path] ?? [null];

        return $titlePath === null ? '' : basename(PathNormalizer::toUnix($titlePath));
    }

    /** A `tvshow.nfo` and an `album.nfo` are no media files, so each is settled here and no row is made for it. */
    #[\Override]
    public function settlePath(string $path): ?ProcessOutcome
    {
        [$titlePath, $role] = $this->folderFiles[$path] ?? [null, null];
        if ($titlePath === null || $role === null) {
            return null;
        }
        $verdict = $this->writePolicy->placementVerdictFor($path);
        if ($verdict->isRefused()) {
            return ProcessOutcome::skippedReadOnly()->withReport(FileReport::summary($verdict->message));
        }
        $refusal = NfoVideoRefusal::NotCovered;
        $target = ($role === NfoRole::Album ? $this->targets->album($titlePath, $refusal) : $this->targets->series($titlePath))->log($this->resultHandler, __METHOD__);
        if ($target->isFailure()) {
            return self::failed($target);
        }
        if ($target->getValue() === null) {
            return ProcessOutcome::skipped()->withReport($refusal === NfoVideoRefusal::SeveralAlbums ? TaskSkip::of(self::SEVERAL_ALBUMS) : TaskSkip::of(self::NOT_COVERED));
        }
        $held = $this->searchMatchSkip($this->searchMatchHolds, $target->getValue()->titleId);
        if ($held !== null) {
            return ProcessOutcome::skipped()->withReport($held);
        }
        $planned = $this->writer->plan($target->getValue(), $this->writeOptions())->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return self::failed($planned);
        }
        $plan = $planned->getValue();
        $carried = $this->carryOut($plan);
        if ($carried->isFailure()) {
            return self::failed($carried);
        }
        $this->wrote($plan);
        $trashFile = $carried->getValue();
        if ($trashFile !== '') {
            $this->trashCopies->record(0, max(0, (int) getenv('TASK_JOB_ID')), $this->taskRegistry->keyFor(self::class), $path, [['role' => TrashCopyRole::REPLACED, 'filename' => $trashFile, 'original_path' => $path]], DbClock::now())
                ->log($this->resultHandler, __METHOD__);
        }
        if (!$plan->kind->writes()) {
            $skip = $this->skip($plan);

            return $plan->kind === NfoPlanKind::Same ? ProcessOutcome::unchanged($skip) : ProcessOutcome::skipped()->withReport($skip);
        }
        $report = $this->report($plan);
        if ($role === NfoRole::Series && $this->hidesNfoFromPlex($titlePath)) {
            $report = $report->withDetail(FileReportDetail::text('Plex does not read the NFO files of this series, because its .plexmatch names episodes'));
        }

        if ($this->runOptions->isDryRun()) {
            return ProcessOutcome::wouldChange()->withReport($report);
        }
        // The row stands for no library file, so no event keeps the file's time and size, and
        // the report keeps them for the Written File dialog.
        $fact = MetadataChangeFact::sidecarWritten(basename($path), $path);

        return new ProcessOutcomeBuilder()->recordMetadataChange($fact)->report($report->withWritten($fact->written))->build();
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $path = $taskRunFile->getRealPath();
        if (!$this->runOptions->isDryRun()) {
            // A file a run names may be one no scan has found yet.
            $taskRunFile->getMediaFileId();
        }
        if ($this->mediaTypeClassifier->getMediaKind($path) === MediaKind::Music) {
            return ItemResult::skipped(TaskSkip::of(self::NO_ALBUM_FOLDER));
        }
        $options = $this->writeOptions();
        $targets = $this->targets->ofVideo($path, $options->movieNfo, $refusal);
        if ($targets->isFailure()) {
            return self::unfinished($targets);
        }
        if ($targets->getValue() === []) {
            return $refusal === NfoVideoRefusal::NoNumbers ? ItemResult::skipped(TaskSkip::of(self::NO_NUMBERS)) : ItemResult::skipped(TaskSkip::of(self::NOT_COVERED));
        }
        foreach ($targets->getValue() as $target) {
            $held = $this->searchMatchSkip($this->searchMatchHolds, $target->titleId);
            if ($held !== null) {
                return ItemResult::skipped($held);
            }
        }
        $plans = [];
        foreach ($targets->getValue() as $target) {
            $plan = $this->writer->plan($target, $options);
            if ($plan->isFailure()) {
                return self::unfinished($plan);
            }
            $plans[] = $plan->getValue();
        }
        $writes = array_values(array_filter($plans, static fn(NfoPlan $plan): bool => $plan->kind->writes()));
        // The video stays where it is while its NFO file is written beside it.
        $claim = $writes === [] ? Result::success('', LogLevel::Debug) : $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        // A sync with Sonarr can put the video on another episode while the run reads its data or waits for it.
        $now = $writes === [] || $this->runOptions->isDryRun() ? $targets : $this->targets->ofVideo($path, $options->movieNfo);
        if ($now->isFailure()) {
            return self::unfinished($now);
        }
        if ($now->getValue() != $targets->getValue()) {
            return $this->processItem($taskRunFile);
        }
        foreach ($plans as $plan) {
            $carried = $this->carryOut($plan);
            if ($carried->isFailure()) {
                return self::unfinished($carried);
            }
            $this->wrote($plan);
            if ($carried->getValue() !== '') {
                $taskRunFile->addTrashFile(TrashCopyRole::REPLACED, $this->trashPaths->toTrashRelative($carried->getValue()), originalPath: $plan->target->path);
            }
        }
        if ($writes === []) {
            $skip = $this->skip($plans[0]);

            return $plans[0]->kind === NfoPlanKind::Same ? ItemResult::unchanged($skip) : ItemResult::skipped($skip);
        }
        $report = $this->report($writes[0]);
        foreach (array_slice($writes, 1) as $plan) {
            $report = $report->withDetail(FileReportDetail::text(($this->runOptions->isDryRun() ? 'Would write ' : 'Wrote ') . basename($plan->target->path) . ' too, which Tabularr wrote before'));
        }
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(new ProcessOutcomeBuilder()->markWouldChange()->report($report)->build());
        }
        $outcome = new ProcessOutcomeBuilder()->report($report);
        foreach ($writes as $plan) {
            $outcome = $outcome->recordMetadataChange(MetadataChangeFact::sidecarWritten(basename($plan->target->path), $plan->target->path));
        }

        return Result::successWithObject($outcome->build());
    }

    /**
     * Writes what the plan says, and nothing in a dry run.
     *
     * @return Result<string> The replaced file's path in the trash, or ''.
     */
    private function carryOut(NfoPlan $plan): Result
    {
        return $this->runOptions->isDryRun() ? Result::successWithString('') : $this->writer->carryOut($plan);
    }

    private function writeOptions(): NfoWriteOptions
    {
        return self::optionsOf($this->taskRunOptions->get(...), $this->providers);
    }

    /**
     * How a run with these task options writes.
     *
     * @param callable(string, mixed): mixed $option a task option by its key, else the default given
     */
    public static function optionsOf(callable $option, MetadataProviderTitlesRegistry $providers): NfoWriteOptions
    {
        return new NfoWriteOptions(
            Cast::toString($option(self::OPTION_MOVIE_NAME, self::MOVIE_NAME_VIDEO)) === self::MOVIE_NAME_FOLDER,
            Cast::toString($option(self::OPTION_OTHERS, self::OTHERS_LEAVE)) === self::OTHERS_REPLACE,
            self::leftOut(Cast::toString($option(self::OPTION_LEAVE_OUT, self::LEAVE_OUT_NONE)), $providers),
            Cast::toBool($option(self::OPTION_ID_CHANGES, false)),
            Cast::toBool($option(self::OPTION_OWN_ONLY, false)),
            $providers->types(),
            Cast::toString($option(self::OPTION_OTHERS, self::OTHERS_LEAVE)) === self::OTHERS_FILL,
            Cast::toBool($option(self::OPTION_POSTERS, false)),
        );
    }

    /** @return list<string> the metadata sources whose own ids are of the scheme */
    private static function leftOut(string $scheme, MetadataProviderTitlesRegistry $providers): array
    {
        return array_values(array_filter(
            $providers->types(),
            static fn(string $type): bool => $providers->forType($type)?->idScheme()->value === $scheme,
        ));
    }

    /** A line of a `.plexmatch` that names an episode has Plex take that file's number from it alone. */
    private function hidesNfoFromPlex(string $titlePath): bool
    {
        $path = $titlePath . '/.plexmatch';
        $text = is_file(WindowsLongPath::forPhp($path)) ? @file_get_contents(WindowsLongPath::forPhp($path), length: SettingsRegistry::PLEXMATCH_MAX_BYTES) : null;

        return is_string($text) && preg_match('/^\s*(?:ep|episode)\s*:/mi', $text) === 1;
    }

    private function report(NfoPlan $plan): FileReport
    {
        $dryRun = $this->runOptions->isDryRun();
        $file = $plan->target->role === NfoRole::Episode ? 'the file' : basename($plan->target->path);
        $differences = $plan->differences();
        $count = count($differences['added']) + count($differences['changed']) + count($differences['removed']);
        $report = FileReport::summary(match (true) {
            $plan->kind === NfoPlanKind::Replace => ($dryRun ? 'Would replace' : 'Replaced') . ' the file someone else wrote',
            $plan->kind === NfoPlanKind::Fill    => self::summary($differences, $count, $dryRun) . ' in the file someone else wrote',
            $plan->kind === NfoPlanKind::Create  => ($dryRun ? 'Would write ' : 'Wrote ') . $file . ' with ' . CountFormatter::withNoun($plan->tagCount(), 'tag', 'tags'),
            $count === 0                         => ($dryRun ? 'Would write ' : 'Wrote ') . $file . ' again, with the same tags',
            default                              => self::summary($differences, $count, $dryRun),
        });
        if ($dryRun) {
            $report = $report->withCode(FileReport::CODE_NFO_COMPARE);
        }
        $rows = $plan->kind === NfoPlanKind::Create ? [] : [
            ['Changed', $differences['changed'], FileReportTagTone::Changed],
            ['Added', $differences['added'], FileReportTagTone::Added],
            ['Removed', $differences['removed'], FileReportTagTone::Removed],
        ];
        foreach ([...$rows, ['Kept', $differences['kept'], FileReportTagTone::Kept]] as [$label, $names, $tone]) {
            if ($names !== []) {
                $report = $report->withDetail(FileReportDetail::tags($label, array_map(static fn(string $name): array => ['text' => NfoFieldName::label($name)], $names), $tone));
            }
        }
        $sources = array_map(static fn(string $source): array => ['text' => self::sourceLabel($source)], $plan->sources);
        if ($sources !== []) {
            $report = $report->withDetail(FileReportDetail::tags('Sources', $sources, FileReportTagTone::Fact));
        }
        if ($differences['kept'] !== []) {
            $report = $report->withDetail(FileReportDetail::text('A kept tag is one no source gives now, and its own does not answer'));
        }
        if ($plan->keptPins() !== []) {
            $report = $report->withDetail(FileReportDetail::text(NameMark::fromStars('An ID changed since the file was first written, and the file keeps the one Plex knows. *Write Changed IDs* replaces it')));
        }
        if (in_array($plan->kind, [NfoPlanKind::Replace, NfoPlanKind::Fill], true) && !$dryRun) {
            $report = $report->withDetail(FileReportDetail::text('The file it took the place of is in the trash'));
        }

        return $report;
    }

    /**
     * What a change does, with the tags named while they are few.
     *
     * @param array{added: list<string>, changed: list<string>, removed: list<string>, kept: list<string>} $differences
     */
    private static function summary(array $differences, int $count, bool $dryRun): string
    {
        if ($count > self::TAGS_NAMED) {
            return ($dryRun ? 'Would change ' : 'Changed ') . CountFormatter::withNoun($count, 'tag', 'tags');
        }
        $parts = [];
        foreach ([['changed', 'change', 'changed'], ['added', 'add', 'added'], ['removed', 'remove', 'removed']] as [$kind, $would, $did]) {
            if ($differences[$kind] !== []) {
                $parts[] = ($dryRun ? $would : $did) . ' ' . ListWords::joined(array_map(NfoFieldName::label(...), $differences[$kind]));
            }
        }

        return ($dryRun ? 'Would ' : '') . ($dryRun ? implode(', ', $parts) : ucfirst(implode(', ', $parts)));
    }

    /** A source as a person reads it. What no source gives is Tabularr's own, from the file's name. */
    public static function sourceLabel(string $source): string
    {
        return match (true) {
            $source === MergeExplanation::STORED => 'File Name',
            default                              => MetadataSource::tryFrom($source)?->label() ?? ConnectionTypes::find($source)->label ?? $source,
        };
    }

    /** Why the file is left as it is. A dry run's file of somebody else offers what Replace would make of it. */
    private function skip(NfoPlan $plan): TaskSkip
    {
        $skip = match ($plan->kind) {
            NfoPlanKind::Same         => TaskSkip::of(self::SAME),
            NfoPlanKind::SomeoneElses => ($plan->byAnotherInstallation ? TaskSkip::of(self::ANOTHER_INSTALLATION) : TaskSkip::of(self::SOMEONE_ELSES))
                ->withDetail(FileReportDetail::text(NameMark::fromStars('*Fill Missing Tags*, under *Files Written by Others*, adds the tags it lacks, and *Replace* writes another. Either sends it to the trash first'))),
            NfoPlanKind::Locked       => TaskSkip::of(self::LOCKED),
            NfoPlanKind::NotAFile     => TaskSkip::of(self::NOT_A_FILE),
            NfoPlanKind::NotOwn       => $plan->byAnotherInstallation ? TaskSkip::of(self::ANOTHER_INSTALLATION) : TaskSkip::of(self::NOT_OWN),
            NfoPlanKind::Full         => TaskSkip::of(self::FULL),
            NfoPlanKind::Unfillable   => match ($plan->refusal) {
                NfoFillRefusal::NotWhole => TaskSkip::of(self::NOT_WHOLE),
                default                  => TaskSkip::of(self::ENCODING),
            },
            default                   => TaskSkip::of(self::NO_VALUES),
        };

        return $plan->kind === NfoPlanKind::SomeoneElses && $this->runOptions->isDryRun()
            ? $skip->withCode(FileReport::CODE_NFO_COMPARE)
            : $skip;
    }

    /**
     * @param Result<mixed> $cause
     * @return Result<ProcessOutcome>
     */
    private static function unfinished(Result $cause): Result
    {
        return Result::commandFailure('The NFO file could not be written')->withCause($cause)->withCategory(LogCategory::forClass(self::class));
    }

    /** @param Result<mixed> $cause */
    private static function failed(Result $cause): ProcessOutcome
    {
        return ProcessOutcome::failed()->withReport(FileReport::failure(self::unfinished($cause)));
    }
}
