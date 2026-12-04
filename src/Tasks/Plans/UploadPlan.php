<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Config\SettingsRegistry;
use App\Core\Files\FittedFileName;
use App\Core\Files\NetworkShareLookup;
use App\Core\Files\UploadStaging;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;

/**
 * Plan for the Upload Files task: files a browser is sending into one library folder.
 *
 * ```jsonc
 * { "version": 1, "staging_id": "0f3a9c21d4e5b687",
 *   "destination_dir": "D:/Media/Shows/Show/Season 01",
 *   "ask_connections_to_rescan": false,
 *   "on_conflict": "replace", "trash_replaced": true,
 *   "entries": [
 *     { "name": "Show S01E01.en.srt", "path": "D:/Media/Shows/Show/Season 01/Show S01E01.en.srt",
 *       "size": 41213, "mtime": 1790000000 }
 *   ] }
 * ```
 *
 * Every entry lands directly in `destination_dir` under its own name, and `path` must be
 * that join. `on_conflict` says whether the install may overwrite a file already at that
 * path, and a plan without it never does. `trash_replaced` moves each replaced file to the
 * trash first, and means nothing under any other policy. A `keep_both` entry already
 * carries its numbered name. The staging path is derived from the staging id and the entry's index,
 * never read from the plan, because the chunk endpoint writes wherever it points.
 */
final readonly class UploadPlan implements PlanInterface
{
    /** @param list<UploadEntry> $entries */
    private function __construct(
        public string               $stagingId,
        public string               $destinationDir,
        public bool                 $askConnections,
        public UploadConflictPolicy $onConflict,
        public bool                 $trashReplaced,
        private array               $entries,
    ) {}

    #[\Override]
    public static function fromArray(array $raw): Result
    {
        $versionResult = PlanValidation::requireVersion($raw);
        if ($versionResult->isFailure()) {
            return Result::invalidArgumentFailure($versionResult->getMessage(), LogLevel::Notice);
        }

        $stagingId = Cast::toString($raw['staging_id'] ?? '');
        if (preg_match('/^[0-9a-f]{16}$/', $stagingId) !== 1) {
            return self::refuse('staging_id must be 16 lowercase hex digits.');
        }

        $destinationDir = PathNormalizer::normalize(Cast::toString($raw['destination_dir'] ?? ''));
        if ($destinationDir === '' || !PathNormalizer::isAbsolute($destinationDir)) {
            return self::refuse('destination_dir must be an absolute path.');
        }

        $entriesResult = PlanValidation::requireEntries($raw);
        if ($entriesResult->isFailure()) {
            return Result::invalidArgumentFailure($entriesResult->getMessage(), LogLevel::Notice);
        }
        $rawEntries = $entriesResult->getValue();
        if (count($rawEntries) > SettingsRegistry::UPLOAD_MAX_FILES) {
            return self::refuse(sprintf('An upload carries at most %s files.', CountFormatter::format(SettingsRegistry::UPLOAD_MAX_FILES)));
        }

        $entries = [];
        foreach ($rawEntries as $index => $rawEntry) {
            $entry = self::parseEntry($index, $rawEntry, $destinationDir);
            if ($entry->isFailure()) {
                return $entry;
            }
            $entries[] = $entry->getValue();
        }

        $onConflict = UploadConflictPolicy::fromInput($raw['on_conflict'] ?? null);

        return Result::successWithObject(
            new self(
                $stagingId,
                $destinationDir,
                Cast::toBool($raw['ask_connections_to_rescan'] ?? false),
                $onConflict,
                $onConflict === UploadConflictPolicy::Replace && Cast::toBool($raw['trash_replaced'] ?? false),
                $entries,
            ),
            'Plan validated.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Why `$name` cannot be a file name in the library folder `$folder`, or '' when it can.
     *
     * The rules every filesystem shares apply everywhere. The characters and names Windows
     * refuses apply only on a Windows server, because a Linux library may hold a colon. The
     * length is counted in the unit of `$folder`, so a Windows server counts a name on a
     * network share in bytes.
     */
    public static function fileNameProblem(string $name, bool $checkLength = true, string $folder = ''): string
    {
        if ($name === '' || trim($name) === '') {
            return 'A file has no name.';
        }
        if ($name === '.' || $name === '..' || strpbrk($name, "/\\") !== false) {
            return 'A file name cannot be a path: ' . $name;
        }
        $unit = new NetworkShareLookup()->nameLengthUnit($folder);
        if ($checkLength && !FittedFileName::fits($name, $unit)) {
            return sprintf('This file name is longer than the %s a file name can hold: %s', FittedFileName::measure(FittedFileName::MAX_LENGTH, $unit), $name);
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return 'This file name holds a control character: ' . $name;
        }
        if (HostPlatform::current()->isPosix()) {
            return '';
        }
        if (strpbrk($name, '<>:"|?*') !== false || preg_match('/[. ]$/', $name) === 1) {
            return 'Windows does not allow this file name: ' . $name;
        }
        if (preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(\..*)?$/i', $name) === 1) {
            return 'Windows reserves this file name: ' . $name;
        }

        return '';
    }

    /** Where entry `$entry` is staged while its bytes arrive. */
    public function stagingPathFor(UploadEntry $entry): string
    {
        return UploadStaging::pathFor($this->destinationDir, $this->stagingId, $entry->index);
    }

    /** The entry at `$index`, or null when the plan has none there. */
    public function entryAt(int $index): ?UploadEntry
    {
        return $this->entries[$index] ?? null;
    }

    #[\Override]
    public function targetPaths(): array
    {
        return array_map(static fn(UploadEntry $e): string => $e->path, $this->entries);
    }

    /** @return list<UploadEntry> */
    #[\Override]
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * @param array<string, mixed> $rawEntry
     * @return Result<UploadEntry>
     */
    private static function parseEntry(int $index, array $rawEntry, string $destinationDir): Result
    {
        $name = Cast::toString($rawEntry['name'] ?? '');
        $problem = self::fileNameProblem($name, folder: $destinationDir);
        if ($problem !== '') {
            return self::refuse($problem);
        }

        $size = Cast::toIntOrNull($rawEntry['size'] ?? null);
        if ($size === null || $size < 0) {
            return self::refuse('Entry ' . $name . ' has no valid size.');
        }

        $path = PathNormalizer::normalize(Cast::toString($rawEntry['path'] ?? ''));
        if ($path !== $destinationDir . '/' . $name) {
            // Anything else is a plan somebody edited, and the task would write where it says.
            return self::refuse('Entry ' . $name . ' does not land directly in destination_dir.');
        }

        $mtime = Cast::toIntOrNull($rawEntry['mtime'] ?? null);

        return Result::successWithObject(
            new UploadEntry($index, $name, $path, $size, $mtime !== null && $mtime > 0 ? $mtime : null, Cast::toBool($rawEntry['kept_both'] ?? false), isset($rawEntry['requested_name']) ? Cast::toString($rawEntry['requested_name']) : null),
            'Entry validated.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> */
    private static function refuse(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
