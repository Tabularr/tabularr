<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

use App\Core\Utils\RowCast;

/**
 * A file whose own name names another episode than the one Sonarr has it under, which Rename in
 * Sonarr may give Sonarr's name. It is one no person decided yet, one a person decided holds
 * Sonarr's episode, or one a person decided holds another episode, whose `$chosen` names that
 * episode: Rename in Sonarr renames such a file only once Sonarr has it under that episode, which
 * the new name Sonarr gives it tells, because a person moves it there in Sonarr's Manage Episodes.
 */
final readonly class FileNamedOtherwise
{
    /**
     * @param string $chosen The name of the episode a person decided the file holds, where that is
     *                       not Sonarr's episode, or '' for a file no person decided or one a person
     *                       decided holds Sonarr's episode.
     */
    public function __construct(
        public int $titleId,
        public int $fileId,
        public string $path,
        public string $fileName,
        public string $chosen = '',
    ) {}

    /**
     * The files among `$rows` that Rename in Sonarr covers, by title. Each row is one match of one
     * live file: `media_title_id`, `media_file_id`, `file_path`, `filename`, `state`, `proofs_json`,
     * `chosen_name`, the name of the match's first episode, and `sonarr_title`, Sonarr's name of the
     * episode at the file's number. A person's answer decides a file before a match that waits, and
     * a file whose name agrees with Sonarr's, or a person decided holds no episode, is none of them.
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
        foreach ($byFile as $fileId => $matches) {
            $first = $matches[0];
            $fileName = RowCast::string($first['filename'] ?? null);
            $sonarrs = RowCast::string($first['sonarr_title'] ?? null);
            if ($sonarrs === '' || !EpisodeMatchRun::namedUnlike($fileName, $sonarrs)) {
                continue;
            }
            $person = array_find($matches, static fn(array $match): bool => RowCast::string($match['state'] ?? null) === EpisodeMatchState::Person->value);
            if ($person === null && !array_any($matches, self::waits(...))) {
                continue;
            }
            $chosen = $person === null ? '' : RowCast::string($person['chosen_name'] ?? null);
            if ($person !== null && $chosen === '') {
                continue;
            }
            $titleId = RowCast::int($first['media_title_id'] ?? null);
            $files[$titleId][] = new self(
                $titleId,
                $fileId,
                RowCast::string($first['file_path'] ?? null),
                $fileName,
                $chosen === '' || EpisodeMatchRun::sameEpisodeName($chosen, $sonarrs) ? '' : $chosen,
            );
        }

        return $files;
    }

    /**
     * Whether a match waits for a person because the file's name and Sonarr's name name different episodes.
     *
     * @param array<string, mixed> $match
     */
    private static function waits(array $match): bool
    {
        return RowCast::string($match['state'] ?? null) === EpisodeMatchState::Review->value
            && str_contains(RowCast::string($match['proofs_json'] ?? null), '"' . EpisodeProof::SonarrDiffers->label() . '"');
    }
}
