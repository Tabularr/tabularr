<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

use App\Core\Utils\RowCast;

/**
 * A file Sonarr manages whose file name gives another episode title than Sonarr's title of the
 * episode Sonarr has it on, by {@see EpisodeTitleAgreement}. Sonarr's placement is the check, so
 * the name is out of date, and Rename in Sonarr gives the file the name Sonarr gives its episode.
 */
final readonly class FileNamedOtherwise
{
    public function __construct(
        public int $titleId,
        public int $fileId,
        public string $path,
        public string $fileName,
    ) {}

    /**
     * Whether a file name gives another episode title than the titles of the episodes the file is on.
     * The card's warning, Rename in Sonarr, Reorder Files, and the card's notice for a series no media
     * manager manages all count a file by this one comparison.
     *
     * @param list<string> $titles The title of each episode the file is on, in their order.
     */
    public static function namesOther(string $fileName, array $titles): bool
    {
        return EpisodeTitleAgreement::differs(EpisodeMatchRun::titleText($fileName), $titles);
    }

    /**
     * The files among `$rows` whose names disagree with Sonarr's titles, by title. Each row is one
     * episode of one live file Sonarr manages, in the order the file holds its episodes:
     * `media_title_id`, `media_file_id`, `file_path`, `filename`, and `sonarr_title`, Sonarr's title of
     * that episode. A file of several episodes is compared with Sonarr's titles of all of them.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, list<self>>
     */
    public static function ofRows(array $rows): array
    {
        $byFile = [];
        foreach ($rows as $row) {
            $byFile[RowCast::int($row['media_file_id'] ?? null)][] = $row;
        }
        $files = [];
        foreach ($byFile as $fileId => $episodes) {
            $first = $episodes[0];
            $fileName = RowCast::string($first['filename'] ?? null);
            $titles = array_map(static fn(array $episode): string => RowCast::string($episode['sonarr_title'] ?? null), $episodes);
            if (!self::namesOther($fileName, $titles)) {
                continue;
            }
            $titleId = RowCast::int($first['media_title_id'] ?? null);
            $files[$titleId][] = new self($titleId, $fileId, RowCast::string($first['file_path'] ?? null), $fileName);
        }

        return $files;
    }
}
