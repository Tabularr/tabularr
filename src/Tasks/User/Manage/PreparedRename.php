<?php

declare(strict_types=1);

namespace App\Tasks\User\Manage;

use App\Core\Files\LongNameMode;
use App\Library\Rename\SidecarMove;
use App\Tasks\Plans\RenameEntry;

/**
 * The name {@see RenameFiles} worked out for one file of its plan, with what goes along with the file and
 * what its report says of the name, before anything is renamed.
 */
final readonly class PreparedRename
{
    /**
     * @param string $path The path the file has now.
     * @param string $folder The folder the file goes to, which is its own except for an undo that moves it back.
     * @param string $requestedName The file name the plan asked for, before Long Name Handling shortened it.
     * @param list<SidecarMove> $sidecars
     * @param list<int> $skippedEdits The direct edits that did not fit this file.
     * @param array{template: string, label: string}|null $template The template the name came from, or null.
     */
    public function __construct(
        public string $path,
        public RenameEntry $entry,
        public string $folder,
        public string $newName,
        public string $requestedName,
        public array $sidecars,
        public array $skippedEdits,
        public ?array $template,
        public ?LongNameMode $longNames,
    ) {}

    public function newPath(): string
    {
        return $this->folder . '/' . $this->newName;
    }

    /** Whether the file keeps its name and only goes back to another folder. */
    public function onlyMoves(): bool
    {
        return $this->folder !== dirname($this->path) && $this->newName === basename($this->path);
    }

    /** @param list<SidecarMove> $sidecars */
    public function to(string $requestedName, string $newName, array $sidecars): self
    {
        return clone($this, ['requestedName' => $requestedName, 'newName' => $newName, 'sidecars' => $sidecars]);
    }
}
