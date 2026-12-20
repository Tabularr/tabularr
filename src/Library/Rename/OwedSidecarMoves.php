<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * The sidecars a task wrote down before it moved their video, as one `sidecar-move` row of the owed
 * work ledger holds them: the video's path before and after, each
 * sidecar's move, the process that wrote the row, when, as a Unix time, and what
 * {@see OwedRenameNote} says of the run that wrote it.
 */
final readonly class OwedSidecarMoves
{
    /**
     * The start mark of a row a run handed to the next run, with no process, because a media
     * manager may still move its video after the run stopped waiting, see
     * {@see OwedSidecarMoveRepository::handOver()}.
     */
    public const string HANDED_OVER = 'handed-over';

    /**
     * @param list<SidecarMove> $moves
     * @param bool $byMediaManager Whether Sonarr or Radarr renames the video.
     */
    public function __construct(
        public int $id,
        public string $videoPath,
        public string $newVideoPath,
        public array $moves,
        public ProcessIdentity $writer,
        public int $writtenAt,
        public OwedRenameNote $note = new OwedRenameNote(),
        public bool $byMediaManager = false,
    ) {}

    /** Whether a media manager may still move the video, because it renames it or a run handed the row over. */
    public function mayStillMove(): bool
    {
        return $this->byMediaManager || $this->writer->pid < 1 && $this->writer->startMark === self::HANDED_OVER;
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $detail = Json::decodeStoredArrayOrEmpty(RowCast::string($row['detail'] ?? ''));
        $moves = [];
        foreach (Json::decodeStoredArrayOrEmpty(RowCast::string($row['moves_json'] ?? '')) as $move) {
            if (!is_array($move)) {
                continue;
            }
            $oldPath = Cast::toString($move['old_path'] ?? '');
            $newPath = Cast::toString($move['new_path'] ?? '');
            if ($oldPath !== '' && $newPath !== '') {
                $moves[] = new SidecarMove($oldPath, $newPath, Cast::toBool($move['folder'] ?? false));
            }
        }

        return new self(
            RowCast::int($row['id'] ?? 0),
            RowCast::string($row['video_path'] ?? ''),
            RowCast::string($row['new_video_path'] ?? ''),
            $moves,
            new ProcessIdentity(RowCast::int($row['worker_pid'] ?? 0), RowCast::string($row['worker_start_mark'] ?? '')),
            RowCast::int($row['written_at'] ?? 0),
            OwedRenameNote::from($detail),
            Cast::toBool($detail['by_media_manager'] ?? false),
        );
    }

    /**
     * The moves as `moves_json` holds them.
     *
     * @param list<SidecarMove> $moves
     * @return list<array{old_path: string, new_path: string, folder: bool}>
     */
    public static function stored(array $moves): array
    {
        return array_map(static fn(SidecarMove $move): array => ['old_path' => $move->oldPath, 'new_path' => $move->newPath, 'folder' => $move->isFolder], $moves);
    }
}
