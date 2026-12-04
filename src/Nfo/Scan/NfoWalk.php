<?php

declare(strict_types=1);

namespace App\Nfo\Scan;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\FileTypeService;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Scanner\DirectoryNameIndex;
use App\Library\Scanner\ScanTitlePathCache;
use App\MediaInfo\Services\SilentShareBudget;
use App\Nfo\Reading\NfoReading;
use App\Nfo\Storage\NfoFileRepository;
use App\Nfo\Storage\NfoFileRow;
use App\Nfo\Storage\NfoIdChanges;
use App\Nfo\Storage\NfoJoin;

/**
 * What one walk learns of NFO files: which are new, which changed, and which are gone.
 *
 * It lives for one walk, and {@see NfoWalkFactory} makes one only while a library path reads its
 * NFO files or Tabularr wrote some. Where none are read, it notes those alone. It opens no file. A file that is new or changed owes a read, and {@see NfoReadPass}
 * reads it once the walk's files have their titles.
 */
final class NfoWalk
{
    /** @var array<int, string> id => path of each row the walk covered and did not find */
    private array $unseen = [];

    /** @var array<int, string> id => path of each row whose file is there and has no role any more */
    private array $idle = [];

    private int $owed = 0;

    /** Links the walk found that lead out of every library and work folder. */
    private int $leadOut = 0;

    /** The spellings the folders list, because a stat may answer for another. */
    private readonly DirectoryNameIndex $names;

    /** The shares that stopped answering while the gone files were told. */
    private ?SilentShareBudget $silent = null;

    public function __construct(
        private readonly NfoReadingPaths $paths,
        private readonly NfoFileRepository $files,
        private readonly NfoJoin $join,
        private readonly NfoIdChanges $idChanges,
        private readonly MediaWriteTransaction $transaction,
        private readonly ScanTitlePathCache $titlePaths,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly NfoStorage $storage,
        private readonly NfoLinks $links,
    ) {
        $this->names = new DirectoryNameIndex();
    }

    /** The folders this walk notes NFO files in. */
    public function paths(): NfoReadingPaths
    {
        return $this->paths;
    }

    /**
     * Compares the NFO files one slice found with the rows it covers.
     *
     * @param array<array-key, string> $directories the slice's folders
     * @param array<array-key, string> $files the slice's files
     * @param array<string, array{size: int, mtime: int, link: bool}> $found every NFO file by its path
     * @param array<array-key, string> $scannedFiles every file the slice indexes
     * @param array<array-key, string> $named the files the scan itself names, whose folder no slice lists
     */
    public function noteSlice(array $directories, array $files, array $found, array $scannedFiles, array $named = []): void
    {
        $above = $this->artistsAbove($directories);
        $probed = $this->probe([...array_intersect($named, $files) === [] ? [] : $this->besideNamed($named), ...$above]);
        $found += $probed;
        // No slice of an artist who fills several lists the folder above, so each tells whether its file is gone.
        $covered = $directories === [] && $files === [] ? [] : [...$files, ...array_keys($probed), ...$above];
        $read = $this->files->rowsInScope($directories, $covered)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return;
        }
        $rows = $read->getValue();
        $videos = $found === [] ? [] : self::videosByStem($scannedFiles);

        $owed = [];
        $leadOut = [];
        foreach ($found as $path => $stat) {
            $row = $rows[$path] ?? null;
            $role = $this->roleOf($path, $videos, $files !== []);
            if ($role === null) {
                continue;
            }
            if (!$this->paths->reads($path) && !$this->mayBeOurs($row, $stat)) {
                continue;
            }
            unset($rows[$path]);
            $target = $stat['link'] ? $this->links->target($path) : $path;
            if ($target === false) {
                $this->leadOut++;
                // What was read of the link before is what another file says.
                if ($row !== null && !$row->deleted) {
                    $leadOut[] = $row->id;
                }
                continue;
            }
            if ($target === null) {
                continue;
            }
            if ($row === null || self::differs($row, $role, $stat) || ($row->contentHash === NfoReading::unreadHash() && $this->paths->reads($path))) {
                $owed[] = new NfoCandidate($path, $role, $stat['size'], $stat['mtime']);
            }
            if (count($owed) === SettingsRegistry::NFO_WALK_WRITE_CHUNK) {
                $this->owe($owed);
                $owed = [];
            }
        }
        $this->owe($owed);
        foreach (array_chunk($leadOut, SettingsRegistry::NFO_WALK_WRITE_CHUNK) as $chunk) {
            $this->markGone($chunk);
        }

        foreach ($rows as $row) {
            if ($row->deleted || !$this->paths->notes($row->path) || (!$row->written && !$this->paths->reads($row->path))) {
                continue;
            }
            // A file that is there speaks for nothing once its video is gone or its name changed.
            if (isset($found[$row->path])) {
                $this->idle[$row->id] = $row->path;
            } else {
                $this->unseen[$row->id] = $row->path;
            }
        }
    }

    /**
     * Marks gone the rows the walk covered whose file, or whose video, is gone, and says what the
     * walk found.
     *
     * It runs once the scan has marked its missing files, so a video the scan keeps keeps its NFO
     * file. Rows on storage the walk could not read stay, and so does every row of a scan that
     * refused to mark its missing files. A share that stops answering meanwhile is asked once.
     *
     * @param list<string> $unread folders, files, and links whose contents the walk did not see
     * @param bool $refused whether the scan kept its missing files because they are too many
     */
    public function finish(array $unread, bool $refused): void
    {
        $gone = [];
        $this->names->forgetAll();
        foreach ($refused ? [] : $this->unseen as $id => $path) {
            if (!NfoReadPass::isBeneathAny($path, $unread) && $this->isGone($path)) {
                $gone[] = $id;
            }
        }
        foreach ($refused ? [] : $this->idle as $id => $path) {
            if (!NfoReadPass::isBeneathAny($path, $unread) && $this->indexedVideo($path) === null) {
                $gone[] = $id;
            }
        }
        $this->unseen = [];
        $this->idle = [];
        if ($this->leadOut > 0) {
            $this->logger->notice(sprintf(
                '%s out of the libraries and %s not read.',
                CountFormatter::withNoun($this->leadOut, 'NFO file is a link that leads', 'NFO files are links that lead'),
                $this->leadOut === 1 ? 'is' : 'are',
            ), LogChannel::LIBRARY_SCAN);
        }
        foreach (array_chunk($gone, SettingsRegistry::NFO_WALK_WRITE_CHUNK) as $chunk) {
            $this->markGone($chunk);
        }
        if ($this->owed > 0 || $gone !== []) {
            $this->logger->verbose(sprintf(
                '%s to read, and %s gone.',
                CountFormatter::withNoun($this->owed, 'NFO file', 'NFO files'),
                CountFormatter::withNoun(count($gone), 'NFO file', 'NFO files'),
            ), LogChannel::LIBRARY_SCAN);
        }
    }

    /** @param list<int> $ids */
    private function markGone(array $ids): void
    {
        $marked = $this->transaction->run(fn(): Result => $this->idChanges->around($ids, function () use ($ids): Result {
            $lost = $this->files->markGone($ids, DbClock::now());

            // Another file of the title, the season, or the episode takes over.
            return $lost->isFailure() ? $lost : $this->join->chooseWinnersAfter($lost->getValue());
        }));
        if ($marked instanceof Result) {
            $marked->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The NFO files that may speak for the files the scan names. A scan of one file lists no folder,
     * so each is asked for by name and by the spelling its folder lists.
     *
     * @param array<array-key, string> $named
     * @return array<string, string>
     */
    private function besideNamed(array $named): array
    {
        $paths = [];
        foreach ($named as $file) {
            foreach (NfoRole::pathsBeside($file, $this->titlePaths->resolve($file), $this->paths->notedKindOf(dirname($file))) as $path) {
                $paths[$path] = $path;
            }
        }

        return $paths;
    }

    /**
     * The `artist.nfo` above each album folder the slice starts at or under, whose folder it does not list.
     *
     * @param array<array-key, string> $directories
     * @return array<string, string>
     */
    private function artistsAbove(array $directories): array
    {
        $paths = [];
        foreach ($directories as $directory) {
            $titlePath = $this->paths->kindOf($directory) === MediaKind::Music ? $this->titlePaths->resolve($directory . '/artist.nfo') : '';
            // A folder above the album folders is listed by the walk itself.
            if ($titlePath !== '' && $titlePath !== $directory . '/artist.nfo') {
                $path = NfoRole::artistPathAbove($titlePath);
                $paths[$path] = $path;
            }
        }

        return $paths;
    }

    /**
     * The regular files among the paths that a library path reads, each with its stat.
     *
     * @param array<string, string> $paths
     * @return array<string, array{size: int, mtime: int, link: bool}>
     */
    private function probe(array $paths): array
    {
        $found = [];
        $listed = [];
        foreach ($paths as $path) {
            $stat = $this->paths->notes($path) ? @stat(WindowsLongPath::forPhp($path)) : false;
            if ($stat === false || !NfoStorage::isRegular($stat['mode'])) {
                continue;
            }
            // A stat may answer for another spelling, which the folder does not list.
            $folder = dirname($path);
            $listed[$folder] ??= array_fill_keys($this->storage->names($folder), true);
            if (isset($listed[$folder][basename($path)])) {
                $found[$path] = ['size' => $stat['size'], 'mtime' => $stat['mtime'], 'link' => is_link(WindowsLongPath::forPhp($path))];
            }
        }

        return $found;
    }

    /**
     * @param array<array-key, string> $scannedFiles
     * @return array<string, string> the path without its extension => the video's path
     */
    private static function videosByStem(array $scannedFiles): array
    {
        $videos = [];
        foreach ($scannedFiles as $file) {
            $extension = pathinfo($file, PATHINFO_EXTENSION);
            if (FileTypeService::getCategory($extension) === FileTypeService::CATEGORY_VIDEO) {
                $videos[substr($file, 0, -strlen($extension) - 1)] = $file;
            }
        }

        return $videos;
    }

    /**
     * What a found file is about, or null for a file whose name and place say nothing.
     *
     * @param array<string, string> $videos
     * @param bool $named whether the slice names files, so a file's video may not be among its own
     */
    private function roleOf(string $path, array $videos, bool $named): ?NfoRole
    {
        $kind = $this->paths->notedKindOf(dirname($path));
        $titlePath = $this->titlePaths->resolve($path);
        if ($kind === null || $titlePath === '') {
            return null;
        }
        if (NfoRole::isFolderName($path)) {
            return NfoRole::ofName($path, $titlePath, $kind);
        }
        $video = $videos[substr($path, 0, -strlen('.nfo'))] ?? ($named ? $this->indexedVideo($path) : null);

        // A loose movie is its own title, and its NFO file's path names none.
        return $video === null ? null : NfoRole::besideVideo($path, $this->titlePaths->resolve($video), $video, $kind);
    }

    /** The indexed video an NFO file is named after, or null. A failed read keeps the row as it is. */
    private function indexedVideo(string $path): ?string
    {
        if (NfoRole::isFolderName($path)) {
            return null;
        }
        $video = $this->join->videoBeside($path)->log($this->resultHandler, __METHOD__);

        return $video->isFailure() ? $path : $video->getValue()['path'] ?? null;
    }

    /**
     * Whether the file is gone, or is there under another spelling alone. What its storage does not
     * answer for is not gone.
     */
    private function isGone(string $path): bool
    {
        if ($this->silent?->holderOf($path) !== null) {
            return false;
        }
        if ($this->storage->holds($path)) {
            return $this->names->omitsUnder($path, $this->paths->notedRoots());
        }
        if (!$this->storage->failed($path)) {
            return true;
        }
        $this->silent ??= new SilentShareBudget();
        $this->storage->giveUpFailed($this->silent, $path);

        return false;
    }

    /**
     * Whether a file where none are read is one Tabularr wrote, or may be one that moved here.
     *
     * @param array{size: int, mtime: int, link: bool} $stat
     */
    private function mayBeOurs(?NfoFileRow $row, array $stat): bool
    {
        if ($row !== null) {
            return $row->written;
        }
        $known = $this->files->mayBeWritten($stat['size'], $stat['mtime'])->log($this->resultHandler, __METHOD__);

        return $known->isSuccess() && $known->getValue();
    }

    /** @param list<NfoCandidate> $candidates */
    private function owe(array $candidates): void
    {
        if ($candidates === []) {
            return;
        }
        $written = $this->transaction->run(function () use ($candidates): Result {
            foreach ($candidates as $candidate) {
                $owed = $this->files->owe($candidate, DbClock::now());
                if ($owed->isFailure()) {
                    return $owed;
                }
            }

            return Result::successWithInt(count($candidates));
        });
        if ($written instanceof Result && $written->log($this->resultHandler, __METHOD__)->isSuccess()) {
            $this->owed += count($candidates);
        }
    }

    /** @param array{size: int, mtime: int} $stat */
    private static function differs(NfoFileRow $row, NfoRole $role, array $stat): bool
    {
        return $row->deleted || $row->size !== $stat['size'] || $row->mtime !== $stat['mtime'] || $row->role !== $role;
    }
}
