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
     * `media_title_id`, `media_file_id`, `file_path`, `filename`, `sonarr_title`, Sonarr's title of
     * that episode, and `record`, the connection and the id of the file's Sonarr record. A file of
     * several episodes is compared with Sonarr's titles of all of them. Where Sonarr's rows name the
     * file's record, the episodes they are on are the ones Sonarr has the file on, so the name's title
     * is compared with their titles rather than the titles of the episodes the file's media item sits
     * on, which a rename keeps, and a name whose season and episode numbers, such as S01E02, give none
     * of those episodes is named for another episode whatever its title. A name with no such numbers
     * is judged by its title alone.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, array<string, string>> $records Sonarr's title of each episode whose row
     *                                                       names a record, by `<season>:<episode>`,
     *                                                       by `<connection id>:<record id>`.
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
            $placed = $records[RowCast::string($first['record'] ?? null)] ?? [];
            $titles = $placed !== [] ? array_values($placed) : array_map(static fn(array $episode): string => RowCast::string($episode['sonarr_title'] ?? null), $episodes);
            $named = self::numbersIn($fileName);
            $elsewhere = $placed !== [] && $named !== [] && array_intersect(array_map(strval(...), array_keys($placed)), $named) === [];
            if (!$elsewhere && !self::namesOther($fileName, $titles)) {
                continue;
            }
            $titleId = RowCast::int($first['media_title_id'] ?? null);
            $files[$titleId][] = new self($titleId, $fileId, RowCast::string($first['file_path'] ?? null), $fileName);
        }

        return $files;
    }

    /**
     * The episodes the season and episode numbers in a file name give, as `<season>:<episode>`, such as
     * `1:2` and `1:3` of S01E02E03 or S01E02-E03, [] where the name holds none.
     *
     * @return list<string>
     */
    private static function numbersIn(string $fileName): array
    {
        if (preg_match('/\bS(\d{1,4})((?:[ ._-]?E\d{1,4})+)/i', $fileName, $found) !== 1) {
            return [];
        }
        preg_match_all('/E(\d{1,4})/i', $found[2], $episodes);

        return array_map(static fn(string $episode): string => (int) $found[1] . ':' . (int) $episode, $episodes[1]);
    }
}
