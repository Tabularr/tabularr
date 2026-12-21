<?php

declare(strict_types=1);

namespace App\MediaManager\FileRecords;

use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Rename\OwedRenameNote;

/**
 * What a media manager recorded for one file before Tabularr renamed it, written down before the file
 * moves, because the library scan that follows removes the record of a file name that is gone, and leaves
 * the record of a file name that another file took with that file.
 */
final readonly class OwedFileRecord
{
    /**
     * @param int $id The row's number in the owed work ledger, or 0 for one that is not written yet.
     * @param string $titlePath The title folder the file is in after the rename.
     * @param int $connectionId The connection whose record it is.
     * @param int $itemId The title's ID there, which is another one than the title's of `$titlePath` after a move to another title.
     * @param array{size: int, mtime: int, inode: int} $file The file itself, so it is known again at either path.
     * @param ManagedFileRecord|null $own The file's record before the rename, or null when the media manager did not answer or, with `$known` null too, had none.
     * @param array{id: int, release_group: string, edition: string, quality: string, languages: list<string>}|null $known What Tabularr last read of that record, held only when the media manager did not answer.
     * @param ManagedFileRecord|null $former The record that was at the new path before the rename, or null.
     * @param bool $isChanged Whether something wrote the file anew since the rename, which no row holds.
     * @param RecordBeforeRename|null $undoes What the file's record was before the rename this one undoes, and after it, or null for a rename that undoes none.
     */
    public function __construct(
        public int $id,
        public string $titlePath,
        public string $oldPath,
        public string $newPath,
        public RenamedFilePlace $place,
        public int $connectionId,
        public int $itemId,
        public array $file,
        public ?ManagedFileRecord $own,
        public ?array $known = null,
        public ?ManagedFileRecord $former = null,
        public ProcessIdentity $writer = new ProcessIdentity(0, ''),
        public OwedRenameNote $note = new OwedRenameNote(),
        public bool $isChanged = false,
        public ?RecordBeforeRename $undoes = null,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $detail = Json::decodeStoredArrayOrEmpty(RowCast::string($row['detail'] ?? ''));
        $file = is_array($detail['file'] ?? null) ? $detail['file'] : [];

        return new self(
            RowCast::int($row['subject_id'] ?? 0),
            RowCast::string($row['source'] ?? ''),
            Cast::toString($detail['old_path'] ?? ''),
            RowCast::string($row['subject_path'] ?? ''),
            RenamedFilePlace::tryFrom(Cast::toString($detail['place'] ?? '')) ?? RenamedFilePlace::Held,
            Cast::toInt($detail['connection_id'] ?? 0),
            Cast::toInt($detail['item_id'] ?? 0),
            ['size' => Cast::toInt($file['size'] ?? 0), 'mtime' => Cast::toInt($file['mtime'] ?? 0), 'inode' => Cast::toInt($file['inode'] ?? 0)],
            ManagedFileRecord::fromStored(is_array($detail['own'] ?? null) ? $detail['own'] : null),
            self::knownOf($detail['known'] ?? null),
            ManagedFileRecord::fromStored(is_array($detail['former'] ?? null) ? $detail['former'] : null),
            new ProcessIdentity(Cast::toInt($detail['worker_pid'] ?? 0), Cast::toString($detail['worker_start_mark'] ?? '')),
            OwedRenameNote::from($detail),
            undoes: RecordBeforeRename::fromStored($detail['undoes'] ?? null),
        );
    }

    /** @return array<string, mixed> What the row's `detail` holds. */
    public function stored(): array
    {
        return [
            'old_path'          => $this->oldPath,
            'place'             => $this->place->value,
            'connection_id'     => $this->connectionId,
            'item_id'           => $this->itemId,
            'file'              => $this->file,
            'own'               => $this->own?->stored(),
            'known'             => $this->known,
            'former'            => $this->former?->stored(),
            'worker_pid'        => $this->writer->pid,
            'worker_start_mark' => $this->writer->startMark,
            'undoes'            => $this->undoes?->stored(),
        ] + $this->note->stored();
    }

    /** @param array<string, mixed> $changed The properties that differ, by their names. */
    public function with(array $changed): self
    {
        return clone($this, $changed);
    }

    /** @return array{id: int, release_group: string, edition: string, quality: string, languages: list<string>}|null */
    private static function knownOf(mixed $known): ?array
    {
        return !is_array($known) ? null : [
            'id'            => Cast::toInt($known['id'] ?? 0),
            'release_group' => Cast::toString($known['release_group'] ?? ''),
            'edition'       => Cast::toString($known['edition'] ?? ''),
            'quality'       => Cast::toString($known['quality'] ?? ''),
            'languages'     => array_values(array_map(Cast::toString(...), is_array($known['languages'] ?? null) ? $known['languages'] : [])),
        ];
    }

    /** Whether an earlier attempt failed or the run ended before this one, so a person had time to change the record. */
    public function isLate(ProcessIdentity $self): bool
    {
        return $this->note->tries > 0 || $this->writer->pid !== $self->pid || $this->writer->startMark !== $self->startMark;
    }
}
