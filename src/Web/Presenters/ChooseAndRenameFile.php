<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * One file Choose Episodes and Rename lists, with the episode it is on now and the one chosen for it.
 * An episode is named by its key: Sonarr's id of the episode for a file Sonarr manages, and the
 * provider's id in the order Tabularr numbers the series by for any other file.
 */
final readonly class ChooseAndRenameFile
{
    /**
     * @param int $id The file's library id for a file Sonarr manages, and the media entry of its episode for any other file.
     * @param string $now The key of the episode the file is on now, '' where Tabularr is not sure of it.
     * @param string $chosen The key of the episode chosen for it, '' for none yet.
     * @param string $fixed What the file holds where it cannot be moved here, as a file of two episodes, such as "S01E01-E02", '' for a file that can.
     */
    public function __construct(
        public int $id,
        public string $fileName,
        public string $now,
        public string $chosen,
        public string $fixed = '',
    ) {}

    /** Whether the file is chosen for another episode than the one it is on now. */
    public function moves(): bool
    {
        return $this->fixed === '' && $this->chosen !== '' && $this->chosen !== $this->now;
    }

    public function withChoice(string $chosen): self
    {
        return new self($this->id, $this->fileName, $this->now, $chosen, $this->fixed);
    }
}
