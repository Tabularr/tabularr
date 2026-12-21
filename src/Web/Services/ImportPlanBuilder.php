<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\AppFileBoundary;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Library\Access\LibraryPathGuard;
use App\Tasks\Plans\ImportPlan;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Turns a dropped selection, which is arbitrary files and folders from the user's file
 * manager, into a validated {@see ImportPlan} array, or into the one sentence explaining
 * why not.
 *
 * There is one builder and two callers. The confirm dialog and the launch both go through
 * {@see build()}, so what the user approves is the expansion that runs. A preview that
 * re-derived the file list is a second implementation of the recursion, the collision rules
 * and the cap, and the first time the two disagree the dialog names a different set of files
 * from the one that gets imported.
 *
 * Every path here is untrusted. It arrives from the desktop shell, which got it from the OS,
 * but the endpoint is reachable by anything holding a session and the shell is not a trust
 * boundary. Sources are resolved with {@see PathNormalizer::resolveReal()} and the
 * destination is anchored to a realpath'd library root, so `..` and a symlink cannot land a
 * write outside the library.
 *
 * The server imports under its own account, which is not the account that dragged the files.
 * A source that account cannot reach is refused here with its path, before anything starts.
 * `canEnter()`, `canRead()` and `canWriteIn()` are protected because a test on Windows cannot
 * take a permission away.
 */
class ImportPlanBuilder
{
    /** The containment authority, asking every disk question through the guard. */
    private readonly LibraryPathGuard $libraryPathGuard;

    public function __construct(
        LibraryPathGuard                      $libraryPathGuard,
        private readonly Config               $config,
        private readonly LoggerInterface      $logger,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly DirectoryWriteProbe  $writeProbe = new DirectoryWriteProbe(),
    ) {
        $this->libraryPathGuard = $libraryPathGuard->bounded($rootGuard);
    }

    /**
     * Expand and validate a drop.
     *
     * @param list<string> $sources Files and/or directories, in the user's own path form.
     * @return Result<array{plan: array<string, mixed>, files: int, bytes: int}>
     */
    public function build(array $sources, string $destinationDir, string $mode): Result
    {
        if ($mode !== ImportPlan::MODE_MOVE && $mode !== ImportPlan::MODE_COPY) {
            return $this->refuse('Choose whether to move or copy the files.');
        }
        if ($sources === []) {
            return $this->refuse('Nothing was dropped.');
        }

        // Every path is asked first, a share from a child, so the walk below runs only on
        // storage that has just answered.
        $named = [$destinationDir, ...array_map(trim(...), $sources)];
        $answers = $this->rootGuard->ask(array_map(static fn(string $path): array => [DiskOps::STAT, $path], $named));
        foreach ($named as $index => $path) {
            if ($path !== '' && !array_key_exists($index, $answers)) {
                return $this->refuse('The drive that holds ' . PathNormalizer::forDisplay($path) . ' is not answering, so nothing was imported.');
            }
        }

        $destination = PathNormalizer::resolveReal($destinationDir);
        if ($destination === false || !is_dir($destination)) {
            return $this->refuse('That destination folder does not exist.');
        }
        if (!$this->libraryPathGuard->isWithin($destination, $this->libraryPathGuard->libraryRoots())) {
            // The only destinations an import may write to. Copying somewhere else is what
            // Copy Files is for; an import that landed outside every library would create
            // files nothing would ever index.
            return $this->refuse('Files can only be imported into a library folder.');
        }

        $entries = [];
        /** @var array<string, string> $claimed destination key to the source that claimed it */
        $claimed = [];
        /** @var array<string, bool> $removable Whether each source folder lets a moved file go, asked once. */
        $removable = [];
        $bytes = 0;

        foreach ($sources as $rawSource) {
            $source = PathNormalizer::resolveReal(trim($rawSource));
            if ($source === false || (!is_file($source) && !is_dir($source))) {
                return $this->refuse($this->unreachable(trim($rawSource)));
            }

            $refusal = $this->refuseUnimportableSource($source, $destination);
            if ($refusal instanceof Result) {
                return $refusal;
            }

            $expansion = is_dir($source)
                ? $this->expandDirectory($source, $destination)
                : [[$source, $this->join($destination, basename($source))]];
            if (is_string($expansion)) {
                return $this->refuse($expansion);
            }

            foreach ($expansion as [$file, $newPath]) {
                if (count($entries) >= SettingsRegistry::IMPORT_MAX_FILES) {
                    return $this->refuse(sprintf(
                        'That is more than %s files. Import them in smaller batches.',
                        CountFormatter::format(SettingsRegistry::IMPORT_MAX_FILES),
                    ));
                }

                $unreadable = $this->canRead($file) ? null : $this->cannotRead($file);
                if ($unreadable !== null) {
                    return $this->refuse($unreadable);
                }
                if ($mode === ImportPlan::MODE_MOVE && !($removable[dirname($file)] ??= $this->canWriteIn(dirname($file)))) {
                    return $this->refuse($this->cannotRemove($file));
                }

                // Two dropped items can resolve to the same destination, such as
                // `A/track.mp3` and `B/track.mp3` dropped together, or a file dropped
                // alongside the folder containing it. It is caught here rather than at write
                // time, where the second one finds the first already there and reports a
                // bland "already exists" for a file the user never had in the
                // destination.
                $key = PathNormalizer::onDiskKey($newPath);
                if (isset($claimed[$key])) {
                    return $this->refuse(sprintf(
                        'Two of the dropped items would both become %s.',
                        PathNormalizer::forDisplay($newPath),
                    ));
                }
                $claimed[$key] = $file;

                if (file_exists($newPath)) {
                    return $this->refuse('Already in the destination: ' . PathNormalizer::forDisplay($newPath));
                }

                $size = @filesize($file);
                $bytes += $size === false ? 0 : $size;
                $entries[] = ['path' => $file, 'new_path' => $newPath];
            }
        }

        if ($entries === []) {
            return $this->refuse('There are no files to import in what was dropped.');
        }

        $this->logger->debug(sprintf(
            '%s expanded to %s, %s, mode=%s, destination=%s',
            CountFormatter::withNoun(count($sources), 'source', 'sources'),
            CountFormatter::withNoun(count($entries), 'file', 'files'),
            CountFormatter::withNoun($bytes, 'byte', 'bytes'),
            $mode,
            $destination,
        ), LogCategory::forClass(self::class));

        return Result::successWithArray(
            [
                'plan'  => [
                    'version'         => 1,
                    'mode'            => $mode,
                    'destination_dir' => $destination,
                    'entries'         => $entries,
                ],
                'files' => count($entries),
                'bytes' => $bytes,
            ],
            'Import plan built.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The three ways a source disqualifies itself, each with the sentence that says what to
     * do instead.
     *
     * @return Result<array{plan: array<string, mixed>, files: int, bytes: int}>|null
     */
    private function refuseUnimportableSource(string $source, string $destination): ?Result
    {
        // The app's own files are never an import source, because a copy of config.json or of the
        // tasks folder into a library would hand their contents to anyone who can open the library.
        $boundary = AppFileBoundary::folderRefusal($source, $this->config);
        if ($boundary !== null) {
            return $this->refuse($boundary);
        }

        // A file already in the library is not an import. Bringing a library file back in
        // through this path registers a second durable identity for it, a new media_files
        // row and a new media_item, while the original row goes on pointing at a file a move
        // has deleted. Move and copy exist for this and keep identity intact. See
        // docs/MEDIA_IDENTITY.md. Refusing here is what keeps that guarantee.
        //
        // The sentence has to name both ways out, because "use Move or Copy" alone is a dead
        // end for the state people hit this in. A file cut out of one library folder and
        // dropped in another spot inside the same library root is refused on paste-back with
        // advice that cannot be followed. Move and Copy act on a row the library has, and a
        // file that arrived on disk without a scan has none. The reader is otherwise left
        // with a refusal, a suggestion that does nothing, and no way to tell which of the
        // two situations they are in. Naming the folder makes it obvious the file never left
        // the library, which is usually the real surprise.
        if (is_dir($source) && $this->libraryPathGuard->isWithin($source, $this->libraryPathGuard->libraryRoots())) {
            return $this->refuse($this->alreadyInside($source, $source));
        }
        if (is_file($source) && $this->libraryPathGuard->isWithin(dirname($source), $this->libraryPathGuard->libraryRoots())) {
            return $this->refuse($this->alreadyInside($source, dirname($source)));
        }

        // The data root and the folders that hold keys, passwords or browser data are never
        // read, so their contents never land where anyone who can open the library reads them.
        $private = AppFileBoundary::importReadRefusal($source);
        if ($private !== null) {
            return $this->refuse($private);
        }

        // Dropping a folder into itself or into its own subtree: the walk would be feeding
        // itself the files it just wrote.
        if (is_dir($source) && PathNormalizer::isAncestorOrEqualOnDisk($source, $destination)) {
            return $this->refuse('A folder cannot be imported into itself.');
        }

        return null;
    }

    /**
     * Every file under $source, each paired with the destination that preserves its position
     * in the dropped tree: `<destination>/<dropped folder name>/<relative path>`.
     *
     * The cap is checked inside the walk rather than after it. Counting first and rejecting
     * second still walks the whole tree, which is the cost the cap exists to avoid. See
     * {@see SettingsRegistry::IMPORT_MAX_FILES}.
     *
     * Symlinks are not followed, matching the library scanner's own rule: a linked directory
     * is not a second copy of its contents, and following one is how a walk finds a cycle.
     *
     * Directories come first in the walk, so one the server cannot enter is named before the
     * iterator would throw on it.
     *
     * @return list<array{0: string, 1: string}>|string The sentence when the walk had to stop.
     */
    private function expandDirectory(string $source, string $destination): array|string
    {
        if (!$this->canEnter($source)) {
            return $this->cannotEnter($source, $source);
        }

        $root = $this->join($destination, basename($source));
        $prefixLength = strlen(rtrim($source, '/\\')) + 1;

        // `UNIX_PATHS` is not used. It rewrites only the part the iterator walks and leaves
        // the caller's prefix as it was, which on Windows produces `C:\drop\Show/a.mkv`,
        // one path with both separators, and that goes into the persisted `job_inputs.plan_json`.
        // A plan holds paths in the platform's own form, like every move and copy plan. See
        // PathActionPlanBuilder's folder expansion. There is one convention per stored
        // path.
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        $found = [];
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isDir() && !$file->isLink() && !$this->canEnter($file->getPathname())) {
                return $this->cannotEnter($file->getPathname(), $file->getPathname());
            }
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }
            if (count($found) >= SettingsRegistry::IMPORT_MAX_FILES) {
                $this->logger->warning('Abandoned the walk of ' . $source . ' at the file cap.', LogCategory::forClass(self::class));
                return sprintf(
                    'That folder holds more than %s files. Import it in smaller batches.',
                    CountFormatter::format(SettingsRegistry::IMPORT_MAX_FILES),
                );
            }

            $absolute = $file->getPathname();
            // A dropped home folder holds its hidden folders, which the walk would otherwise read.
            $private = AppFileBoundary::importReadRefusal($absolute, resolve: false);
            if ($private !== null) {
                return $private;
            }
            $relative = ltrim(substr($absolute, $prefixLength), '/\\');
            $found[] = [$absolute, $this->join($root, $relative)];
        }

        return $found;
    }

    /**
     * Says why a source could not be resolved: a folder above it keeps the server out, or it
     * is gone.
     *
     * `realpath()` answers false for both. The folders are walked from the root, because a
     * folder under one the server cannot enter cannot be asked about at all.
     */
    private function unreachable(string $source): string
    {
        $folders = [];
        for ($folder = dirname($source); $folder !== dirname($folder); $folder = dirname($folder)) {
            array_unshift($folders, $folder);
        }

        foreach ($folders as $folder) {
            if (is_dir($folder) && !$this->canEnter($folder)) {
                return $this->cannotEnter($source, $folder);
            }
        }

        return 'This item is no longer on disk: ' . PathNormalizer::forDisplay($source);
    }

    private function cannotEnter(string $item, string $folder): string
    {
        return sprintf(
            'The Tabularr server cannot read %s, because its account has no permission to enter %s. '
            . 'Give that account access, or move the item somewhere it can read.',
            PathNormalizer::forDisplay($item),
            PathNormalizer::forDisplay($folder),
        );
    }

    private function cannotRead(string $file): string
    {
        return sprintf(
            'The Tabularr server cannot read %s, because its account has no read permission on it. '
            . 'Give that account access, or move the file somewhere it can read.',
            PathNormalizer::forDisplay($file),
        );
    }

    private function cannotRemove(string $file): string
    {
        return sprintf(
            'The Tabularr server can copy %s but cannot remove it, because its account has no '
            . NameMark::fromStars('write permission on %s. Choose *Copy Here*, or give that account write permission.'),
            PathNormalizer::forDisplay($file),
            PathNormalizer::forDisplay(dirname($file)),
        );
    }

    /**
     * Whether the server's account may look inside a folder.
     *
     * `is_executable()` is the search permission on a POSIX folder. On Windows it reads the file
     * extension, so a folder there counts as enterable. A stat of `folder/.` cannot answer this,
     * because FrankenPHP's thread-safe build normalizes the `.` away first.
     */
    protected function canEnter(string $folder): bool
    {
        return HostPlatform::current()->isWindows() || is_executable($folder);
    }

    protected function canRead(string $file): bool
    {
        return is_readable($file);
    }

    /**
     * Whether the server's account may remove a file from a folder, asked by a write, because
     * is_writable() answers no for a folder on a Windows share that takes writes.
     */
    protected function canWriteIn(string $folder): bool
    {
        return $this->writeProbe->probe($folder)->isWritable();
    }

    private function join(string $directory, string $relative): string
    {
        return rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    /**
     * Says that an item is already in the library, in a form the reader can act on.
     *
     * It names three things, because leaving any one out makes the sentence useless: which
     * item, since they may have selected several, which library folder it sits in, since the
     * usual surprise is that it never left the library, and both remedies, Move or Copy when
     * the library already lists it and a scan when it does not.
     *
     * It does not look the path up in `media_files` to pick one remedy. That needs a
     * repository this service does not have, and it is still a guess, because a row can
     * exist for the old path while the file sits at a new one, which is the state that
     * produces this refusal. Naming both costs one clause and is never wrong.
     */
    private function alreadyInside(string $item, string $container): string
    {
        return sprintf(
            NameMark::fromStars('%s is already inside your library folder %s. Use *Move* or *Copy* to put it somewhere ')
            . NameMark::fromStars('else, or run *Scan & Update* if the library does not list it yet.'),
            PathNormalizer::forDisplay($item),
            PathNormalizer::forDisplay($this->libraryPathGuard->rootContaining($container) ?? $container),
        );
    }

    /**
     * A refusal is addressed to the person who dropped the files, so it says what they can
     * do about it and names no internals. The path that failed is rendered with
     * {@see PathNormalizer::forDisplay()}, in the user's own separator convention rather
     * than the app's storage form.
     *
     * @return Result<array{plan: array<string, mixed>, files: int, bytes: int}>
     */
    private function refuse(string $reason): Result
    {
        return Result::invalidArgumentFailure($reason, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
