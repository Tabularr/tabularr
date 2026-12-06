<?php

declare(strict_types=1);

namespace App\Tasks\Extraction;

use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Tasks\Batch\Results\OutputKind;

/** Validates extraction destinations before discovery and source folders before writing. */
final class ExtractionPlacementService
{
    public function __construct(
        private readonly LibraryPathGuard $guard,
        private readonly WritePolicy $writePolicy,
        private readonly ResultHandler $resultHandler,
        private readonly DirectoryWriteProbe $writeProbe = new DirectoryWriteProbe(),
    ) {}

    /** @return Result<ExtractionPlacement> */
    public function prepare(string $destination, bool $video, bool $hidden, bool $skipHidden): Result
    {
        $destination = PathNormalizer::collapseTraversal($destination);
        if ($destination === '') {
            if ($video && !$skipHidden) {
                return Result::invalidArgumentFailure('The library scan reads hidden files, so a video beside its source would be indexed. Choose a destination folder.', LogLevel::Error);
            }
            $hidden = $video || $hidden;
            return Result::successWithObject(new ExtractionPlacement('', $hidden, $hidden && $skipHidden ? OutputKind::AddUntracked : OutputKind::Add));
        }
        $real = PathNormalizer::landingPath($destination);
        if ($real === false || !is_dir(WindowsLongPath::forPhp($real))) {
            return Result::fileSystemFailure('The destination folder does not exist or is not a folder: ' . $destination);
        }
        if ($this->guard->isInsideLibrary($destination) || $this->guard->isInsideLibrary($real) || $this->guard->isWithin($real, $this->guard->libraryRoots())) {
            return Result::invalidArgumentFailure('The destination folder is inside a library. Leave it blank to write beside the video, or choose a folder outside every library.', LogLevel::Error);
        }
        // The outputs are written and indexed under the folder's own spelling, which keeps a
        // mapped or substituted drive's name, so its work folder and its access still match.
        // docs/PATHS.md "Where a link lands" keeps the stored spelling on realpath().
        $spelled = PathNormalizer::realpathAnyLength($destination);
        $folder = $spelled === false ? $real : $spelled;
        foreach (array_unique([$folder, $real]) as $spelling) {
            $writable = $this->checkWritable($spelling)->log($this->resultHandler, __METHOD__);
            if ($writable->isFailure()) {
                return $writable;
            }
        }
        $tracked = $this->guard->pathsOutsideLibrary([$folder], includeWorkFolders: true) === [];
        return Result::successWithObject(new ExtractionPlacement(PathNormalizer::normalize($folder), !$video && $hidden, $tracked ? OutputKind::AddIndependent : OutputKind::AddUntracked));
    }

    /**
     * Whether the outputs may be written into `$folder`, asked by a write unless `$byWrite` is
     * false. A dry run passes false, because a video's own folder sits in a library and every
     * watcher of it, a Plex autoscan among them, sees a file made there.
     *
     * @return Result<null>
     */
    public function checkWritable(string $folder, bool $byWrite = true): Result
    {
        $verdict = $this->writePolicy->verdictFor($folder);
        if ($verdict->isRefused()) {
            return Result::fileSystemFailure($verdict->message . ' Destination: ' . LogText::path($folder));
        }
        if (!$byWrite) {
            return is_dir(WindowsLongPath::forPhp($folder)) ? Result::success() : Result::fileSystemFailure('The destination folder does not exist: ' . LogText::path($folder));
        }
        // Asked by a write, because is_writable() answers no for a folder on a Windows share
        // that takes writes.
        $probe = $this->writeProbe->probe(WindowsLongPath::forPhp($folder));
        if (!$probe->isWritable()) {
            return Result::fileSystemFailure('The destination folder is not writable: ' . LogText::path($folder) . ($probe->detail === '' ? '' : ' (' . $probe->detail . ')'));
        }
        return Result::success();
    }
}
