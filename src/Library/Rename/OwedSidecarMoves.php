<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * The sidecars a task wrote down before it moved their video, as one row of
 * `runtime.media_file_owed_sidecar_moves` holds them: the video's path before and after, each
 * sidecar's move, the process that wrote the row, when, as a Unix time, and since when a run
 * could not finish it, as a Unix time, or 0 while no run found that.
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
     */
    public function __construct(
        public int $id,
        public string $videoPath,
        public string $newVideoPath,
        public array $moves,
        public ProcessIdentity $writer,
        public int $writtenAt,
        public int $unfinishedSince = 0,
    ) {}

    /** Whether a run handed the row over while a media manager may still move its video. */
    public function isHandedOver(): bool
    {
        return $this->writer->pid < 1 && $this->writer->startMark === self::HANDED_OVER;
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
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
            RowCast::int($row['unfinished_since'] ?? 0),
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
