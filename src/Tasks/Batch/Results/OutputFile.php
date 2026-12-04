<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\ScriptTaskApi;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;

/**
 * Describes a new file produced by a processor. It carries no database id, because the
 * orchestrator resolves that. `fromPath` is the file's previous path, which an
 * {@see OutputKind::MoveAuxiliary} output carries, or the file an {@see OutputKind::AddIndependent}
 * output was cut from, as a split's part subtitle is cut from the multi-episode subtitle.
 * `trashPath` is where the file went, which an {@see OutputKind::TrashJoined} output and a
 * {@see OutputKind::TrashConsumed} one that went to the trash carry. `plexPlaces` is what a file that was given
 * another episode number is told Plex by the app's `.plexmatch`, as `season:number` by path.
 */
#[ScriptTaskApi('A task that writes a new file names it.')]
final readonly class OutputFile
{
    public function __construct(
        public string     $path,
        public OutputKind $kind,
        public ?string    $fromPath = null,
        public ?string    $trashPath = null,
        /** @var array<string, string> */
        public array      $plexPlaces = [],
    ) {}

    /**
     * One {@see OutputKind::MoveAuxiliary} output per sidecar that followed the processed file, and per
     * file of a folder that did.
     *
     * @param list<SidecarMove> $moves
     * @return list<self>
     */
    public static function movedSidecars(array $moves): array
    {
        $outputs = [];
        foreach ($moves as $move) {
            foreach ($move->isFolder ? SidecarFiles::filesOf($move) : [$move->oldPath => $move->newPath] as $oldPath => $newPath) {
                $outputs[] = new self($newPath, OutputKind::MoveAuxiliary, (string) $oldPath);
            }
        }

        return $outputs;
    }
}
