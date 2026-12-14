<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

use App\Core\Utils\RowCast;

/**
 * A file Sonarr manages whose file name gives another episode title than Sonarr's title of the
 * episode Sonarr has it on, by {@see EpisodeTitleAgreement}, or numbers another episode than the one
 * Sonarr has it on, as a release's own name does where Sonarr imported the file onto another
 * episode. Sonarr's placement is the check, so the name is out of date, and Rename in Sonarr gives
 * the file the name Sonarr gives its episode.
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
     * The files among `$rows` whose names disagree with Sonarr's titles, by title. Each row is one
     * episode of one live file Sonarr manages, in the order the file holds its episodes:
     * `media_title_id`, `entry_id`, the episode its file name numbers, `media_file_id`, `file_path`,
     * `filename`, `sonarr_title`, Sonarr's title of that episode, and `record`, the connection and the
     * id of the file's Sonarr record. A file of several episodes is compared with Sonarr's titles of all
     * of them. A file whose record `$records` names on episodes none of which its name numbers is one
     * too, whatever its title.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, list<int>> $records The episodes whose Sonarr rows name each record, by
     *                                          `<connection id>:<record id>`.
     * @return array<int, list<self>>
     */
    public static function ofRows(array $rows, array $records = []): array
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
            $placed = $records[RowCast::string($first['record'] ?? null)] ?? [];
            $elsewhere = $placed !== [] && array_intersect($placed, array_map(static fn(array $episode): int => RowCast::int($episode['entry_id'] ?? null), $episodes)) === [];
            if (!$elsewhere && !EpisodeTitleAgreement::differs(EpisodeMatchRun::titleText($fileName), $titles)) {
                continue;
            }
            $titleId = RowCast::int($first['media_title_id'] ?? null);
            $files[$titleId][] = new self($titleId, $fileId, RowCast::string($first['file_path'] ?? null), $fileName);
        }

        return $files;
    }
}
