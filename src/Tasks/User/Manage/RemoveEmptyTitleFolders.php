<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRunWatch;
use App\Core\Files\FilesystemLink;
use App\Core\Files\FolderListing;
use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\SystemFolderNames;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Contracts\ProvidesOwnFilesInterface;
use App\Tasks\Batch\Contracts\RunCompletionProcessorInterface;
use App\Tasks\Batch\Contracts\SettlesFoundPathsInterface;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Processors\NarrowsInBuffers;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;

/**
 * Removes the series, season, and movie folders, and every other title folder, that hold no file.
 *
 * A folder is empty when it holds nothing but empty folders and the files an operating system or a
 * NAS writes by itself into any folder it shows, `.DS_Store`, `Thumbs.db`, `desktop.ini`, and the
 * like, and the `@eaDir` and `.AppleDouble` folders. Any other file, a link, a picture, an NFO file,
 * or a subtitle included, keeps the folder. A title folder that is empty goes whole, and in a title
 * folder that holds files each empty season folder goes. A library's own folder, and a folder
 * between it and its titles, never goes.
 *
 * The run lists its folders itself, one listing for each folder it passes, and stops reading a folder
 * at its first file. Each folder then passes the safety policies of its title as a file does, and is
 * checked again when its turn comes, because a program may have put a file in it since.
 * With Skip Files in Use on, a folder whose modified time is less than two minutes old stays, because
 * a program may be about to put a file in it, as Sonarr makes a season folder just before it moves an
 * episode in. The library keeps its title rows, because a scan never deletes a title.
 *
 * No media manager is asked, because Sonarr and Radarr hold no file of an empty folder, and one asked
 * to rescan a series or a movie whose folder is gone makes the folder again while its Create Empty
 * Folders setting is on. With Ask Connections to Rescan on, each media server gets a library scan of
 * the folder that held the removed one, so a series or a movie it showed for the empty folder goes.
 */
#[ReadsConnections(through: [ConnectionRunWatch::class])]
#[Task(
    key          : 'cc2632c1',
    label        : 'Remove Empty Title Folders',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Series, season, and movie folders that hold no file are removed. A folder that holds a picture, an NFO file, a subtitle, or any other file stays.',
    changeVerb   : 'removed',
    resultWords  : ['noun' => 'folder', 'nouns' => 'folders', 'row' => 'folder', 'rows' => 'folders'],
    icon         : 'fa-folder-closed',
    category     : 'manage',
    defaults     : [
        'skip_processed' => false,
    ],
    optionsSchema: [],
    mutatesFiles : true,
    // A run on a whole library takes turns with the runs there, so no folder goes while another run
    // is about to put a file in it.
    movesFiles   : true,
    // A folder has no library identity, MediaInfo, or extension, so the file filters, the processed
    // memory, the per-file limit and delay, and the media manager options have nothing to act on.
    hiddenSharedOptions: [
        'skip_processed', 'file_source', 'include_extensions', 'exclude_extensions', 'include_filenames', 'exclude_filenames',
        'include_paths', 'exclude_paths', 'required_title_tags', 'excluded_title_tags', 'required_title_tag_mode',
        'delay_seconds', 'file_time_limit_seconds', 'log_reasoning', 'update_version_tag', 'rename_in_media_manager',
    ],
    sharedOptionDescriptions: [
        'check_file_use' => 'A folder changed in the last two minutes stays, because a program may be about to put a file in it.',
        'ask_connections_to_rescan' => 'Each media server that shows the library gets a library scan of the folder that held each removed folder. No media manager is asked.',
    ],
    takesFilesOut: true,
    removesFilesTitle: 'Deletes title and season folders that hold no file. They do not go to the trash.',
    searchTerms: ['empty folders', 'cleanup'],
)]
class RemoveEmptyTitleFolders extends AbstractBatchProcessor implements ProvidesOwnFilesInterface, SettlesFoundPathsInterface, RunCompletionProcessorInterface
{
    use NarrowsInBuffers;

    /** A folder changed this recently may be about to get a file, the window the in-use check holds a file for. */
    public const int RECENT_SECONDS = SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS;

    /** The files an operating system or a NAS writes into a folder by itself, in lower case. */
    private const array SYSTEM_FILES = ['.ds_store', 'thumbs.db', 'ehthumbs.db', 'desktop.ini', '.directory'];

    /** The folders a NAS or macOS writes into a folder by itself, in lower case. */
    private const array SYSTEM_FOLDERS = ['@eadir', '.appledouble'];

    #[SkipReason(when: 'A file was put in the folder after the run listed it, or the folder holds one the run could not read past.')]
    private const string NOT_EMPTY = 'The folder holds a file now';

    #[SkipReason(when: 'The folder is gone, as when it was removed or renamed after the run listed it.')]
    private const string GONE = 'The folder is gone';

    #[SkipReason(when: '*Skip Files in Use* is on and the folder changed in the last two minutes, so a program may be about to put a file in it.')]
    private const string RECENT = 'The folder changed in the last two minutes';

    #[SkipReason(when: 'The folder is a link to a folder elsewhere, which this task leaves, because the folder it leads to may hold files of another place.')]
    private const string LINK = 'The folder is a link';

    /** @var array<string, string> The kind of each folder the run listed, by path: title folder or season folder. */
    private array $kinds = [];

    /** @var list<string> The folders this run removed. */
    private array $removed = [];

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly LibraryRegistry $libraryRegistry,
        private readonly TitlePathResolver $titlePathResolver,
        private readonly MediaTypeClassifier $mediaTypeClassifier,
        private readonly LibraryChangeBroadcaster $libraryChangeBroadcaster,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * The empty title folders and season folders of the run's folders, and of the folders of its
     * files, a title folder before the season folders of another, each once.
     */
    #[\Override]
    public function provideFiles(BatchProgressListener $listener, ?FileMutationClaim $claim): array
    {
        $this->kinds = [];
        $this->removed = [];
        $scope = $this->runOptions->isRunAll()
            ? $this->libraryFolders()
            : array_values($this->runOptions->getDirectories());
        foreach ($scope as $folder) {
            $this->collectFrom(PathNormalizer::normalize((string) $folder));
        }
        foreach ($this->runOptions->getFiles() as $file) {
            $this->collectAround(PathNormalizer::normalize((string) $file));
        }

        return array_map(strval(...), array_keys($this->kinds));
    }

    /**
     * The folder of every library, for a run over every library. A work folder holds no titles.
     *
     * @return list<string>
     */
    private function libraryFolders(): array
    {
        $folders = [];
        foreach ($this->libraryRegistry->getLibraries() as $library) {
            foreach ($library->paths as $path) {
                $folders[] = $path->path;
            }
        }

        return $folders;
    }

    /** No folder is settled while the run lists them, so each one passes the safety policies of its title first. */
    #[\Override]
    public function settledOutcome(string $path): ?ProcessOutcome
    {
        return null;
    }

    /** The run lists its own folders, so the search that finds files never runs. */
    #[\Override]
    public function beginNarrowing(): void {}

    #[\Override]
    public function narrowBuffer(array $files): array
    {
        return $files;
    }

    #[\Override]
    public function filesAfterNarrowing(): array
    {
        return [];
    }

    /** Removes the folder when it is still empty, or says why it stays. */
    #[\Override]
    public function settlePath(string $path): ?ProcessOutcome
    {
        $kind = $this->kinds[$path] ?? null;
        if ($kind === null) {
            return null;
        }
        if (FilesystemLink::isLink($path)) {
            return ProcessOutcome::skipped()->withReport(TaskSkip::of(self::LINK));
        }
        if (!is_dir(WindowsLongPath::forPhp($path))) {
            return ProcessOutcome::skipped()->withReport(TaskSkip::of(self::GONE));
        }
        if (!self::isEmpty($path)) {
            return ProcessOutcome::skipped()->withReport(TaskSkip::of(self::NOT_EMPTY));
        }
        if ($this->runOptions->isCheckFileUse() && self::changedRecently($path)) {
            return ProcessOutcome::skipped()->withReport(TaskSkip::of(self::RECENT));
        }
        if ($this->runOptions->isDryRun()) {
            return ProcessOutcome::wouldChange()->withReport(FileReport::summary('Would remove the empty ' . $kind));
        }
        $left = $this->removeTree($path);
        if ($left !== null) {
            return ProcessOutcome::failed()->withReport(FileReport::failure(
                Result::fileSystemFailure("The empty folder could not be removed\n" . $left)->withCategory(LogCategory::forClass(self::class)),
            ));
        }
        $this->removed[] = $path;
        $this->logger->info('Removed the empty ' . $kind . ' ' . LogText::path($path), LogCategory::forClass(self::class));

        return (new ProcessOutcomeBuilder())->markChanged()
            ->report(FileReport::summary('Removed the empty ' . $kind))
            ->build();
    }

    /** Asks the media servers to scan the folders that held the removed ones, as Ask Connections to Rescan says. */
    #[\Override]
    public function afterRun(): void
    {
        $removed = $this->removed;
        $this->removed = [];
        if ($removed === [] || $this->runOptions->isDryRun()) {
            return;
        }
        $this->libraryChangeBroadcaster->afterDelete($removed, false, $this->runOptions->isAskConnectionsToRescan(), []);
    }

    /**
     * Collects the empty folders at or below a folder the run names: the folder itself when it is a
     * title folder or a season folder, and the title folders below it when it is a library's folder or
     * one between that and its titles.
     */
    private function collectFrom(string $folder): void
    {
        if ($folder === '' || $this->libraryRegistry->findLibraryPathForPath($folder) === null
            || FilesystemLink::isLink($folder) || !is_dir(WindowsLongPath::forPhp($folder))) {
            return;
        }
        $title = PathNormalizer::normalize($this->titlePathResolver->getTitlePath(PathNormalizer::join($folder, 'x')));
        if ($title !== '' && PathNormalizer::equalsOnDisk($title, $folder)) {
            $this->collectTitle($folder);

            return;
        }
        if ($title !== '' && PathNormalizer::isAncestorOrEqualOnDisk($title, $folder)) {
            $this->collectSeason($title, $folder);

            return;
        }
        foreach (self::subfolders($folder) as $below) {
            $this->collectFrom($below);
        }
    }

    /**
     * Collects the title folder a file of the run is in when it is empty, as a trigger names a file
     * that was deleted, or else the season folder the file is in.
     */
    private function collectAround(string $file): void
    {
        $title = PathNormalizer::normalize($this->titlePathResolver->getTitlePath($file));
        if ($title === '' || !is_dir(WindowsLongPath::forPhp($title)) || FilesystemLink::isLink($title)) {
            return;
        }
        if (self::isEmpty($title)) {
            $this->kinds[$title] = 'title folder';

            return;
        }
        if (!PathNormalizer::equalsOnDisk(dirname($file), $title)) {
            $this->collectSeason($title, dirname($file));
        }
    }

    /** The title folder when it is empty, or else each empty season folder in it. */
    private function collectTitle(string $title): void
    {
        if (self::isEmpty($title)) {
            $this->kinds[$title] = 'title folder';

            return;
        }
        if ($this->mediaTypeClassifier->getMediaKind(PathNormalizer::join($title, 'x')) !== MediaKind::Series) {
            return;
        }
        foreach (self::subfolders($title) as $season) {
            if (TitlePathResolver::isSeasonFolder(basename($season)) && self::isEmpty($season)) {
                $this->kinds[$season] = 'season folder';
            }
        }
    }

    /** The folder when it is an empty season folder right inside its series folder. */
    private function collectSeason(string $title, string $folder): void
    {
        if (PathNormalizer::equalsOnDisk(dirname($folder), $title) && TitlePathResolver::isSeasonFolder(basename($folder))
            && $this->mediaTypeClassifier->getMediaKind(PathNormalizer::join($folder, 'x')) === MediaKind::Series
            && is_dir(WindowsLongPath::forPhp($folder)) && !FilesystemLink::isLink($folder) && self::isEmpty($folder)) {
            $this->kinds[$folder] = 'season folder';
        }
    }

    /**
     * The folders right inside a folder, sorted, leaving out the folders a NAS, a filesystem, or an
     * operating system keeps and Tabularr's own `.trash` and `.tmp`, whose files no title owns.
     *
     * @return list<string>
     */
    private static function subfolders(string $folder): array
    {
        $entries = @FolderListing::scan(WindowsLongPath::forPhp($folder)) ?: [];
        sort($entries, SORT_STRING);
        $folders = [];
        foreach ($entries as $entry) {
            $lower = strtolower($entry);
            if ($entry === '.' || $entry === '..' || $lower === '.trash' || $lower === '.tmp'
                || SystemFolderNames::isSystemFolder($entry)) {
                continue;
            }
            $path = PathNormalizer::join($folder, $entry);
            if (is_dir(WindowsLongPath::forPhp($path)) && !FilesystemLink::isLink($path)) {
                $folders[] = $path;
            }
        }

        return $folders;
    }

    /**
     * Whether the folder holds nothing but empty folders and the files and folders an operating
     * system or a NAS writes by itself. A link, and a folder that cannot be listed, count as content,
     * so a folder this run cannot see into stays.
     */
    private static function isEmpty(string $folder): bool
    {
        $entries = @FolderListing::scan(WindowsLongPath::forPhp($folder));
        if ($entries === false) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = PathNormalizer::join($folder, $entry);
            if (FilesystemLink::isLink($path)) {
                return false;
            }
            if (is_dir(WindowsLongPath::forPhp($path))) {
                if (!in_array(strtolower($entry), self::SYSTEM_FOLDERS, true) && !self::isEmpty($path)) {
                    return false;
                }
                continue;
            }
            if (!self::isSystemFile($entry)) {
                return false;
            }
        }

        return true;
    }

    /** Whether the file is one an operating system writes into a folder by itself, as macOS writes `._` files beside others. */
    private static function isSystemFile(string $name): bool
    {
        return in_array(strtolower($name), self::SYSTEM_FILES, true) || str_starts_with($name, '._');
    }

    /** Whether the folder, or a folder inside it, changed in the last two minutes. */
    private static function changedRecently(string $folder): bool
    {
        $mtime = @filemtime(WindowsLongPath::forPhp($folder));
        if ($mtime !== false && time() - $mtime < self::RECENT_SECONDS) {
            return true;
        }
        foreach (self::subfolders($folder) as $below) {
            if (self::changedRecently($below)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deletes the system files in the folder and below it and removes the folders, deepest first.
     * In an `@eaDir` or `.AppleDouble` folder every file goes, because the NAS or macOS wrote each one
     * about a file beside it. The answer is null when the folder is gone, or else names what stayed
     * and why, because a file may arrive while it works and `rmdir()` leaves a folder that is not empty.
     */
    private function removeTree(string $folder, bool $systemFolder = false): ?string
    {
        $entries = @FolderListing::scan(WindowsLongPath::forPhp($folder)) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = PathNormalizer::join($folder, $entry);
            if (is_dir(WindowsLongPath::forPhp($path)) && !FilesystemLink::isLink($path)) {
                $left = $this->removeTree($path, $systemFolder || in_array(strtolower($entry), self::SYSTEM_FOLDERS, true));
                if ($left !== null) {
                    return $left;
                }
                continue;
            }
            if (!$systemFolder && !self::isSystemFile($entry)) {
                return LogText::path($path) . ' arrived in the folder.';
            }
            error_clear_last();
            if (!@unlink(WindowsLongPath::forPhp($path))) {
                return LogText::path($path) . ' could not be deleted: ' . PhpErrorMessage::last('the system gave no reason');
            }
        }
        error_clear_last();
        if (!@rmdir(WindowsLongPath::forPhp($folder))) {
            return LogText::path($folder) . ' could not be removed: ' . PhpErrorMessage::last('the system gave no reason');
        }

        return null;
    }
}
