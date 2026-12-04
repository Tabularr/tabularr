<?php

declare(strict_types=1);

namespace App\Library\Libraries;

/**
 * One folder directly under a library path whose titles a signal places at `$titleDepth`,
 * counted from the folder as an exception counts. `$source` names the connection for a root
 * folder and the tagged subfolder for folder ids. `$readDepth` is where the current layout
 * reads them, counted the same way, or null where the layout was not compared.
 */
final readonly class TitleFolderFinding
{
    public function __construct(
        public string            $libraryPath,
        public string            $folder,
        public int               $titleDepth,
        public TitleFolderSignal $signal,
        public string            $source,
        public string            $itemLabel = '',
        public ?int              $readDepth = null,
    ) {}

    /** Why the folder holds titles, as a clause such as "Sonarr keeps series in it". */
    public function reason(): string
    {
        if ($this->signal === TitleFolderSignal::FolderIds) {
            return 'its subfolders carry IDs, such as ' . $this->source;
        }

        return $this->source . ' keeps ' . ($this->itemLabel !== '' ? $this->itemLabel : 'titles') . ' in it';
    }
}
