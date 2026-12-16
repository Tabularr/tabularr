<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeMap;

use App\Core\Utils\RowCast;
use App\MediaManager\SonarrEpisode;
use App\MediaManager\SonarrFilePlacement;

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
     * manager manages all compare titles by this one comparison. The warning and Rename in Sonarr
     * count a file whose name numbers another episode too, see {@see ofRows()}, because Sonarr's own
     * name for it has the right number.
     *
     * @param list<string> $titles The title of each episode the file is on, in their order.
     */
    public static function namesOther(string $fileName, array $titles): bool
    {
        return EpisodeTitleAgreement::differs(EpisodeMatchRun::titleText($fileName), $titles);
    }

    /**
     * Whether the season and episode numbers in a file name, such as S01E02, give an episode Sonarr does
     * not have the file on. A name that numbers only some of the file's episodes, as S01E02-03 gives
     * only S01E02, does not, and neither does a name with no such numbers or a file no Sonarr row names.
     *
     * @param list<SonarrEpisode> $on The episodes Sonarr has the file on, {@see SonarrFilePlacement::ofFile()}.
     */
    public static function numbersOther(string $fileName, array $on): bool
    {
        return self::numbersOtherThan($fileName, array_map(static fn(SonarrEpisode $episode): string => $episode->season . ':' . $episode->number, $on));
    }

    /**
     * Whether a copy of an episode's file, {@see EpisodeCopy}, is named for another episode, by the two
     * comparisons above. It is where its name numbers an episode its item does not hold, as
     * {@see numbersOther()} reads the numbers of the episodes Sonarr has the file on, else of the
     * entries the item is on. A copy whose title agrees with the title in the name of the file the
     * episode's match rests on names the same episode, so two copies named alike are no doubt, even
     * where Sonarr gives the episode another title since. Two file titles are compared both ways, so
     * that either may be the one cut short. Otherwise the copy's title is compared with the title
     * Sonarr gives each episode, where Sonarr gives one, because Sonarr's placement is the check,
     * and else it differs from the file's title. A copy whose name gives no title, only a placeholder
     * such as "Episode 7", or a title cut short is no doubt, because it names no other episode.
     *
     * @param string $fileName The name of the file the episode's match rests on.
     * @param list<FileEpisode> $on The entries the copy's media item is on, in their order.
     */
    public static function copyNamesOther(string $copyName, string $fileName, array $on): bool
    {
        $numbers = [];
        foreach ($on as $episode) {
            if ($episode->sonarrSeason() !== null) {
                $numbers[] = $episode->sonarrSeason() . ':' . $episode->sonarrNumber();
            }
        }
        if (self::numbersOtherThan($copyName, $numbers)) {
            return true;
        }
        $copyTitle = EpisodeMatchRun::titleText($copyName);
        if (EpisodeTitleAgreement::placeholder($copyTitle)) {
            return false;
        }
        $fileTitle = EpisodeMatchRun::titleText($fileName);
        $fileTold = $fileTitle !== '' && !EpisodeTitleAgreement::placeholder($fileTitle);
        if ($fileTold && !(EpisodeTitleAgreement::differs($copyTitle, [$fileTitle]) && EpisodeTitleAgreement::differs($fileTitle, [$copyTitle]))) {
            return false;
        }
        $sonarrs = array_map(static fn(FileEpisode $episode): string => $episode->name, $on);
        if (!in_array('', $sonarrs, true)) {
            return self::namesOther($copyName, $sonarrs);
        }

        return $fileTold && EpisodeTitleAgreement::differs($copyTitle, [$fileTitle]);
    }

    /**
     * Whether a file name numbers an episode outside these, each as `<season>:<episode>`, none where
     * there are none to compare with.
     *
     * @param list<string> $episodes
     */
    private static function numbersOtherThan(string $fileName, array $episodes): bool
    {
        return $episodes !== [] && array_diff(self::numbersIn($fileName), $episodes) !== [];
    }

    /**
     * The files among `$rows` whose names disagree with Sonarr's titles, by title. Each row is one
     * episode of one live file Sonarr manages, in the order the file holds its episodes:
     * `media_title_id`, `media_file_id`, `file_path`, `filename`, and `sonarr_title`, Sonarr's title of
     * that episode. A file of several episodes is compared with Sonarr's titles of all of them. Where
     * Sonarr's rows name the file's record, the name's title is compared with the titles of the
     * episodes they are on, {@see SonarrFilePlacement::ofFile()}, rather than of the episodes the
     * file's media item is on, which a rename keeps, and a name that numbers another episode than
     * those, {@see numbersOther()}, counts whatever its title.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<int, list<SonarrEpisode>> $placed The episodes whose Sonarr rows name a file's record, by file.
     * @return array<int, list<self>>
     */
    public static function ofRows(array $rows, array $placed = []): array
    {
        $byFile = [];
        foreach ($rows as $row) {
            $byFile[RowCast::int($row['media_file_id'] ?? null)][] = $row;
        }
        $files = [];
        foreach ($byFile as $fileId => $episodes) {
            $first = $episodes[0];
            $fileName = RowCast::string($first['filename'] ?? null);
            $on = $placed[$fileId] ?? [];
            $titles = $on !== [] ? array_map(static fn(SonarrEpisode $episode): string => $episode->title, $on) : array_map(static fn(array $episode): string => RowCast::string($episode['sonarr_title'] ?? null), $episodes);
            if (!self::numbersOther($fileName, $on) && !self::namesOther($fileName, $titles)) {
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
