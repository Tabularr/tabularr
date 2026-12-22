<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * One file Reorder Files lists, with the episode it is on now and the one it is set to.
 * An episode is named by its key: Sonarr's id of the episode for a file Sonarr manages, and the
 * provider's id in the order Tabularr numbers the series by for any other file.
 */
final readonly class ReorderFilesFile
{
    /** What a file Sonarr has on no episode is said to be on, in place of its episodes. */
    public const string ON_NO_EPISODE = 'no episode';

    /** What a file of a series Sonarr manages that Sonarr does not manage and that is no later part holds in place of its episodes. */
    public const string NOT_MANAGED = 'not managed';

    /**
     * @param int $id The file's library id.
     * @param string $now The key of the episode the file is on now, '' where Tabularr is not sure of it.
     * @param string $chosen The key of the episode it is set to, '' for none, which is a blank list.
     * @param string $fixed The episodes the file is on where it cannot be moved here, as a file of two episodes, such as "S01E01-E02", '' for a file that can.
     * @param int $entryId The media entry of the file's episode, for a series no media manager manages, whose answers Tabularr keeps by episode, 0 otherwise.
     * @param int $follows The library id of the file this one moves with, 0 for a file with a list of its own. A later part of an episode, or another file Tabularr has on the same episode, goes where the first file goes, because the rename moves the files of one episode together.
     * @param string $title The title Tabularr gives the episode the file is on, which Rename from Template writes, for a series no media manager manages, '' otherwise.
     */
    public function __construct(
        public int $id,
        public string $fileName,
        public string $now,
        public string $chosen,
        public string $fixed = '',
        public int $entryId = 0,
        public int $follows = 0,
        public string $title = '',
    ) {}

    /** Whether the file is set to another episode than the one it is on now. */
    public function moves(): bool
    {
        return $this->fixed === '' && $this->chosen !== '' && $this->chosen !== $this->now;
    }

    /** Whether the file has a list of its own, which a file that cannot move or that moves with another has not. */
    public function hasList(): bool
    {
        return $this->fixed === '' && $this->follows === 0;
    }

    public function withChoice(string $chosen): self
    {
        return new self($this->id, $this->fileName, $this->now, $chosen, $this->fixed, $this->entryId, $this->follows, $this->title);
    }
}
