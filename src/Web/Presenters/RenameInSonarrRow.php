<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/** One file the Rename in Sonarr dialog lists, with its file name now and the one Sonarr would give it. */
final readonly class RenameInSonarrRow
{
    /**
     * @param string $newName The file name Sonarr would give the file, '' where Sonarr keeps its name.
     * @param string $skip Why Sonarr's rename would leave the file as it is, '' for none.
     */
    public function __construct(
        public int $fileId,
        public string $nameNow,
        public string $newName,
        public string $skip = '',
    ) {}

    /** What the New Name column says: the new file name, Sonarr's reason to leave it, or that Sonarr keeps it. */
    public function newNameText(): string
    {
        return match (true) {
            $this->newName !== '' => $this->newName,
            $this->skip !== ''    => $this->skip,
            default               => 'Sonarr keeps this name',
        };
    }
}
