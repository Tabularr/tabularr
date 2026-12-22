<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Config;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\FileNameTitleKind;
use App\Core\Files\FileTransfer;
use App\Core\Files\FittedFileName;
use App\Core\Files\LongNameMode;
use App\Core\Files\TitleCutRules;
use App\Core\Files\WholeWordCut;
use App\Core\Files\WholeWordFit;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\FileUse\FileUseCause;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarFolderListing;
use App\Library\Rename\SidecarMove;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\CarriesSidecarsInterface;
use App\Tasks\Batch\Contracts\ClosingNoteInterface;
use App\Tasks\Batch\Contracts\RecordsMovesForUndoInterface;
use App\Tasks\Batch\Contracts\RelocatesSourcesInterface;
use App\Tasks\Batch\Contracts\RunStartProcessorInterface;
use App\Tasks\Batch\Models\RunTitles;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Manage\MovedAlong;

/** @return Result<ProcessOutcome> */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key          : '180674e4',
    label        : 'Shorten Long Paths for Windows',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    renamesOnly  : true,
    description  : 'A file whose path is longer than Maximum Path Length gets a shorter name, so that a Windows computer without long-path support can open it. Words are cut from the end of the episode title or the movie\'s title, the cut title ends after a whole word, or after a whole character in a title without spaces, with three dots, and the show\'s title is cut only when Shorten the Show\'s Title is on. The episode number, the part number of a video that is split into parts, the year, the quality, the tags in brackets or braces, the release group, and the extension are never cut, and no folder is cut unless Shorten the Title Folder is on. A file that cannot fit with the fewest characters kept fails, and its result says how much shorter its folder\'s name would have to be. A file whose shorter name another file in its folder already has, or would get from this run too, keeps its name and fails too, and so does that other file. A subtitle or another file beside a video is renamed with its video.',
    changeVerb   : 'renamed',
    icon         : 'fa-text-width',
    category     : 'rename',
    defaults     : [
        'target_path_length'      => self::DEFAULT_TARGET_PATH_LENGTH,
        self::OPTION_FEWEST_TITLE_CHARACTERS      => self::DEFAULT_FEWEST_TITLE_CHARACTERS,
        'shorten_show_title'                      => self::DEFAULT_SHORTEN_SHOW_TITLE,
        self::OPTION_FEWEST_SHOW_TITLE_CHARACTERS => self::DEFAULT_FEWEST_SHOW_TITLE_CHARACTERS,
        self::OPTION_SHORTEN_TITLE_FOLDER         => self::DEFAULT_SHORTEN_TITLE_FOLDER,
        self::OPTION_FEWEST_FOLDER_TITLE_CHARACTERS => self::DEFAULT_FEWEST_FOLDER_TITLE_CHARACTERS,
    ],
    optionsSchema: [
        [
            'key'         => 'target_path_length',
            'type'        => 'number',
            'label'       => 'Maximum Path Length',
            'description' => 'A file whose path, counted as a Windows computer sees it, is longer than this gets a shorter name, with room kept for a subtitle such as .en.forced.srt beside it. Only the episode title or the movie\'s title is cut, and the show\'s title only when Shorten the Show\'s Title is on, so a file that still cannot fit fails with a recommendation to shorten its folder. The default of 259 suits a Windows computer without long-path support.',
            'min'         => 64,
            'max'         => 32767,
            'unit'        => 'characters',
        ],
        [
            'key'         => self::OPTION_FEWEST_TITLE_CHARACTERS,
            'type'        => 'number',
            'label'       => 'Fewest Characters Kept in the Title',
            'description' => 'The episode title, or the movie\'s title, keeps at least this many of its first characters, and a title no longer than this is never cut. A cut still ends after a whole word, so the title keeps its first whole words that reach this many characters, followed by three dots. A word ends at a space, the wide space of Japanese text, a dot, or an underscore, so a dash on its own is not a word. A title with none of these, as a Japanese or Thai title often has, is cut after a whole character instead. The quality, the source, the codec, and the release group of a name are no part of its title, so no cut drops them. A file that does not fit with this many characters kept fails rather than losing more.',
            'min'         => TitleCutRules::FEWEST_CHARACTERS_MIN,
            'max'         => TitleCutRules::FEWEST_CHARACTERS_MAX,
            'unit'        => 'characters',
        ],
        [
            'key'         => 'shorten_show_title',
            'type'        => 'checkbox',
            'label'       => 'Shorten the Show\'s Title',
            'description' => 'The show\'s title in an episode\'s name also loses words from its end, at whole words, once the episode title is down to its fewest characters. It is cut the same in every episode of a season folder in the run: when every episode needs it cut, each loses as many words as the one that needs the most, and when only some do, those fail rather than get a show\'s title the other episodes do not have. An episode an earlier run cut counts as needing the cut it has. When its show\'s title is shorter than the one the other episodes of its folder end up with, it fails, because the task cannot put the cut words back, and the run\'s closing note names it. When this is off, the show\'s title is never cut, and only the episode title is.',
        ],
        [
            'key'         => self::OPTION_FEWEST_SHOW_TITLE_CHARACTERS,
            'type'        => 'number',
            'label'       => 'Fewest Characters Kept in the Show\'s Title',
            'description' => 'The show\'s title keeps at least this many of its first characters, ending after a whole word, and a show\'s title no longer than this is never cut.',
            'min'         => TitleCutRules::FEWEST_CHARACTERS_MIN,
            'max'         => TitleCutRules::FEWEST_CHARACTERS_MAX,
            'unit'        => 'characters',
            'depends_on'  => 'shorten_show_title',
        ],
        [
            'key'         => self::OPTION_SHORTEN_TITLE_FOLDER,
            'type'        => 'checkbox',
            'label'       => 'Shorten the Title Folder',
            'description' => 'The title folder of a file that still cannot fit, once its file name is cut to its fewest characters, gets a shorter title too, cut after a whole word with three dots, by the most that any file of the title needs. The year and the tags in brackets or braces, such as {tvdb-442839}, are never cut, and no season folder, library folder, or other folder changes. Sonarr or Radarr moves the folder, so it holds the new path, and the media servers are told. A title that no Sonarr or Radarr holds keeps its folder, and its files fail as they do when this is off. When a folder name holds no ID, a media server could match the shorter name to another series or movie. The shorter folder name is kept on purpose, so Rename Title Folders to Match Media Manager does not give the folder its long folder name back.',
            'warning'     => 'Sonarr or Radarr moves the whole title folder, with the files outside this run.',
        ],
        [
            'key'         => self::OPTION_FEWEST_FOLDER_TITLE_CHARACTERS,
            'type'        => 'number',
            'label'       => 'Fewest Characters Kept in the Folder\'s Title',
            'description' => 'The title in a title folder\'s name keeps at least this many of its first characters, ending after a whole word, and a folder\'s title no longer than this is never cut.',
            'min'         => TitleCutRules::FEWEST_CHARACTERS_MIN,
            'max'         => TitleCutRules::FEWEST_CHARACTERS_MAX,
            'unit'        => 'characters',
            'depends_on'  => self::OPTION_SHORTEN_TITLE_FOLDER,
        ],
    ],
    mutatesFiles : true,
    hiddenSharedOptions: ['update_version_tag'],
    leavesDiscTreesWhole: true,
    offersUndo   : true,
    searchTerms: ['MAX_PATH', '260'],
)]
class ShortenFilenames extends AbstractBatchProcessor implements CarriesSidecarsInterface, ClosingNoteInterface, RelocatesSourcesInterface, RunStartProcessorInterface, RecordsMovesForUndoInterface
{
    #[SkipReason(when: 'The full path, counted as the media server sees it, is no longer than *Maximum Path Length*.')]
    private const string WITHIN_TARGET = 'The path is {length}, within the limit of {target}';

    /** What a file that cannot fit says under its name, which groups such files in the task monitor. */
    public const string TOO_LONG = 'The path is too long, and the name cannot be shortened enough';

    /** The same in a dry run, which renames nothing. */
    public const string WOULD_BE_TOO_LONG = 'Would fail, because the path is too long and the name cannot be shortened enough';

    /** What a file says under its name when another file in its folder already has the name it would be shortened to. */
    public const string NAME_TAKEN = 'Another file already has the shorter name, so the file keeps its name';

    /** The same in a dry run, where the other file may be one this run would shorten first. */
    public const string WOULD_BE_NAME_TAKEN = 'Would fail, because another file would have the shorter name';

    /**
     * What a file says under its name when another file of its folder would be shortened to the
     * same name, so neither is renamed and neither loses the words that tell it from the other.
     */
    public const string SAME_SHORTER_NAME = 'Another file would get the same shorter name, so the file keeps its name';

    /** The same in a dry run. */
    public const string WOULD_BE_SAME_SHORTER_NAME = 'Would fail, because another file would get the same shorter name';

    /** What a file says under its name when it fits only with a show's title the other episodes in its folder do not have. */
    public const string SHOW_TITLE_UNMATCHED = 'The show\'s title would no longer match the other episodes in the folder, so the file keeps its name';

    /** The same in a dry run. */
    public const string WOULD_BE_SHOW_TITLE_UNMATCHED = 'Would fail, because the show\'s title would no longer match the other episodes in the folder';

    /** What a file says under its name when an earlier run cut its show's title shorter than the other episodes' in its folder. */
    public const string SHOW_TITLE_CUT_EARLIER = 'An earlier run cut the show\'s title differently from the other episodes in the folder';

    /** The same in a dry run. */
    public const string WOULD_BE_SHOW_TITLE_CUT_EARLIER = 'Would fail, because an earlier run cut the show\'s title differently from the other episodes in the folder';

    /** Windows MAX_PATH less its terminating NUL, the target unless a run asks for another. */
    public const int DEFAULT_TARGET_PATH_LENGTH = WindowsLongPath::MAX_USABLE_LENGTH;

    public const string OPTION_FEWEST_TITLE_CHARACTERS = 'fewest_title_characters';

    public const string OPTION_FEWEST_SHOW_TITLE_CHARACTERS = 'fewest_show_title_characters';

    public const int DEFAULT_FEWEST_TITLE_CHARACTERS = 12;

    public const bool DEFAULT_SHORTEN_SHOW_TITLE = false;

    public const int DEFAULT_FEWEST_SHOW_TITLE_CHARACTERS = 20;

    public const string OPTION_SHORTEN_TITLE_FOLDER = 'shorten_title_folder';

    public const string OPTION_FEWEST_FOLDER_TITLE_CHARACTERS = 'fewest_folder_title_characters';

    public const bool DEFAULT_SHORTEN_TITLE_FOLDER = false;

    public const int DEFAULT_FEWEST_FOLDER_TITLE_CHARACTERS = 20;

    /**
     * The shorter name each file of a folder would get, by the {@see PathNormalizer::onDiskKey()}
     * of the folder and then of the shorter path, with the names of the files that would get it.
     * A folder is measured once, before this run renames any of its files, so two files whose
     * shorter names are the same both fail, whichever of them the run reaches first.
     *
     * @var array<string, array<string, list<string>>>
     */
    private array $shorterNamesByFolder = [];

    /**
     * The name each file this run shortened had, or in a dry run would have had, by the key of
     * the path it got, so a second file whose name would be cut to the same one fails before
     * its rename rather than at it.
     *
     * @var array<string, string>
     */
    private array $shortenedTo = [];

    /**
     * The folders this run recommends shortening, by name, with the most characters any of
     * their files needs them to lose, and whether a shorter name can make room at all.
     *
     * @var array<string, array{loss: int, enough: bool}>
     */
    private array $foldersToShorten = [];

    /** How many files of this run could not be shortened enough. */
    private int $tooLongCount = 0;

    /**
     * The show's title each file of this run gets because every episode in its folder needs the
     * show's title cut, the shortest any of them needs, by the {@see PathNormalizer::onDiskKey()}
     * of the file's path as the run found it.
     *
     * @var array<string, string>
     */
    private array $seriesShowTitles = [];

    /**
     * The files of this run whose show's title the shared one cuts further than the file needs on its
     * own, by the on-disk key of the path, whose result says so, with the whole show's title the
     * shared one is a cut of, which an earlier run may have cut in the file's name already.
     *
     * @var array<string, string>
     */
    private array $cutFurtherToMatch = [];

    /**
     * The files of this run that fit only with a show's title the other episodes in their folder
     * do not need cut, by the on-disk key of the path, which fail unless a shorter title folder
     * makes room for the show's title whole.
     *
     * @var array<string, true>
     */
    private array $unmatchedShowTitles = [];

    /**
     * The files of this run whose show's title an earlier run cut shorter than the one the folder's
     * other episodes end up with, by the on-disk key of the path, with the longest show's title of
     * the folder it is a cut of.
     *
     * @var array<string, string>
     */
    private array $earlierShowTitles = [];

    /**
     * The names of the files that failed, or in a dry run would fail, because an earlier run cut
     * their show's title differently, which the closing note names.
     *
     * @var list<string>
     */
    private array $earlierCutNames = [];

    /** How many files of this run failed, or would fail, because their show's title would no longer match. */
    private int $unmatchedCount = 0;

    public function __construct(
        Config               $config,
        LoggerInterface      $logger,
        ResultHandler        $resultHandler,
        private readonly RenamedNameFitter $renamedNameFitter,
        private readonly MountMapResolver  $mountMapResolver,
        private readonly SidecarFiles      $sidecarFiles,
        private readonly TaskRunOptions    $taskRunOptions,
        private readonly FileTransfer      $fileTransfer,
        private readonly LibraryPathGuard  $libraryPathGuard,
        private readonly TitleFolderShortening $titleFolders,
        private readonly KeptFileRecords $fileRecords,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** @return Result<null> */
    #[\Override]
    public function prepareDiscovery(): Result
    {
        // The task object outlives a run, so each run starts without the renames of the last.
        $this->shorterNamesByFolder = [];
        $this->shortenedTo = [];
        $this->foldersToShorten = [];
        $this->tooLongCount = 0;
        $this->seriesShowTitles = [];
        $this->cutFurtherToMatch = [];
        $this->unmatchedShowTitles = [];
        $this->earlierShowTitles = [];
        $this->earlierCutNames = [];
        $this->unmatchedCount = 0;
        $this->titleFolders->reset();

        return parent::prepareDiscovery();
    }

    /**
     * Decides the show's title of each season folder in the run before the first file is renamed,
     * because the show's title is one decision for every episode in a folder, so their names line
     * up and sort in their order. With Shorten the Show's Title on, each file is fitted as it would
     * be on its own. When every episode of a folder in the run needs its show's title cut, each gets
     * the same cut, the shortest any of them needs. When only some do, those that would fit with
     * the cut fail instead, because their show's title would no longer match the folder's other
     * episodes, and a file that fits is never renamed only to match. An episode whose show's title
     * an earlier run cut counts as needing that cut, and it fails when the show's title the folder's
     * other episodes end up with is longer than its own, because the task cannot put the words back.
     */
    #[\Override]
    public function beforeRunOfTitles(RunTitles $titles, ?\Closure $report = null): void
    {
        $folders = [];
        foreach ($titles->titles() as $title) {
            $folders[] = $title->titlePath;
        }
        $this->beforeRun($titles->filesOf($folders), $report);
    }

    #[\Override]
    public function beforeRun(array $files, ?\Closure $report = null): void
    {
        $this->seriesShowTitles = [];
        $this->cutFurtherToMatch = [];
        $this->unmatchedShowTitles = [];
        $this->earlierShowTitles = [];
        $rules = $this->rules();
        if (!$rules->shortenShowTitle) {
            return;
        }
        $targetLength = $this->targetLength();
        $listing = new SidecarFolderListing();
        /** @var array<string, array<string, WholeWordFit>> $byFolder */
        $byFolder = [];
        /** @var array<string, string> $paths */
        $paths = [];
        foreach (SidecarFiles::withoutSidecars($files) as $path) {
            $fit = $this->renamedNameFitter->shorten($path, $targetLength, $rules, $listing);
            if (!$fit->neverCut && $fit->currentShowTitle !== '') {
                $key = PathNormalizer::onDiskKey($path);
                $byFolder[PathNormalizer::onDiskKey(dirname($path))][$key] = $fit;
                $paths[$key] = $path;
            }
        }
        foreach ($byFolder as $fits) {
            $this->decideFolder($fits, $paths, $targetLength, $rules, $listing);
        }
    }

    /**
     * The show's title decision of one folder's episodes, by the on-disk key of each file.
     *
     * An episode whose show's title an earlier run cut is judged by the longest show's title it is a
     * cut of, because the cut it had to have is what the folder needs, so a folder whose every
     * episode needed the cut gets the shortest any of them needs, and an earlier cut longer than that
     * is cut further to match. An earlier cut fails only when the folder's show's title would be
     * longer than its own, because the task cannot put the words back.
     *
     * @param array<string, WholeWordFit> $fits
     * @param array<string, string> $paths the path of each file, by the same key
     */
    private function decideFolder(array $fits, array $paths, int $targetLength, TitleCutRules $rules, SidecarFolderListing $listing): void
    {
        // An episode whose show's title is a shorter cut of another episode's was cut by an earlier run.
        $earlier = [];
        foreach ($fits as $key => $fit) {
            foreach ($fits as $other) {
                if (WholeWordCut::shorterCut($other->currentShowTitle, $fit->currentShowTitle) !== null
                    && strlen($other->currentShowTitle) > strlen($earlier[$key] ?? '')) {
                    $earlier[$key] = $other->currentShowTitle;
                }
            }
        }
        $judged = $fits;
        foreach ($earlier as $key => $longer) {
            $judged[$key] = $this->wholeShowTitleFit($paths[$key], $fits[$key], $longer, $targetLength, $rules, $listing) ?? $fits[$key];
        }
        $needs = array_filter($judged, static fn(WholeWordFit $fit): bool => $fit->showTitle !== $fit->currentShowTitle);
        $cuts = array_map(
            static fn(WholeWordFit $fit): string => $fit->showTitle,
            array_filter($needs, static fn(WholeWordFit $fit): bool => $fit->fits()),
        );
        usort($cuts, static fn(string $a, string $b): int => strlen($a) <=> strlen($b));
        $shared = $needs !== [] && count($needs) === count($judged) ? ($cuts[0] ?? null) : null;
        foreach (array_diff_key($needs, $earlier) as $key => $fit) {
            if ($shared !== null) {
                $this->matchShowTitle($key, $fit, $shared);
            } elseif ($fit->fits()) {
                $this->unmatchedShowTitles[$key] = true;
            }
        }
        foreach ($earlier as $key => $longer) {
            $fit = $fits[$key];
            if ($shared !== null && ($fit->currentShowTitle === $shared || $this->matchShowTitle($key, $fit, $shared, $longer))) {
                continue;
            }
            $this->earlierShowTitles[$key] = $longer;
        }
    }

    /**
     * The fit of an episode an earlier run cut, as it would be with the longer show's title `$longer`
     * in place of its own, or null when its name does not hold its own show's title where the fit
     * found it.
     */
    private function wholeShowTitleFit(string $path, WholeWordFit $fit, string $longer, int $targetLength, TitleCutRules $rules, SidecarFolderListing $listing): ?WholeWordFit
    {
        $name = basename($path);
        $at = strpos($name, $fit->currentShowTitle);
        if ($at === false) {
            return null;
        }
        $whole = $this->renamedNameFitter->shorten(dirname($path) . '/' . substr_replace($name, $longer, $at, strlen($fit->currentShowTitle)), $targetLength, $rules, $listing);

        return $whole->currentShowTitle === $longer ? $whole : null;
    }

    /**
     * Gives the file the folder's shared show's title when it is a cut of the file's own, so its
     * episode title is then cut only as far as its path still needs, and says whether the file can
     * have it. A file whose own fit cuts its show's title less is noted, so its result says why,
     * with `$whole`, the show's title the shared one is a cut of, which is the file's own unless an
     * earlier run cut it.
     */
    private function matchShowTitle(string $key, WholeWordFit $fit, string $shared, ?string $whole = null): bool
    {
        if (WholeWordCut::shorterCut($fit->currentShowTitle, $shared) === null) {
            return false;
        }
        $this->seriesShowTitles[$key] = $shared;
        if ($fit->showTitle !== $shared) {
            $this->cutFurtherToMatch[$key] = $whole ?? $fit->currentShowTitle;
        }

        return true;
    }

    /** Where a file is now whose title folder an earlier file of this run had Sonarr or Radarr move. */
    #[\Override]
    public function relocatedSource(string $path): ?string
    {
        return $this->runOptions->isDryRun() ? null : $this->titleFolders->relocated($path);
    }

    /**
     * Shortens the file's titles at whole words so its client path fits the target with room
     * for its sidecars, and renames the sidecars with it, which the run lists as no files of
     * their own. A name that cannot fit fails, with a recommendation to shorten its folder, and
     * a name another file of the folder has or would get fails too. With Shorten the Title Folder
     * on, a name that cannot fit first has its title folder shortened through Sonarr or Radarr,
     * once for its title, and is then fitted in the shorter folder.
     *
     * @param TaskRunFile $taskRunFile
     * @return Result<ProcessOutcome>
     */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $listedPath = $taskRunFile->getRealPath();
        $realPath = $this->relocatedSource($listedPath) ?? $listedPath;

        $targetLength = $this->targetLength();
        $rules = $this->rulesFor($listedPath);
        $fit = $this->renamedNameFitter->shorten($realPath, $targetLength, $rules);
        $key = PathNormalizer::onDiskKey($listedPath);
        if (isset($this->earlierShowTitles[$key])) {
            return $this->cutEarlierOutcome($realPath, $fit, $this->earlierShowTitles[$key]);
        }
        // A file an earlier file of its title had moved with the folder fits through that folder.
        $plan = $realPath === $listedPath ? null : $this->titleFolders->planOf($listedPath);
        // Where the file is on the disk. A dry run measures the file in the shorter title folder
        // it would have, which does not exist yet, so its sidecars and the other files of its
        // folder are read where they are.
        $diskPath = $realPath;
        if ($fit->fittedName === null && $this->shortensTitleFolder() && TitleFolderShortening::folderCanHelp($fit)) {
            $throughFolder = $this->throughTitleFolder($realPath, $fit, $targetLength, $rules);
            if ($throughFolder instanceof Result) {
                return $throughFolder;
            }
            [$plan, $realPath, $fit] = $throughFolder;
            if (!$this->runOptions->isDryRun()) {
                $diskPath = $realPath;
            }
        }
        if ($fit->fittedName === null) {
            return isset($this->unmatchedShowTitles[$key])
                ? $this->unmatchedOutcome($realPath, $fit, $targetLength, $plan)
                : $this->tooLongOutcome($realPath, $fit, $rules, $targetLength, $plan);
        }
        $helped = $plan !== null && $plan->changes() && isset($plan->helped[PathNormalizer::onDiskKey($listedPath)]);
        if ($helped) {
            $plan->fitted[] = basename($listedPath);
        }
        if (!$fit->shortened()) {
            $length = $this->mountMapResolver->clientPathLength($realPath);
            if ($helped) {
                // Its path changed with its folder, so the run claims it before it says so.
                $claim = $this->claimFileForMutation($taskRunFile);

                return $claim->isFailureOrNoOp() ? $claim : $this->fitsInShorterFolderOutcome($realPath, $length, $targetLength, $plan);
            }
            return ItemResult::unchanged(TaskSkip::of(
                self::WITHIN_TARGET,
                length: CountFormatter::withNoun($length, 'character', 'characters'),
                target: $targetLength,
            ));
        }
        $newFile = substr($realPath, 0, strlen($realPath) - strlen(basename($realPath))) . $fit->fittedName;
        $diskNewFile = substr($diskPath, 0, strlen($diskPath) - strlen(basename($diskPath))) . $fit->fittedName;

        $this->logger->info('Old Name: ' . LogText::path($realPath));
        $this->logger->info('New Name: ' . LogText::path($newFile));

        $same = $this->sameShorterNameOutcome($diskPath, $realPath, $newFile, $targetLength, $rules);
        if ($same !== null) {
            return $same;
        }
        $taken = $this->nameTakenOutcome($diskPath, $diskNewFile);
        if ($taken !== null) {
            return $taken;
        }
        $planned = $this->sidecarFiles->plan($diskPath, basename($newFile))->log($this->resultHandler, __METHOD__);
        $sidecarMoves = array_values(array_filter(
            [...($planned->isSuccess() ? $planned->getValue() : []), ...$this->sidecarFiles->folderMoves($diskPath, $diskNewFile)],
            fn(SidecarMove $move): bool => !$this->sidecarFiles->isTaken($move),
        ));

        if ($this->runOptions->isDryRun()) {
            $this->shortenedTo[PathNormalizer::onDiskKey($diskNewFile)] = basename($realPath);

            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report(self::withFolder(RenameReport::withSidecars($this->shortenedReport($fit, true, $this->cutFurtherToMatch[$key] ?? null), $sidecarMoves), $helped ? $this->folderSentence($plan) : ''))
                    ->build(),
                'Dry run: the filename would be shortened.',
                LogLevel::Verbose,
            );
        }

        // The rename happens from here, so the file is claimed now rather than during the
        // check above, with each sidecar the rename takes along.
        $claim = $this->claimFileForMutation($taskRunFile, MovedAlong::ofSidecars($sidecarMoves));
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        // The fit reserved room for every sidecar at the target, so the sidecars are checked
        // against the name limit only. The setting's own Windows limit can be below the target.
        // They are written down before the video moves, so a run stopped in between leaves them
        // for the next run to move rather than at a name no video has.
        $owed = $this->sidecarFiles->writeDown($realPath, $newFile, LongNameMode::FitFileNames)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            return Result::fileSystemFailure('Could not rename the file')->withCause($owed);
        }
        // The moves for Undo, the sidecars' with them, by the path the run was given, where the title folder
        // of the file was renamed since, as Undo reads it, and what the media manager records for the file.
        $noted = $this->writeMovesForUndo([$listedPath => $newFile], $this->sidecarFiles->movesWrittenDown($owed->getValue()))->log($this->resultHandler, __METHOD__);
        $kept = $noted->isFailure() ? $noted : $this->fileRecords->keep([$realPath => $newFile], RenamedFilePlace::Named)->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            $this->sidecarFiles->settle($owed->getValue());

            return Result::fileSystemFailure('Could not rename the file')->withCause($kept);
        }
        try {
            $renamed = $this->fileTransfer->rename($realPath, $newFile)->log($this->resultHandler, __METHOD__);
            if ($renamed->isFailure()) {
                $this->sidecarFiles->settle($owed->getValue());

                return Result::fileSystemFailure('Could not rename the file')->withCause($renamed);
            }
            $this->shortenedTo[PathNormalizer::onDiskKey($newFile)] = basename($realPath);
            $this->titleFolders->recordShortened($newFile, $realPath)->log($this->resultHandler, __METHOD__);

            $this->logger->verbose('The task succeeds.');

            $sidecars = $this->sidecarFiles->renameWith($realPath, $newFile, LongNameMode::FitFileNames)->log($this->resultHandler, __METHOD__);
            $this->sidecarFiles->followed($owed->getValue());
            $moved = $sidecars->isSuccess() ? $sidecars->getValue() : [];

            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markChanged()
                    ->markNeedsUpdate()
                    ->withOutputs([
                        new OutputFile($newFile, OutputKind::Move),
                        ...OutputFile::movedSidecars($moved),
                    ])
                    ->report(self::withFolder(RenameReport::withSidecars($this->shortenedReport($fit, false, $this->cutFurtherToMatch[$key] ?? null), $moved), $helped ? $this->folderSentence($plan) : ''))
                    ->build(),
            );
        } finally {
            // A step that threw leaves no row under this worker, which may go on to other jobs.
            $this->sidecarFiles->release($owed->getValue());
        }
    }

    /**
     * The run's closing sentence: which title folders Shorten the Title Folder renamed or kept, how
     * many files failed because their show's title would no longer match, which files an earlier
     * run cut differently, and which folders to shorten for the files that still did not fit, or ''
     * when every file fit and no title folder was planned. {@see ShortenClosingNote} keeps each
     * list to three names.
     */
    #[\Override]
    public function closingNote(): string
    {
        return ShortenClosingNote::of($this->runOptions->isDryRun(), $this->tooLongCount, $this->foldersToShorten, $this->titleFolders->plans(), $this->unmatchedCount, $this->earlierCutNames);
    }

    /** Whether this run shortens a title folder for a file that cannot fit otherwise. */
    private function shortensTitleFolder(): bool
    {
        return Cast::toBool($this->taskRunOptions->get(self::OPTION_SHORTEN_TITLE_FOLDER, self::DEFAULT_SHORTEN_TITLE_FOLDER), self::DEFAULT_SHORTEN_TITLE_FOLDER);
    }

    /**
     * The title folder's plan for a file that cannot fit with its own name cut to its floors, with
     * where the file is, or would be, once the folder is shorter and its fit there. A real run has
     * Sonarr or Radarr move the folder at the title's first such file, as {@see moveTitleFolder()}
     * does, and a folder that has to wait defers every file that needs it. A plan that keeps the
     * folder's name leaves the path and the fit as they were.
     *
     * @return Result<ProcessOutcome>|array{TitleFolderPlan, string, WholeWordFit}
     */
    private function throughTitleFolder(string $realPath, WholeWordFit $fit, int $targetLength, TitleCutRules $rules): Result|array
    {
        $floor = Cast::toInt($this->taskRunOptions->get(self::OPTION_FEWEST_FOLDER_TITLE_CHARACTERS, self::DEFAULT_FEWEST_FOLDER_TITLE_CHARACTERS), self::DEFAULT_FEWEST_FOLDER_TITLE_CHARACTERS);
        $plan = $this->titleFolders->plan($realPath, $targetLength, $rules, $floor);
        $dryRun = $this->runOptions->isDryRun();
        if ($plan->waits !== null) {
            return Result::successWithObject($plan->waits);
        }
        if ($plan->state === TitleFolderPlan::PLANNED && !$plan->asked) {
            $settled = $dryRun ? null : $this->moveTitleFolder($plan);
            if ($settled !== null) {
                return $settled;
            }
            if ($dryRun) {
                $this->titleFolders->move($plan, true, $this->runOptions->isAskConnectionsToRescan());
            }
        }
        if (!$plan->changes()) {
            return [$plan, $realPath, $fit];
        }
        if ($dryRun) {
            return [$plan, TitleFolderShortening::pathUnder($plan, $realPath), $this->titleFolders->fitUnder($plan, $realPath, $targetLength, $rules)];
        }
        $moved = $this->titleFolders->relocated($realPath);
        if ($plan->state !== TitleFolderPlan::MOVED || $moved === null) {
            return [$plan, $realPath, $fit];
        }

        return [$plan, $moved, $this->renamedNameFitter->shorten($moved, $targetLength, $rules)];
    }

    /**
     * Has Sonarr or Radarr move the planned title folder while the run holds the folder and every
     * file below it, as the other tasks that rename a title folder do. It waits for a file another
     * run has in work and holds the others meanwhile, so a run on the whole library does not go on
     * to the next one. The file whose turn it is, is claimed for its own rename once the folder
     * has moved and the claim of the folder is given back.
     *
     * @return Result<ProcessOutcome>|null The outcome of a file whose title folder stays, or null once the move was asked for.
     */
    private function moveTitleFolder(TitleFolderPlan $plan): ?Result
    {
        $refused = $this->folderRefusal($plan->titlePath)->log($this->resultHandler, __METHOD__);
        if ($refused->isFailure()) {
            return Result::databaseFailure('Could not read the safety policies')->withCause($refused);
        }
        if ($refused->getValue() !== null) {
            $plan->keptBecause('a safety policy protects a file in it');

            return Result::successWithObject($refused->getValue());
        }
        $unfinished = $this->titleFolders->unfinishedMove($plan->manager);
        if ($unfinished !== null) {
            $why = sprintf('%s had not finished moving "%s", an earlier title folder of this run', $plan->manager, $unfinished);
            $plan->waits = ProcessOutcome::deferred(FileUseCause::Other, reason: sprintf('%s, so it was not asked to move this one. Retry it once %s has finished.', $why, $plan->manager))
                ->withReport(FileReport::summary('Deferred: ' . $plan->manager . ' has not finished an earlier move'));
            $plan->keptBecause($why);

            return Result::successWithObject($plan->waits);
        }
        $claimed = $this->claimFolder($plan->titlePath, static fn(): array => MovedAlong::filesBelow($plan->titlePath));
        if ($claimed->isFailure()) {
            $plan->keptBecause('the files in it could not be claimed for the move');

            return Result::databaseFailure('Could not hold the files of the title folder for the move')->withCause($claimed);
        }
        $claim = $claimed->getValue();
        if (!$claim->isHeld()) {
            return $this->waitsForAFile($plan, $claim->inWork, TitleFolderFileUse::heldByAnotherRun($plan->titlePath, $claim));
        }
        try {
            $inspector = $this->runOptions->isCheckFileUse() ? $this->getFileUseInspector() : null;
            $inUse = $inspector === null ? null : (new TitleFolderFileUse($inspector))->firstInUse($plan->titlePath);
            if ($inUse !== null) {
                return $this->waitsForAFile($plan, $inUse['path'], TitleFolderFileUse::deferral($inUse['path'], $inUse['verdict']));
            }
            // Written down before Sonarr or Radarr is asked, so a run stopped after the folder moved has
            // Finish Stopped Renames follow it, and so the Undo gives each file its long name back in the
            // shorter folder, which keeps its name, because Sonarr or Radarr holds the title there.
            $planned = $plan->newTitlePath;
            if ($planned !== '') {
                RenameMoveList::recordFolder($this->getResultRecorder(), $plan->titlePath, $planned);
            }
            $this->titleFolders->move($plan, false, $this->runOptions->isAskConnectionsToRescan());
            $movedTo = $plan->state === TitleFolderPlan::MOVED ? $plan->newTitlePath : '';
            if ($planned !== '' && $movedTo !== $planned) {
                RenameMoveList::takeBackFolder($this->getResultRecorder(), $plan->titlePath, $planned);
            }
            if ($movedTo !== '' && $movedTo !== $planned) {
                RenameMoveList::recordFolder($this->getResultRecorder(), $plan->titlePath, $movedTo);
            }
        } finally {
            $this->releaseFolder($claim);
        }

        return null;
    }

    /**
     * Keeps the folder's name for this run, and defers every file that needs it shorter, so a
     * retry moves the folder once the file is free.
     *
     * @return Result<ProcessOutcome>
     */
    private function waitsForAFile(TitleFolderPlan $plan, string $path, ProcessOutcome $outcome): Result
    {
        $plan->waits = $outcome;
        $plan->keptBecause(PathNormalizer::equalsOnDisk($path, $plan->titlePath) ? 'another task is moving it' : 'the file ' . basename($path) . ' in it is in use');
        $this->logger->info('Deferred the title folder ' . LogText::path($plan->titlePath) . ': ' . $outcome->deferredReason, LogCategory::forClass(self::class));

        return Result::successWithObject($outcome);
    }

    /**
     * The failed outcome of a file that fits only with its show's title cut, which the other
     * episodes in its folder do not need, so its name would no longer line up with theirs. The
     * report says which cut it would need and how to make room for the show's title whole, and
     * notes the folder to shorten for the closing sentence. `$fit` keeps the show's title whole.
     *
     * @return Result<ProcessOutcome>
     */
    private function unmatchedOutcome(string $realPath, WholeWordFit $fit, int $targetLength, ?TitleFolderPlan $plan): Result
    {
        $this->unmatchedCount++;
        $withShowCut = $this->renamedNameFitter->shorten($realPath, $targetLength, $this->rules());
        $lines = [
            self::pathLine($fit),
            sprintf(
                'It fits only with its show\'s title cut to "%s", which the other episodes in the folder do not need, so their names would no longer line up.',
                $withShowCut->showTitle,
            ),
            match (true) {
                $plan !== null && !$plan->changes() => sprintf(NameMark::fromStars('*Shorten the Title Folder* leaves the folder "%s" as it is, because %s.'), $plan->oldName(), $plan->reason),
                $this->shortensTitleFolder()       => 'To keep the show\'s title whole, give the series a shorter folder name in Sonarr.',
                default                             => NameMark::fromStars('To keep the show\'s title whole, turn on *Shorten the Title Folder*, or give the series a shorter folder name in Sonarr.'),
            },
            ...$this->folderAdvice($realPath, $fit),
        ];

        return self::failed($this->runOptions->isDryRun() ? self::WOULD_BE_SHOW_TITLE_UNMATCHED : self::SHOW_TITLE_UNMATCHED, $lines);
    }

    /**
     * The failed outcome of a file whose show's title an earlier run cut shorter than `$longer`, the
     * show's title another episode in its folder has. The task only shortens names, so it cannot
     * give the longer one back, and the report says whether that one would fit at all and how to
     * make the names match. The closing sentence names the file.
     *
     * @return Result<ProcessOutcome>
     */
    private function cutEarlierOutcome(string $realPath, WholeWordFit $fit, string $longer): Result
    {
        $this->earlierCutNames[] = basename($realPath);
        $backUnits = $fit->pathUnits - MountMapResolver::utf16Length($fit->currentShowTitle) + MountMapResolver::utf16Length($longer);
        $fitsBack = $backUnits <= $fit->allowedPathUnits();
        $lines = [
            sprintf('Its show\'s title is "%s", and the other episodes in the folder have "%s".', $fit->currentShowTitle, $longer),
            $fitsBack
                ? 'This task only shortens names, so it does not give the file the longer show\'s title back.'
                : sprintf(
                    'With their show\'s title the path would be %s, more than the %d it can have, so the longer show\'s title cannot be put back.',
                    CountFormatter::withNoun($backUnits, 'character', 'characters'),
                    $fit->allowedPathUnits(),
                ),
            $fitsBack
                ? 'To make the names match, rename the file in Sonarr, which gives it its whole name, and run this task again.'
                : NameMark::fromStars('To make the names match, make room with *Shorten the Title Folder* or a shorter folder name for the series in Sonarr, then rename the file in Sonarr, which gives it its whole name, and run this task again.'),
        ];

        return self::failed($this->runOptions->isDryRun() ? self::WOULD_BE_SHOW_TITLE_CUT_EARLIER : self::SHOW_TITLE_CUT_EARLIER, $lines);
    }

    /**
     * A failed outcome whose report has `$summary` under the file's whole current name and each of
     * `$lines` below it.
     *
     * @param list<string> $lines
     * @return Result<ProcessOutcome>
     */
    private static function failed(string $summary, array $lines): Result
    {
        $report = FileReport::summary($summary)->withCode(FileReport::CODE_WHOLE_NAME);
        foreach ($lines as $line) {
            $report = $report->withDetail(FileReportDetail::text($line));
        }

        return Result::successWithObject(
            ProcessOutcome::failed()->withReport($report),
            $report->toLogLine(),
            LogLevel::Info,
        );
    }

    /** The sentence that says how long the path is, how long it may be, and how much the folders take. */
    private static function pathLine(WholeWordFit $fit): string
    {
        return sprintf(
            'The path is %s, and it has to be %d or fewer%s. The folders take %d of its characters.',
            CountFormatter::withNoun($fit->pathUnits, 'character', 'characters'),
            $fit->allowedPathUnits(),
            $fit->reserveUnits > 0 ? sprintf(', so that a file ending in %s beside it also fits within %d', $fit->reserveSuffix, $fit->pathLimit) : '',
            $fit->folderUnits,
        );
    }

    /**
     * The outcome of a file that fits with its whole name only because Shorten the Title Folder
     * shortened its title folder, or in a dry run would. Its path changes with the folder, so it
     * counts as a file that would change, or as renamed with its new path as the run's output,
     * though its own name stays, and its row says which folder made the room.
     *
     * @return Result<ProcessOutcome>
     */
    private function fitsInShorterFolderOutcome(string $realPath, int $length, int $targetLength, TitleFolderPlan $plan): Result
    {
        $dryRun = $this->runOptions->isDryRun();
        $report = FileReport::summary(sprintf(
            'The path %s %s in the shorter title folder, within the limit of %d.',
            $dryRun ? 'would be' : 'is',
            CountFormatter::withNoun($length, 'character', 'characters'),
            $targetLength,
        ))->withDetail(FileReportDetail::text($this->folderSentence($plan)));
        $outcome = new ProcessOutcomeBuilder();
        if ($dryRun) {
            return Result::successWithObject($outcome->markWouldChange()->report($report)->build(), 'Dry run: the title folder would be shortened.', LogLevel::Verbose);
        }

        return Result::successWithObject(
            $outcome->markChanged()->markNeedsUpdate()->withOutputs([new OutputFile($realPath, OutputKind::Move)])->report($report)->build(),
        );
    }

    /** The sentence a file's row adds about the title folder the plan shortened, or in a dry run would. */
    private function folderSentence(TitleFolderPlan $plan): string
    {
        return $this->runOptions->isDryRun()
            ? sprintf('The title folder "%s" would be renamed to "%s" through %s, which would let the file fit.', $plan->oldName(), $plan->newName, $plan->manager)
            : sprintf('The title folder "%s" was renamed to "%s" through %s, which let the file fit.', $plan->oldName(), $plan->newName, $plan->manager);
    }

    /** The report with the sentence about the title folder as its last detail, or as it is when there is none. */
    private static function withFolder(FileReport $report, string $sentence): FileReport
    {
        return $sentence === '' ? $report : $report->withDetail(FileReportDetail::text($sentence));
    }

    /** The path length this run fits each file to, from its options. */
    private function targetLength(): int
    {
        return Cast::toInt(
            $this->taskRunOptions->get('target_path_length', self::DEFAULT_TARGET_PATH_LENGTH),
            self::DEFAULT_TARGET_PATH_LENGTH,
        );
    }

    /**
     * The cut rules of the file at `$path`, as the run found it: with the show's title every episode
     * in its folder gets, or with the show's title kept whole when a cut one would no longer match.
     */
    private function rulesFor(string $path): TitleCutRules
    {
        $key = PathNormalizer::onDiskKey($path);

        return isset($this->unmatchedShowTitles[$key])
            ? $this->rules()->withoutShowTitleCut()
            : $this->rules()->forSeries($this->seriesShowTitles[$key] ?? null);
    }

    /** The cut rules of this run, from its options. */
    private function rules(): TitleCutRules
    {
        return new TitleCutRules(
            Cast::toInt($this->taskRunOptions->get(self::OPTION_FEWEST_TITLE_CHARACTERS, self::DEFAULT_FEWEST_TITLE_CHARACTERS), self::DEFAULT_FEWEST_TITLE_CHARACTERS),
            Cast::toBool($this->taskRunOptions->get('shorten_show_title', self::DEFAULT_SHORTEN_SHOW_TITLE), self::DEFAULT_SHORTEN_SHOW_TITLE),
            Cast::toInt($this->taskRunOptions->get(self::OPTION_FEWEST_SHOW_TITLE_CHARACTERS, self::DEFAULT_FEWEST_SHOW_TITLE_CHARACTERS), self::DEFAULT_FEWEST_SHOW_TITLE_CHARACTERS),
        );
    }

    /**
     * The failed outcome of a file whose shorter name another file of its folder would get from
     * this run too, or null when no other file would. Both files fail, because the first to be
     * renamed would lose the words that tell it from the other and the second would then fail
     * on a name already taken. The other file's own row says the same of this one.
     *
     * `$diskPath` is where the file is, and `$realPath` where the run measures it, which in a dry
     * run that would shorten the title folder is the same file in the shorter folder.
     *
     * @return Result<ProcessOutcome>|null
     */
    private function sameShorterNameOutcome(string $diskPath, string $realPath, string $newFile, int $targetLength, TitleCutRules $rules): ?Result
    {
        $folder = PathNormalizer::onDiskKey(dirname($realPath));
        $this->shorterNamesByFolder[$folder] ??= $this->shorterNamesIn(dirname($diskPath), dirname($realPath), $targetLength, $rules);
        $others = array_values(array_filter(
            $this->shorterNamesByFolder[$folder][PathNormalizer::onDiskKey($newFile)] ?? [],
            static fn(string $name): bool => PathNormalizer::onDiskKey(PathNormalizer::join(dirname($diskPath), $name)) !== PathNormalizer::onDiskKey($diskPath),
        ));
        if ($others === []) {
            return null;
        }

        $dryRun = $this->runOptions->isDryRun();
        $report = FileReport::summary($dryRun ? self::WOULD_BE_SAME_SHORTER_NAME : self::SAME_SHORTER_NAME)
            ->withDetail(FileReportDetail::text(sprintf(
                'Its shorter name would be "%s", which is also the shorter name of "%s" in the same folder, so neither file %s renamed. Shorten one of the two names by hand, so that the words that tell them apart stay.',
                basename($newFile),
                $others[0],
                $dryRun ? 'would be' : 'is',
            )));

        return Result::successWithObject(
            ProcessOutcome::failed()->withReport($report),
            $report->toLogLine(),
            LogLevel::Info,
        );
    }

    /**
     * The shorter name each file of the folder would get under this run's limit and rules, with
     * the names of the files that would get it, keyed by the shorter path's on-disk key. A
     * sidecar of a video follows its video, so only the files the run lists as its own are
     * measured, and a file that fits already or cannot fit gets no shorter name. The files are
     * listed in `$folder` and measured in `$measuredFolder`, which a dry run that would shorten
     * the title folder names, because that folder does not exist yet.
     *
     * @return array<string, list<string>>
     */
    private function shorterNamesIn(string $folder, string $measuredFolder, int $targetLength, TitleCutRules $rules): array
    {
        $listed = $this->sidecarFiles->folderNames($folder)->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return [];
        }
        $listing = new SidecarFolderListing();
        $listing->remember($measuredFolder, $listed->getValue());
        $names = [];
        $paths = array_map(static fn(string $name): string => PathNormalizer::join($measuredFolder, $name), $listed->getValue());
        foreach (SidecarFiles::withoutSidecars($paths) as $path) {
            $fileRules = $rules->forSeries($this->seriesShowTitles[PathNormalizer::onDiskKey(PathNormalizer::join($folder, basename($path)))] ?? null);
            $fit = $this->renamedNameFitter->shorten($path, $targetLength, $fileRules, $listing);
            if ($fit->fittedName !== null && $fit->shortened()) {
                $names[PathNormalizer::onDiskKey(PathNormalizer::join($measuredFolder, $fit->fittedName))][] = basename($path);
            }
        }

        return $names;
    }

    /**
     * The failed outcome of a file whose shorter name another file already has, on the disk or
     * earlier in this run, or null when the name is free. The file keeps its name, and so do its
     * sidecars, because a rename onto that name would fail or replace the other file. The report
     * says only that, because the folder advice for a name that is too long does not apply.
     *
     * @return Result<ProcessOutcome>|null
     */
    private function nameTakenOutcome(string $realPath, string $newFile): ?Result
    {
        $key = PathNormalizer::onDiskKey($newFile);
        if ($key === PathNormalizer::onDiskKey($realPath)) {
            return null;
        }
        $shortenedFrom = $this->shortenedTo[$key] ?? null;
        $onDisk = file_exists(WindowsLongPath::forPhp($newFile)) || is_link(WindowsLongPath::forPhp($newFile));
        if ($shortenedFrom === null && !$onDisk) {
            return null;
        }

        $dryRun = $this->runOptions->isDryRun();
        $reason = $dryRun && $shortenedFrom !== null && !$onDisk
            ? sprintf('Its shorter name would be "%s", which this run would give the file "%s" first, so this file would keep its name.', basename($newFile), $shortenedFrom)
            : sprintf('Its shorter name would be "%s", which another file in the same folder already has, so this file keeps its name.', basename($newFile));
        $report = FileReport::summary($dryRun ? self::WOULD_BE_NAME_TAKEN : self::NAME_TAKEN)
            ->withDetail(FileReportDetail::text($reason));

        return Result::successWithObject(
            ProcessOutcome::failed()->withReport($report),
            $report->toLogLine(),
            LogLevel::Info,
        );
    }

    /**
     * What the shortened name kept and the path it now fits, for the task monitor, which
     * shows the whole new name with the cut words marked.
     */
    private function shortenedReport(WholeWordFit $fit, bool $dryRun, ?string $matchedFrom): FileReport
    {
        $keep = $dryRun ? 'would keep' : 'keeps';
        $parts = [];
        if ($fit->titleCharacters > 0) {
            $parts[] = self::keptCharacters($fit->titleKind->phrase(), $keep, $fit->titleCharactersKept, $fit->titleCharacters);
        }
        if ($fit->showTitleCut()) {
            // A show's title cut to match counts the characters of the whole one, which an earlier run may have cut.
            $toMatch = $matchedFrom !== null && $fit->showTitleMatchesSeries;
            $parts[] = self::keptCharacters(FileNameTitleKind::Show->phrase(), $keep, $fit->showCharactersKept, $toMatch ? WholeWordCut::characters($matchedFrom) : $fit->showCharacters)
                . ($toMatch ? ' to match the other episodes in its folder' : '');
        }
        $parts[] = sprintf('the path %s %s, within the limit of %d', $dryRun ? 'would be' : 'is', CountFormatter::withNoun($fit->fittedPathUnits, 'character', 'characters'), $fit->pathLimit);
        $last = array_pop($parts);
        $report = FileReport::summary(ucfirst(implode(', ', [...$parts, 'and ' . $last])) . '.')->withCode(FileReport::CODE_WHOLE_NAME);

        return RenameReport::withNewName($report, $dryRun, (string) $fit->fittedName);
    }

    /**
     * "the episode title keeps 22 of its 64 characters", or "keeps all 12 of its characters" when
     * nothing was cut.
     */
    private static function keptCharacters(string $title, string $keep, int $kept, int $total): string
    {
        if ($kept >= $total) {
            return sprintf('%s %s %s', $title, $keep, $total === 1 ? 'its one character' : sprintf('all %d of its characters', $total));
        }

        return sprintf('%s %s %d of its %s', $title, $keep, $kept, CountFormatter::withNoun($total, 'character', 'characters'));
    }

    /**
     * The failed outcome of a file that cannot fit, whose report says how long its path is,
     * how long it would have to be, and how much the folders take, and recommends shortening
     * the longest folder under the library's root. The task monitor shows these lines under
     * the file's whole current name.
     *
     * @return Result<ProcessOutcome>
     */
    private function tooLongOutcome(string $realPath, WholeWordFit $fit, TitleCutRules $rules, int $targetLength, ?TitleFolderPlan $plan = null): Result
    {
        $this->tooLongCount++;

        $lines = [self::pathLine($fit)];
        $title = $fit->titleKind->phrase();
        if ($fit->notUtf8) {
            $lines[] = 'The name is not UTF-8 text, so it is never shortened.';
        } elseif ($fit->neverCut) {
            $lines[] = 'A subtitle is never shortened on its own, because a shorter name would no longer pair it with its video.';
        } elseif ($fit->fewestWouldNotBeShorter) {
            $lines[] = sprintf(
                'A cut of %s that keeps at least %s would not make the name shorter, because the three dots that mark it are as long as what it drops, so the title is never cut.',
                $title,
                CountFormatter::withNoun($rules->fewestTitleCharacters, 'character', 'characters'),
            );
        } elseif ($fit->titleCharacters > 0 && !$fit->titleCanBeCut()) {
            $lines[] = $fit->titleCharacters <= $rules->fewestTitleCharacters
                ? sprintf(
                    NameMark::fromStars('%s has %s, no more than the %d of *Fewest Characters Kept in the Title*, so it is never cut.'),
                    ucfirst($title),
                    CountFormatter::withNoun($fit->titleCharacters, 'character', 'characters'),
                    $rules->fewestTitleCharacters,
                )
                : sprintf(
                    NameMark::fromStars('%s has %s, and a cut after a whole word that keeps the %d of *Fewest Characters Kept in the Title* would keep every word, so it is never cut.'),
                    ucfirst($title),
                    CountFormatter::withNoun($fit->titleCharacters, 'character', 'characters'),
                    $rules->fewestTitleCharacters,
                );
        }

        if ($fit->pastNameLimit()) {
            $lines[] = sprintf(
                'Even with the fewest characters kept, the name needs %s, past the %d a file name can hold, so a shorter folder does not help.',
                FittedFileName::measure($fit->fewestNameLength, $fit->unit),
                FittedFileName::MAX_LENGTH,
            );
        } else {
            $lines = [...$lines, ...$this->folderAdvice($realPath, $fit)];
        }

        if (!$rules->shortenShowTitle && $fit->showCharacters > $rules->fewestShowTitleCharacters) {
            $withShow = $this->renamedNameFitter->shorten($realPath, $targetLength, $rules->withShowTitleCut());
            if ($withShow->fits()) {
                $lines[] = sprintf(
                    NameMark::fromStars('With *Shorten the Show\'s Title* turned on, the name would fit, because the show\'s title would keep %d of its %s.'),
                    $withShow->showCharactersKept,
                    CountFormatter::withNoun($withShow->showCharacters, 'character', 'characters'),
                );
            } elseif (!$withShow->pastNameLimit() && $withShow->lossAtFloors() < $fit->lossAtFloors()) {
                $lines[] = sprintf(
                    NameMark::fromStars('With *Shorten the Show\'s Title* turned on, the show\'s title could lose words too, and the folder would then have to lose only %s.'),
                    CountFormatter::withNoun($withShow->lossAtFloors(), 'character', 'characters'),
                );
            }
        }

        if ($plan !== null && !$plan->changes()) {
            $lines[] = sprintf(NameMark::fromStars('*Shorten the Title Folder* leaves the folder "%s" as it is, because %s.'), $plan->oldName(), $plan->reason);
        }

        return self::failed($this->runOptions->isDryRun() ? self::WOULD_BE_TOO_LONG : self::TOO_LONG, $lines);
    }

    /**
     * The sentences that recommend shortening the longest folder under the library's root,
     * with how much it would have to lose to keep the fewest words and the whole title, and
     * that note the folder for the run's closing sentence.
     *
     * @return list<string>
     */
    private function folderAdvice(string $realPath, WholeWordFit $fit): array
    {
        $folder = $this->longestFolder(dirname($realPath));
        if ($folder === null) {
            return [];
        }
        $length = MountMapResolver::utf16Length($folder);
        $title = $fit->titleKind->phrase();
        $cut = $fit->titleCanBeCut() || $fit->showTitleCut();
        $need = $cut ? $fit->lossAtFloors() : $fit->lossForWholeName();
        $previous = $this->foldersToShorten[$folder] ?? null;
        $this->foldersToShorten[$folder] = [
            'loss'   => max($need, $previous['loss'] ?? 0),
            'enough' => ($previous['enough'] ?? true) && $need < $length,
        ];

        $lines = [sprintf('Shorten the name of the folder "%s", whose name is %s long.', $folder, CountFormatter::withNoun($length, 'character', 'characters'))];
        if ($cut) {
            $kept = [];
            if ($fit->titleCanBeCut()) {
                $kept[] = sprintf('the first %d characters of %s', $fit->titleCharactersKept, $title);
            }
            if ($fit->showTitleCut()) {
                $kept[] = sprintf('the first %d characters of the show\'s title', $fit->showCharactersKept);
            }
            $lines[] = self::lossSentence('To keep ' . self::listed($kept), $need, $length);
        }
        $whole = $fit->neverCut || $fit->titleCharacters === 0 ? 'the whole name' : $fit->titleKind->wholePhrase();
        $lines[] = self::lossSentence('To keep ' . $whole, $fit->lossForWholeName(), $length);

        return $lines;
    }

    /** How many characters a folder of `$length` would have to lose for what `$toKeep` names, and whether its name has that many. */
    private static function lossSentence(string $toKeep, int $loss, int $length): string
    {
        return sprintf(
            '%s, it would have to lose %s%s.',
            $toKeep,
            CountFormatter::withNoun($loss, 'character', 'characters'),
            $loss < $length ? '' : ', which is more than its name has',
        );
    }

    /**
     * The name of the longest folder between the library's root and `$folder`, which is
     * usually the show's or the movie's folder. A folder in no library offers each of its
     * folders.
     */
    private function longestFolder(string $folder): ?string
    {
        $folder = PathNormalizer::normalize($folder);
        $root = '';
        foreach ($this->libraryPathGuard->configuredLibraryRoots() as $candidate) {
            $candidate = PathNormalizer::normalize($candidate);
            if (strlen($candidate) > strlen($root) && PathNormalizer::isAncestorOrEqualOnDisk($candidate, $folder)) {
                $root = $candidate;
            }
        }
        $longest = null;
        foreach (explode('/', ltrim(substr($folder, strlen($root)), '/')) as $name) {
            if ($name !== '' && ($longest === null || MountMapResolver::utf16Length($name) > MountMapResolver::utf16Length($longest))) {
                $longest = $name;
            }
        }

        return $longest;
    }

    /**
     * The parts joined as a sentence lists them: "a", "a and b", or "a, b, and c".
     *
     * @param list<string> $parts
     */
    private static function listed(array $parts): string
    {
        $last = array_pop($parts);
        if ($parts === []) {
            return (string) $last;
        }

        return implode(', ', $parts) . (count($parts) > 1 ? ',' : '') . ' and ' . $last;
    }
}
