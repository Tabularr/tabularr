<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeRename;

use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * What a person chose in Reorder Files for a series no media manager manages, with the rename that
 * follows it, as one `reorder-rename` row of the owed work ledger holds it.
 */
final readonly class OwedReorder
{
    /**
     * @param int $id The row, or 0 before it is written.
     * @param array<int, list<string>> $answers The provider's episodes each entry holds, by entry.
     * @param string $chosenParts The groups of parts, as the rename's option takes them.
     * @param int $writtenAt When the person asked, as a Unix time.
     */
    public function __construct(
        public int $id,
        public int $titleId,
        public string $titlePath,
        public string $service,
        public array $answers,
        public string $chosenParts,
        public ProcessIdentity $writer,
        public int $writtenAt,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $detail = Json::decodeStoredArrayOrEmpty(RowCast::string($row['detail'] ?? ''));
        $answers = [];
        foreach (is_array($detail['answers'] ?? null) ? $detail['answers'] : [] as $entryId => $episodes) {
            $answers[(int) $entryId] = array_values(array_map(Cast::toString(...), is_array($episodes) ? $episodes : []));
        }

        return new self(
            RowCast::int($row['id'] ?? 0),
            Cast::toInt($detail['title_id'] ?? 0),
            RowCast::string($row['title_path'] ?? ''),
            Cast::toString($detail['service'] ?? ''),
            $answers,
            Cast::toString($detail['chosen_parts'] ?? ''),
            new ProcessIdentity(Cast::toInt($detail['worker_pid'] ?? 0), Cast::toString($detail['worker_start_mark'] ?? '')),
            Cast::toInt($detail['written_at'] ?? 0),
        );
    }

    /** The same choices for the series at the folder it is in now. */
    public function inFolder(string $titlePath): self
    {
        return clone($this, ['titlePath' => $titlePath]);
    }

    /** @return array<string, mixed> What the row's detail holds. */
    public function stored(): array
    {
        return [
            'title_id' => $this->titleId,
            'service' => $this->service,
            'answers' => (object) $this->answers,
            'chosen_parts' => $this->chosenParts,
            'worker_pid' => $this->writer->pid,
            'worker_start_mark' => $this->writer->startMark,
            'written_at' => $this->writtenAt,
        ];
    }
}
