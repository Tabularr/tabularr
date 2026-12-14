<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Core\Utils\EpisodeCode;
use App\Library\EpisodeGuard\ShownEpisodeKind;

/** One episode of a chosen file, as the last sync of a media server read it. */
final readonly class LockTarget
{
    /**
     * @param string $path The chosen file.
     * @param ShownEpisodeKind|null $wrong How the server shows the file wrong, null where it may be right.
     * @param bool $anotherWork Whether the server matched the whole series to another work.
     */
    public function __construct(
        public int $connectionId,
        public string $connectionKey,
        public string $path,
        public string $remoteId,
        public string $guid,
        public string $title,
        public int $season,
        public int $number,
        public ?ShownEpisodeKind $wrong,
        public bool $anotherWork,
    ) {}

    /** @return array{text: string, title: string} its number, and the title the server shows */
    public function shown(): array
    {
        return ['text' => EpisodeCode::episode($this->season, $this->number), 'title' => $this->title];
    }
}
