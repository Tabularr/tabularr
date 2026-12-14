<?php

declare(strict_types=1);

namespace App\Library\EpisodeGuard;

use App\Core\Utils\EpisodeCode;

/** One file in the Media Server Episode Matching area of Metadata Matches. */
final readonly class ShownEpisodeRow
{
    public function __construct(
        public int $rowId,
        public int $titleId,
        public string $title,
        public ?int $year,
        public string $service,
        public string $connectionName,
        public int $connectionId,
        public string $libraryId,
        public string $remoteId,
        public ShownEpisodeKind $kind,
        public int $seasonNumber,
        public int $number,
        public string $holds,
        public string $shows,
        public ?string $showsDate,
        public string $since,
        public string $fileName = '',
    ) {}

    /**
     * Whether the name the media server shows for the file is the file's own name, with or without
     * its extension, as Emby names an episode it could not match after its file. Only a file the
     * server itself says it matched to no episode can show its file name, because a file the server
     * matched to another episode shows that episode's title, even when the title is the file's name,
     * as a file named Pilot.mkv can be shown as another episode titled Pilot.
     */
    public function showsFileName(): bool
    {
        if ($this->kind !== ShownEpisodeKind::Unmatched || $this->shows === '' || $this->fileName === '') {
            return false;
        }

        return $this->shows === $this->fileName || $this->shows === pathinfo($this->fileName, PATHINFO_FILENAME);
    }

    /** The file's number, as S02E01. */
    public function numberLabel(): string
    {
        return EpisodeCode::episode($this->seasonNumber, $this->number);
    }
}
