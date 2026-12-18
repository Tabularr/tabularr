<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\ScriptTaskApi;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;

/**
 * Where a processor writes the output that will replace a media file.
 *
 * This is not the app's scratch space. {@see \App\Core\Utils\TempPathProvider} owns that,
 * for mediainfo and ffprobe list files and for command wrappers. Those belong under the
 * data root because they are small, are not media, and are installed nowhere.
 *
 * The default placement writes `.tmp/<stem>.<8 hex>.<ext>` beside the source, and a `custom`
 * placement writes it in the `.tmp/` of `temp_dir`, which can be a folder people keep other
 * files in. Beside makes the
 * install a rename rather than a cross-device copy, because on the `.deb`, the Docker
 * image and the Windows service the data root and the media mount are different
 * filesystems by construction. It needs write access to the media folder, which the
 * install itself needs anyway.
 *
 * The real extension is always last, because ffmpeg reads the container off the name. The
 * eight hex characters before it say the file is not one anybody meant to keep, and the
 * hidden directory is what keeps it out of the index.
 *
 * The free-space check happens here, when the path is handed out, rather than when the
 * write fails. On an install whose data volume is smaller than one remux output that is
 * the difference between failing in a second and failing after an hour of encoding.
 */
#[ScriptTaskApi('Where an output is written before it is installed.')]
class OutputTempPathProvider
{
    public function __construct(
        private readonly Config               $config,
        private readonly TempFileRegistry     $registry,
        private readonly ResultHandler        $resultHandler,
        private readonly LoggerInterface      $logger,
        private readonly DirectoryWriteAccess $directoryWriteAccess,
        private readonly FileTransfer         $fileTransfer,
        private readonly HeldOutputTemps      $heldOutputTemps,
    ) {}

    /**
     * A fresh, unused output path for the file that is about to be replaced.
     *
     * @param string      $sourcePath The media file the output will replace.
     * @param string|null $extension  The output's container when it differs from the
     *                                source's (a conversion). Null keeps the source's.
     * @param list<string>|null $sizedBy The files whose sizes together estimate the output's,
     *                                   when the source does not, as for a subtitle file read
     *                                   from a video's picture track, or null for the source.
     * @param int|null $outputBytes The output's size, or the most it can be, when the task knows
     *                              it before it writes, as for a subtitle it has read or a
     *                              script it has written, which takes the place of every other
     *                              estimate. A task whose output can be larger than its source,
     *                              such as a music file with a cover added, gives it or sizes the
     *                              output by every file it holds, because an estimate under a
     *                              hundredth of the margin keeps no margin.
     * @return Result<string>
     */
    public function forSource(string $sourcePath, ?string $extension = null, ?array $sizedBy = null, ?int $outputBytes = null): Result
    {
        $rootResult = $this->rootFor($sourcePath);
        if ($rootResult->isFailure()) {
            return $rootResult;
        }
        $root = $rootResult->getValue();

        return $this->issuePath($root, $sourcePath, $sourcePath, $extension, $sizedBy, installsBeside: true, outputBytes: $outputBytes);
    }

    /**
     * A fresh, unused output path for one file made from all of these, beside the first of
     * them. The free space check covers their sizes together.
     *
     * @param non-empty-list<string> $sourcePaths
     * @return Result<string>
     */
    public function forSources(array $sourcePaths, string $extension): Result
    {
        $rootResult = $this->rootFor($sourcePaths[0]);
        if ($rootResult->isFailure()) {
            return $rootResult;
        }

        return $this->issuePath($rootResult->getValue(), $sourcePaths[0], $sourcePaths[0], $extension, $sourcePaths, installsBeside: true);
    }

    /**
     * Stages an additional output beside its final path, regardless of replacement temp placement.
     * @return Result<string>
     */
    public function forDestination(string $finalPath, string $sourcePath): Result
    {
        $root = TempDirectoryNames::outputTempDirectoryFor(dirname($finalPath));
        return $this->issuePath($root, $sourcePath, $finalPath, null);
    }

    /**
     * @param list<string>|null $sizedBy The files whose sizes together estimate the output's,
     *                                   or null for the source alone.
     * @param bool $installsBeside Whether the output installs beside the source, so a root in
     *                             another folder also needs room there for the output's copy,
     *                             while the original still holds its own.
     * @param int|null $outputBytes The output's known size, which takes the place of `$sizedBy`.
     * @return Result<string>
     */
    private function issuePath(string $root, string $sourcePath, string $namePath, ?string $extension, ?array $sizedBy = null, bool $installsBeside = false, ?int $outputBytes = null): Result
    {
        $this->removeAbandonedOutputs($sourcePath);

        $created = $this->fileTransfer->createDirectory($root)->log($this->resultHandler, __METHOD__);
        if ($created->isFailure()) {
            return Result::fileSystemFailure(
                'Could not create the output temp folder: ' . $root,
            )->withCause($created)->withCategory(LogCategory::forClass(self::class));
        }

        $spaceResult = $this->checkFreeSpace($root, $sourcePath, $sizedBy ?? [$sourcePath], $outputBytes);
        if ($spaceResult->isFailure()) {
            return $spaceResult;
        }
        $beside = dirname($sourcePath);
        if ($installsBeside && !PathNormalizer::equalsOnDisk($root, TempDirectoryNames::outputTempDirectoryFor($beside))) {
            $besideResult = $this->checkFreeSpace($beside, $sourcePath, $sizedBy ?? [$sourcePath], $outputBytes);
            if ($besideResult->isFailure()) {
                return $besideResult;
            }
        }

        $path = $root . DIRECTORY_SEPARATOR . $this->nameFor($namePath, $extension);

        // Best-effort: a bookkeeping row that will not save is not a reason to refuse to
        // process the file. The scan's backstop sweeps what this would have recorded.
        $this->registry->remember($path, $sourcePath)->log($this->resultHandler, __METHOD__);

        return Result::successWithString($path, 'Output temp path issued.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Removes the outputs an earlier run issued for this source and never finished.
     *
     * A run that a stop or a crash cut off leaves its partial output in `.tmp/`, and the
     * daily sweep reaches it only once it is a day old. The next run on the same file removes
     * it first, which also frees the room the free-space check is about to ask for. A file
     * whose process is alive is that process's work, and a staged output waits for the user,
     * so both stay. A held list that cannot be read removes nothing. The source that a finished
     * move set aside stays too, because it is no output.
     */
    private function removeAbandonedOutputs(string $sourcePath): void
    {
        $issued = $this->registry->issuedFor($sourcePath)->log($this->resultHandler, __METHOD__);
        if ($issued->isFailure() || $issued->getValue() === []) {
            return;
        }
        $held = $this->heldOutputTemps->heldPathKeys()->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return;
        }
        $heldKeys = $held->getValue();

        foreach ($issued->getValue() as $path => $pid) {
            if (($pid > 0 && ProcessUtils::isAlive($pid)) || isset($heldKeys[PathNormalizer::onDiskKey($path)])) {
                continue;
            }
            // The source a move set aside is recorded for the file that is its copy. It is a whole
            // file of a person's, which only FileTransfer removes, once that copy is known whole.
            if (TempDirectoryNames::isMoveFinishingName(basename($path))) {
                continue;
            }
            if (is_file(WindowsLongPath::forPhp($path)) && !@unlink(WindowsLongPath::forPhp($path))) {
                $this->logger->notice('Could not remove the output an earlier run left: ' . LogText::path($path), LogCategory::forClass(self::class));
                continue;
            }
            $this->registry->forget($path)->log($this->resultHandler, __METHOD__);
            $directory = dirname($path);
            if (TempDirectoryNames::isOutputTempDirectory($directory)) {
                @rmdir(WindowsLongPath::forPhp($directory));
            }
            $this->logger->info(
                'Removed the output an earlier run left unfinished for ' . LogText::path($sourcePath) . ': ' . LogText::path($path),
                LogCategory::forClass(self::class),
            );
        }
    }

    /**
     * A fresh name beside an issued temp path, for an output held in Staged Files.
     *
     * The processor that wrote the temp deletes it by name once the file is done, so a held
     * output moves to a name no processor knows. There is no space check, because moving to
     * it is a rename within one directory.
     */
    public function heldPathFor(string $tempPath, string $sourcePath): string
    {
        $path = dirname($tempPath) . DIRECTORY_SEPARATOR
            . $this->nameFor($sourcePath, pathinfo($tempPath, PATHINFO_EXTENSION));
        $this->registry->remember($path, $sourcePath)->log($this->resultHandler, __METHOD__);

        return $path;
    }

    /**
     * Records `$path`, a name a tool writes beside an issued temp under a name of its own, such as
     * ffmpeg's split segments and their list, as an output of `$sourcePath`. A run stopped while the
     * tool writes is ended by a signal before it cleans up, and the row lets that stop and the next
     * run on the file remove what the tool left. The caller gives the name back with {@see release()}
     * once the file is renamed or deleted.
     */
    public function recordWritten(string $path, string $sourcePath): void
    {
        $this->registry->remember($path, $sourcePath)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Drops the registry row for a temp path that has been installed, deleted, or never
     * produced, and takes the `.tmp/` directory with it when nothing else is using it.
     *
     * The directory outlives the file. `FileTransfer::pruneStagingDirectory()` runs only on
     * the stream-copy path and prunes the destination's staging directory, while under the
     * default `beside` placement an install is a rename out of the source folder's own
     * `.tmp/`, which this class created and `FileTransfer` never hears about. Measured on a
     * CIFS share on 2026-09-05: both hops renamed in 16 ms between them, the install was
     * correct in every other respect, and `.tmp/` was still there.
     *
     * {@see OrphanedOutputTempSweeper} removes an empty one on the next scan that walks the
     * folder, so this is not a leak that grows. That scan can be days away, and until then
     * every media folder a task has touched holds a stray directory, hidden on Samba and
     * plainly visible over NFS and on a local library.
     *
     * `@rmdir` on a non-empty directory fails, which is the whole concurrency story: a
     * second job staging into the same folder still has its file there, and the loser of
     * the race does not remove it. The
     * {@see TempDirectoryNames::isOutputTempDirectory()} guard keeps this from deleting any
     * folder but a `.tmp/`.
     */
    public function release(string $path): void
    {
        $this->registry->forget($path)->log($this->resultHandler, __METHOD__);

        $directory = dirname($path);
        if (TempDirectoryNames::isOutputTempDirectory($directory)) {
            @rmdir(WindowsLongPath::forPhp($directory));
        }
    }

    /** The placement this install is configured for. */
    public function placement(): TempPlacement
    {
        return TempPlacement::fromSetting($this->config->fileSettingString('temp_placement'));
    }

    /**
     * The directory the output goes in.
     *
     * @return Result<string>
     */
    private function rootFor(string $sourcePath): Result
    {
        if ($this->placement() === TempPlacement::Beside) {
            return Result::successWithString(
                TempDirectoryNames::outputTempDirectoryFor(dirname($sourcePath)),
                'Output temp placed beside the source.',
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $custom = trim($this->config->fileSettingString('temp_dir'));
        if ($custom === '') {
            // No fallback to the data-root default. Reinstating it for a half-configured
            // install would put the people who never opened this setting back on the
            // cross-device path without telling them.
            return Result::invalidArgumentFailure(
                'Working File Location is Custom Folder, and Temp Folder is empty. Choose a Temp Folder in '
                . SettingsPath::Tasks->value . ', or set Working File Location back to Beside the File.',
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $custom = rtrim($custom, '/\\');

        // The refusal is here rather than at the write, because the write is an hour of
        // encoding away. Only the custom placement is asked: the default writes into a
        // `.tmp/` beside the source, which is the user's own media folder rather than a
        // directory the app owns, and nothing probes it.
        $detail = $this->directoryWriteAccess->notWritableDetail($custom);
        if ($detail !== null) {
            return Result::fileSystemFailure(sprintf(
                'The working folder cannot be written: %s%s A task that produces a file has '
                . 'nowhere to put it. %s, or set a different folder in ' . SettingsPath::Tasks->value . '.',
                $custom,
                $detail === '' ? '.' : '. ' . $detail . '.',
                FolderWriteAdvice::forDetail($detail),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString(
            TempDirectoryNames::outputTempDirectoryFor($custom),
            'Output temp placed in the configured folder.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * `<stem>.<8 hex>.<ext>`, with the real extension last, in one filesystem name.
     *
     * The stem's own extension is dropped rather than kept, so a source called
     * `Movie.2020.mkv` yields `Movie.2020.a1b2c3d4.mkv` and not something with two.
     */
    private function nameFor(string $sourcePath, ?string $extension): string
    {
        $stem = pathinfo($sourcePath, PATHINFO_FILENAME);
        $suffix = TempDirectoryNames::uniqueSegment();
        $ext = ltrim($extension ?? pathinfo($sourcePath, PATHINFO_EXTENSION), '.');

        // A source with no extension at all is rare but real, and a trailing dot would be
        // a worse name than none.
        return FittedFileName::fit('', $stem, $ext === '' ? '.' . $suffix : '.' . $suffix . '.' . $ext);
    }

    /**
     * How much room the chosen root has left.
     *
     * The only seam on this class. A development host has hundreds of gigabytes free, so
     * the refusal below is unreachable from a test that cannot say otherwise. Production
     * never overrides it.
     */
    protected function freeSpaceOf(string $directory): float|false
    {
        return @disk_free_space(WindowsLongPath::forPhp($directory));
    }

    /**
     * Refuse before the work starts when the chosen root cannot hold the output.
     *
     * The source's own size is the estimate unless the caller gives a better one: a remux is
     * roughly its input, a re-encode is usually smaller, and the margin covers the cases where
     * "roughly" is generous. An output estimated under a hundredth of the margin, such as a
     * subtitle file, keeps only its own size free, because it cannot fill a disk, and a disk that
     * is nearly full is where a person most needs a small file written.
     * `disk_free_space()` returning false is not a refusal, because a share that will not
     * answer the question has not said no.
     *
     * @param list<string> $sizedBy
     * @return Result<string>
     */
    private function checkFreeSpace(string $root, string $sourcePath, array $sizedBy, ?int $outputBytes = null): Result
    {
        $needed = $outputBytes ?? 0;
        foreach ($outputBytes === null ? $sizedBy : [] as $path) {
            $size = @filesize(WindowsLongPath::forPhp($path));
            if ($size === false) {
                return Result::successWithString($root, 'Source size unknown; no space check.', LogLevel::Debug)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $needed += $size;
        }

        $free = $this->freeSpaceOf($root);
        if ($free === false) {
            $this->logger->debug(
                'Could not read the free space of ' . $root . '; proceeding without the check.',
                LogCategory::forClass(self::class),
            );

            return Result::successWithString($root, 'Free space unknown; no space check.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $margin = $needed * 100 < SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES ? 0 : SettingsRegistry::TEMP_FREE_SPACE_MARGIN_BYTES;
        if ($free >= (float) $needed + (float) $margin) {
            return Result::successWithString($root, 'Enough free space.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $size = new ByteFormatter();
        $message = $margin === 0
            ? sprintf('The disk of %s has %s free, less than the %s the output of %s needs, so it was not written.', LogText::path($root), $size->formatStaged((int) $free), $size->formatStaged($needed), LogText::path($sourcePath))
            : sprintf(
                'The disk of %s has %s free, and Tabularr keeps %s free beside each output it writes, so the output of %s, about %s, was not written.',
                LogText::path($root),
                $size->formatStaged((int) $free),
                $size->formatStaged($margin),
                LogText::path($sourcePath),
                $size->formatStaged($needed),
            );

        return Result::fileSystemFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
