<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Core\Files\DirectoryWriteAccess;
use App\Core\Files\FileSystemErrorKind;
use App\Core\Files\FolderWriteAdvice;
use App\Core\Files\PathAnswer;
use App\Core\Files\PathAnswerPoller;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;

/**
 * The one place that knows where trash lives and which recorded paths belong to it.
 *
 * A configured `trash_dir` takes precedence for every file and never falls back, because a
 * user who chose a directory expects the files there. Blank, each library or work folder
 * root holds its own hidden `.trash`, and a file no root owns uses `.trash` in its own
 * directory. Either way the trash sits on the media filesystem, so a move into it is a
 * same-device rename.
 *
 * Nothing here walks a trash tree or creates a directory. The ledgers are the only list of
 * what is in the trash, and {@see TrashPathProvider} creates the `.trash` folder when a file
 * first goes into it. An unmounted share must never gain a fresh directory on the system
 * disk because a dialog asked a question.
 */
class TrashLocations
{
    private readonly TrashRootJudgment $judgment;

    public function __construct(
        private readonly Config $config,
        private readonly LibraryRegistry $libraries,
        private readonly DirectoryWriteAccess $writeAccess,
        private readonly PathAnswerPoller $pathAnswerPoller,
        ?TrashRootJudgment $judgment = null,
    ) {
        $this->judgment = $judgment ?? new TrashRootJudgment();
    }

    /**
     * The configured root, or an empty string when each library supplies its own. The
     * setting is text a person typed into config.json or Settings, so spaces around it are
     * trimmed here, where it is read.
     */
    public function configuredRoot(): string
    {
        return PathNormalizer::normalize(trim($this->config->getTrashDir()));
    }

    /**
     * The trash root a file at `$realPath` goes to, before the process segment, or a
     * failure whose message is the sentence a caller shows.
     *
     * @return Result<string>
     */
    public function rootFor(string $realPath): Result
    {
        $configured = $this->configuredRoot();
        if ($configured !== '') {
            if (!is_dir($configured)) {
                return Result::fileSystemFailure('The trash folder does not exist: ' . $configured
                    . '. Nothing can be moved to the trash until it is back. Reconnect the drive, '
                    . 'or set a different trash folder under ' . NameMark::of(SettingsPath::Trash->value) . '.')->withCategory(LogCategory::forClass(self::class));
            }
            $detail = $this->writeAccess->notWritableDetail($configured);
            if ($detail !== null) {
                return Result::fileSystemFailure(sprintf(
                    'The trash folder cannot be written: %s%s Nothing can be moved to the trash until that is fixed. %s',
                    $configured,
                    $detail === '' ? '.' : ': ' . $detail . '.',
                    self::advice($detail),
                ))->withCategory(LogCategory::forClass(self::class));
            }
            return Result::successWithString($configured, '', LogLevel::Debug);
        }

        $owner = $this->libraries->findLibraryOrWorkFolderPathForPath($realPath);
        $root = $this->folderFor($realPath);
        if (!is_dir(WindowsLongPath::forPhp($root))) {
            return Result::fileSystemFailure(($owner === null ? 'The folder ' : 'The library folder ') . $root
                . ' is not reachable, so its trash cannot be used.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        $detail = $this->writeAccess->notWritableDetail($root);
        if ($detail !== null) {
            return Result::fileSystemFailure('The trash folder in ' . $root . ' cannot be written: ' . $detail . '. ' . self::advice($detail))
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($root . '/' . TrashDirectoryNames::DIRECTORY, '', LogLevel::Debug);
    }

    /**
     * What a person does about a trash folder that refused a write for the reason `$detail`, with
     * another trash folder as the other way out: a read-only drive is made writable, a full one has
     * space freed, and a folder whose owner or permissions refuse has them checked.
     */
    private static function advice(string $detail): string
    {
        return FileSystemErrorKind::of($detail) === FileSystemErrorKind::ReadOnly
            ? 'Make the drive writable, or choose another trash folder on ' . NameMark::of(SettingsPath::Trash->value) . '.'
            : FolderWriteAdvice::forDetail($detail) . ', or set a different trash folder under ' . NameMark::of(SettingsPath::Trash->value) . '.';
    }

    /**
     * The folder whose state decides {@see rootFor()}: the configured trash directory, else
     * the library or work folder that owns the file, else the file's own folder. It reads no
     * disk, so a page can ask the folder through the unreachable-root guard first.
     */
    public function folderFor(string $realPath): string
    {
        $configured = $this->configuredRoot();
        if ($configured !== '') {
            return $configured;
        }
        $owner = $this->libraries->findLibraryOrWorkFolderPathForPath($realPath);

        return PathNormalizer::normalize($owner->path ?? dirname(PathNormalizer::toUnix($realPath)));
    }

    /**
     * The trash root that holds a recorded absolute path: the configured directory when the
     * path is under it, else the nearest ancestor named `.trash`, else null. It reads only
     * the spelling, so it answers for a root that is offline.
     */
    public function rootOf(string $absolutePath): ?string
    {
        $path = PathNormalizer::normalize($absolutePath);
        if (!PathNormalizer::isAbsolute($path) || $this->hasTraversal($path)) {
            return null;
        }
        $configured = $this->configuredRoot();
        if ($configured !== '' && PathNormalizer::isAncestorOrEqualOnDisk($configured, $path)) {
            return $configured;
        }
        $parent = $path;
        while ($parent !== '' && $parent !== '.') {
            if (TrashDirectoryNames::isTrashDirectory($parent)) {
                return $parent;
            }
            $next = dirname($parent);
            if ($next === $parent) {
                break;
            }
            $parent = $next;
        }
        return null;
    }

    /**
     * Whether this install's configuration still names a trash root: the configured directory,
     * or a `.trash` in a library or work folder. It reads only the spelling. A named root
     * that does not answer may be a share that is offline.
     */
    public function isClaimed(string $root): bool
    {
        $root = PathNormalizer::normalize($root);
        $configured = $this->configuredRoot();
        if ($configured !== '' && PathNormalizer::isAncestorOrEqualOnDisk($configured, $root)) {
            return true;
        }

        return $this->libraries->findLibraryOrWorkFolderPathForPath(dirname($root)) !== null;
    }

    /**
     * Whether an unreachable trash root is gone for good rather than offline, as
     * {@see TrashRootJudgment::isGone()} judges it. `$volume` is the volume its copies were
     * trashed on, null for copies older than that record. Every other unreachable root is
     * offline, and Settings, Trash offers to forget its copies.
     */
    public function isGone(string $root, ?string $volume = null): bool
    {
        return $this->judgment->isGone($root, $this->isClaimed($root), $this->configuredFolders(), $volume);
    }

    /**
     * The state of any folder of the library, not only a trash root, as {@see TrashRootJudgment::state()}
     * reads it: there, away with its disk or share, or gone for good. `$volume` is the volume the folder
     * was on when it was written down, or '' when that was not read, and a missing folder is then away.
     */
    public function stateOfFolder(string $folder, string $volume): string
    {
        return $this->judgment->state($folder, false, $this->configuredFolders(), $volume === '' ? null : $volume);
    }

    /**
     * The volume an existing trash root is on, as {@see TrashRootJudgment::volumeOf()} reads it,
     * or null. A worker asks it only of a root that has just answered.
     */
    public function volumeOf(string $root): ?string
    {
        return $this->judgment->volumeOf($root);
    }

    /**
     * The trash directory, every library and every work folder, as the configuration names
     * them. A judgment of a missing root reads it, because a configured folder missing beside
     * the root says its storage is not all there.
     *
     * @return list<string>
     */
    public function configuredFolders(): array
    {
        $configured = $this->configuredRoot() === '' ? [] : [$this->configuredRoot()];
        foreach ($this->libraries->getLibrariesAndWorkFolders() as $library) {
            foreach ($library->paths as $libraryPath) {
                $configured[] = PathNormalizer::normalize($libraryPath->path);
            }
        }

        return $configured;
    }

    /**
     * The folders of `$folders` that answer within {@see SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS},
     * asked at once, so a folder on a silent share holds no caller that reads the others.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    public function answeringFolders(array $folders): array
    {
        if ($folders === []) {
            return [];
        }
        $answers = $this->pathAnswerPoller->silentPaths($folders, SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS);

        return array_values(array_filter($folders, static fn(string $folder): bool => $answers->answerOf($folder) === PathAnswer::Answered));
    }

    /**
     * Whether a root that answered when a pass began still answers. A copy that reads as
     * missing under a root that has stopped answering was lost with its storage, not
     * removed, so nothing may be recorded about it.
     */
    public function stillAnswers(string $root): bool
    {
        return is_dir(WindowsLongPath::forPhp($root));
    }

    /**
     * Whether `$root` answers within {@see SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS}, is
     * silent, or was not asked because the asking child did not start.
     *
     * Any answer counts, a missing folder included. A root on a share whose server went
     * silent holds the first call that opens it in the kernel, so a pass asks this first and
     * leaves a root that did not answer alone.
     */
    public function answerOf(string $root): PathAnswer
    {
        return $this->pathAnswerPoller->silentPaths([$root], SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS)->answerOf($root);
    }

    /**
     * Resolves a ledger entry to an existing readable file inside its root, or null.
     *
     * A symbolic link is refused, and so is a file whose real path leaves its root, so a
     * ledger row can never address a file the app did not put in a trash.
     */
    public function resolveEntry(string $entry): ?string
    {
        $path = $this->recordedPath($entry);
        if ($path === null || is_link(WindowsLongPath::forPhp($path))) {
            return null;
        }
        $root = $this->rootOf($path);
        $resolvedRoot = $root === null ? false : PathNormalizer::landingPath($root);
        $resolved = PathNormalizer::landingPath($path);
        if ($resolvedRoot === false || $resolved === false
            || !PathNormalizer::isAncestorOrEqualOnDisk($resolvedRoot, $resolved)
            || !is_file(WindowsLongPath::forPhp($resolved)) || !is_readable(WindowsLongPath::forPhp($resolved))) {
            return null;
        }
        return PathNormalizer::normalize($resolved);
    }

    /**
     * Deletes the copy at a trash path that its run takes back, with the empty folders it leaves
     * below its trash. A copy that is gone counts as deleted while its trash answers, because a
     * person may have restored or deleted it. False when the path is in no trash, when it is a link,
     * when the trash does not answer, whose copy nobody can see, or when the disk refused.
     */
    public function deleteCopy(string $path): bool
    {
        $root = $this->rootOf($path);
        if ($root === null) {
            return false;
        }
        $native = WindowsLongPath::forPhp($path);
        clearstatcache(true, $native);
        if (!file_exists($native) && !is_link($native)) {
            return $this->stillAnswers($root);
        }
        $resolved = $this->resolveEntry($path);
        if ($resolved === null || !@unlink(WindowsLongPath::forPhp($resolved))) {
            return false;
        }
        DirectoryTools::pruneEmptyParentsBelow(PathNormalizer::normalize($path), $root);

        return true;
    }

    /**
     * The absolute path a ledger entry names, whether or not it exists, or null.
     *
     * An absolute entry is accepted only under a recognized root. A relative entry with a
     * separator is relative to the configured directory. A bare basename from an old run
     * names no one file, so it is null. Retention uses this form, because it must tell an
     * offline copy from a missing one before it records anything.
     */
    public function recordedPath(string $entry): ?string
    {
        $entry = PathNormalizer::normalize($entry);
        if ($entry === '' || $this->hasTraversal($entry)) {
            return null;
        }
        if (PathNormalizer::isAbsolute($entry)) {
            return $this->rootOf($entry) === null ? null : $entry;
        }
        $configured = $this->configuredRoot();
        return $configured !== '' && str_contains($entry, '/') ? $configured . '/' . $entry : null;
    }

    /**
     * The folders a trash lives in, read from the configuration alone: the configured
     * directory, or every library and work folder. Nothing is opened, so a caller can ask
     * whether they answer before anything waits on them.
     *
     * @return list<string>
     */
    public function foldersHoldingTrash(): array
    {
        $configured = $this->configuredRoot();
        if ($configured !== '') {
            return [$configured];
        }
        $folders = [];
        foreach ($this->libraries->getLibrariesAndWorkFolders() as $library) {
            foreach ($library->paths as $path) {
                $folder = PathNormalizer::normalize($path->path);
                $folders[PathNormalizer::onDiskKey($folder)] = $folder;
            }
        }
        return array_values($folders);
    }

    /**
     * The roots the storage report measures: the configured directory, or every library
     * and work folder `.trash` that exists. A `.trash` beside a file no root owns is not
     * measured, and Settings, Trash still lists its copies from the ledger.
     *
     * @return list<string>
     */
    public function measuredRoots(): array
    {
        $configured = $this->configuredRoot();
        if ($configured !== '') {
            return [$configured];
        }
        $roots = [];
        foreach ($this->libraries->getLibrariesAndWorkFolders() as $library) {
            foreach ($library->paths as $path) {
                $root = PathNormalizer::normalize($path->path) . '/' . TrashDirectoryNames::DIRECTORY;
                if (is_dir($root)) {
                    $roots[PathNormalizer::onDiskKey($root)] = $root;
                }
            }
        }
        return array_values($roots);
    }

    private function hasTraversal(string $path): bool
    {
        $segments = explode('/', $path);
        return in_array('..', $segments, true) || in_array('.', $segments, true);
    }
}
