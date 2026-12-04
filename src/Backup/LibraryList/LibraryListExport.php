<?php

declare(strict_types=1);

namespace App\Backup\LibraryList;

use App\Core\Utils\Cast;

/**
 * One finished library list: its folder, what it was asked for and what it holds.
 *
 * Its manifest, {@see LibraryListExport::MANIFEST}, sits in the folder beside the files, so the
 * folder describes itself without the database it exists to outlive. `writtenAt` is a Unix
 * timestamp, and `fileNames` lists the files a person downloads, the manifest left out.
 */
final readonly class LibraryListExport
{
    /** The manifest's file name inside an export's folder. */
    public const string MANIFEST = 'export.json';

    /** The manifest layout this build writes and reads. */
    public const int FORMAT = 1;

    /** @param list<string> $fileNames */
    public function __construct(
        public string $folderName,
        public string $path,
        public int $writtenAt,
        public string $forDate,
        public bool $removedOnly,
        public LibraryListTrigger $trigger,
        public int $titles,
        public int $files,
        public int $sizeBytes,
        public array $fileNames,
    ) {}

    /** @return array<string, mixed> The manifest's contents. */
    public function toManifest(): array
    {
        return [
            'format' => self::FORMAT,
            'written_at' => gmdate(DATE_ATOM, $this->writtenAt),
            'for_date' => $this->forDate,
            'files_listed' => $this->removedOnly ? 'removed' : 'every',
            'trigger' => $this->trigger->value,
            'titles' => $this->titles,
            'files' => $this->files,
            'size_bytes' => $this->sizeBytes,
            'file_names' => $this->fileNames,
        ];
    }

    /**
     * The export a folder's manifest describes, or null when it is not one this build wrote.
     *
     * @param array<mixed> $manifest
     */
    public static function fromManifest(string $folderName, string $path, array $manifest): ?self
    {
        $writtenAt = strtotime(Cast::toString($manifest['written_at'] ?? ''));
        $trigger = LibraryListTrigger::tryFrom(Cast::toString($manifest['trigger'] ?? ''));
        if (Cast::toInt($manifest['format'] ?? 0) !== self::FORMAT || $writtenAt === false || $trigger === null) {
            return null;
        }

        $fileNames = [];
        foreach (is_array($manifest['file_names'] ?? null) ? $manifest['file_names'] : [] as $name) {
            $name = Cast::toString($name);
            if ($name !== '' && basename($name) === $name && $name !== self::MANIFEST) {
                $fileNames[] = $name;
            }
        }

        return new self(
            $folderName,
            $path,
            $writtenAt,
            Cast::toString($manifest['for_date'] ?? ''),
            Cast::toString($manifest['files_listed'] ?? '') === 'removed',
            $trigger,
            Cast::toInt($manifest['titles'] ?? 0),
            Cast::toInt($manifest['files'] ?? 0),
            Cast::toInt($manifest['size_bytes'] ?? 0),
            $fileNames,
        );
    }
}
