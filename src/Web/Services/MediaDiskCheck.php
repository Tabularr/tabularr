<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\DiskOps;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\PathGuard;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;

/**
 * Checks the files and folders the media grid shows against the disk, for Check Files on Disk.
 *
 * The grid asks once scrolling has rested, for the rows in view, so a block of rows never waits
 * on a share. One {@see UnreachableRootGuard::ask()} answers every path with one child per
 * share and waits at most {@see SettingsRegistry::MEDIA_TABLE_CHECK_PATIENCE_SECONDS}. A path the
 * share has not answered by then, or whose root is marked as not answering, gets no answer, and
 * the grid asks again on its next rest.
 *
 * A file the disk lacks reads as missing, and one whose size or modification time differs from
 * what the scan recorded reads as changed. The check names the files of both, and the controller
 * hands them to {@see queueAutoScan()} once the answer is sent, so a writer holding the main
 * database never holds the answer.
 */
class MediaDiskCheck
{
    /** The most files one check asks about, a screen of rows and its margin many times over. */
    public const int MAX_FILES = 400;

    /** The most folders one check asks about. */
    public const int MAX_FOLDERS = 100;

    public function __construct(
        private readonly Config                $config,
        private readonly UnreachableRootGuard  $rootGuard,
        private readonly MediaFileRepository   $mediaFileRepository,
        private readonly LibraryRepository     $libraryRepository,
        private readonly ChangedFolderScan     $changedFolderScan,
        private readonly LoggerInterface       $logger,
        private readonly MonotonicClock        $clock,
    ) {}

    /**
     * What the disk says about each file and folder, as a {@see DiskCheckState} value, and the
     * files it found missing or changed, each path with the modification time the disk gave, or
     * null for a missing one. A file or folder the disk gave no answer about is left out, and so
     * is everything while the check is off. A folder outside every library is never asked about.
     *
     * @param list<int>    $fileIds
     * @param list<string> $folders
     * @return Result<array{files: array<int, string>, folders: array<string, string>, changed: array<string, int|null>}>
     */
    public function check(array $fileIds, array $folders): Result
    {
        if (!$this->config->settingBool('ui.check_file')) {
            return Result::successWithArray(['files' => [], 'folders' => [], 'changed' => []]);
        }
        $startedAt = $this->clock->now();
        $records = $this->mediaFileRepository->findLiveDiskRecordsByIds(array_slice($fileIds, 0, self::MAX_FILES));
        if ($records->isFailure()) {
            return $records;
        }
        $inLibraries = $this->foldersInLibraries(array_slice($folders, 0, self::MAX_FOLDERS));

        $questions = [];
        $askedFiles = [];
        foreach ($records->getValue() as $fileId => $record) {
            $askedFiles[count($questions)] = $fileId;
            $questions[] = [DiskOps::STAT, $record['file_path']];
        }
        $askedFolders = [];
        foreach ($inLibraries as $folder) {
            $askedFolders[count($questions)] = $folder;
            $questions[] = [DiskOps::IS_DIR, $folder];
        }
        $answers = $questions === [] ? [] : $this->rootGuard->ask($questions, SettingsRegistry::MEDIA_TABLE_CHECK_PATIENCE_SECONDS);

        $files = [];
        $changed = [];
        foreach ($askedFiles as $index => $fileId) {
            if (!array_key_exists($index, $answers)) {
                continue;
            }
            $record = $records->getValue()[$fileId];
            $state = self::fileState($answers[$index], $record['file_size'], $record['file_mtime']);
            $files[$fileId] = $state->value;
            if ($state !== DiskCheckState::Present) {
                $changed[$record['file_path']] = $state === DiskCheckState::Stale && is_array($answers[$index])
                    ? RowCast::int($answers[$index]['mtime'] ?? null)
                    : null;
            }
        }
        $folderStates = [];
        foreach ($askedFolders as $index => $folder) {
            if (is_bool($answers[$index] ?? null)) {
                $folderStates[$folder] = ($answers[$index] ? DiskCheckState::Present : DiskCheckState::Missing)->value;
            }
        }

        $this->logger->debug(sprintf(
            'Disk check of %s files and %s folders answered %s in %d ms.',
            CountFormatter::format(count($askedFiles)),
            CountFormatter::format(count($askedFolders)),
            CountFormatter::format(count($files) + count($folderStates)),
            (int) (($this->clock->now() - $startedAt) * 1000),
        ), LogCategory::forClass(self::class));

        return Result::successWithArray(['files' => $files, 'folders' => $folderStates, 'changed' => $changed]);
    }

    /**
     * Queues Auto-Scan Folders with Changed Files for the folders of the files a check found
     * missing or changed. It writes the main database's jobs table, so it runs after the answer
     * is sent.
     *
     * @param array<string, int|null> $changed What {@see check()} answered.
     */
    public function queueAutoScan(array $changed): void
    {
        $this->changedFolderScan->queue($changed);
    }

    /**
     * A file's state from its stat answer: missing when nothing or something other than a file
     * is there, changed when its size or modification time differs from the scan's record. A
     * record in milliseconds is compared in seconds, as the disk gives it.
     */
    public static function fileState(mixed $stat, int $recordedSize, int $recordedMtime): DiskCheckState
    {
        if (!is_array($stat) || ($stat['type'] ?? null) !== 'file') {
            return DiskCheckState::Missing;
        }
        $recordedSeconds = $recordedMtime >= 1_000_000_000_000 ? intdiv($recordedMtime, 1000) : $recordedMtime;

        return RowCast::int($stat['mtime'] ?? null) !== $recordedSeconds || RowCast::int($stat['size'] ?? null) !== $recordedSize
            ? DiskCheckState::Stale
            : DiskCheckState::Present;
    }

    /**
     * The folders inside a library, so a check never makes the server reach a path, or a share
     * on another computer, outside every library.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    private function foldersInLibraries(array $folders): array
    {
        if ($folders === []) {
            return [];
        }
        $libraryPaths = $this->libraryRepository->listPathStrings(null);
        if ($libraryPaths->isFailure()) {
            $this->logger->warning('The disk check could not read the library paths, so it checks no folder.', LogCategory::forClass(self::class));

            return [];
        }

        return array_values(array_filter(
            array_unique($folders),
            fn(string $folder): bool => $folder !== '' && PathGuard::isAllowed($folder, $libraryPaths->getValue()),
        ));
    }
}
