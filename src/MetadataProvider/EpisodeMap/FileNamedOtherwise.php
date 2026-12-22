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
     * Whether a file of a series no media manager manages is named for another episode than the one
     * Tabularr has it on: its name gives neither `$orderTitle`, the episode's title in the order
     * Tabularr numbers the series by, nor `$tabularrTitle`, the title Tabularr gives the episode, which
     * Rename from Template writes and which another provider may give when it ranks first. The card's
     * notice and Reorder Files read this one comparison, so they never disagree. An empty
     * `$tabularrTitle` leaves the order's title alone to compare.
     */
    public static function namedForAnother(string $fileName, string $orderTitle, string $tabularrTitle): bool
    {
        return self::namesOther($fileName, [$orderTitle])
            && (!self::tellsTitle($tabularrTitle) || self::namesOther($fileName, [$tabularrTitle]));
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
     * Whether a copy of an episode's file, {@see EpisodeCopy}, is named for another episode, by the rule
     * the episode's own file is judged by: its name numbers another episode than the one Sonarr has its
     * episode at, {@see numbersOther()}, or gives another title than the episode's, {@see namesOther()}.
     * The episode's title is Sonarr's, and where Sonarr gives none or only a placeholder, such as "TBA",
     * the provider's title of the episode in the order Tabularr numbers the series by, as the card's
     * notice for a series no media manager manages compares a file, or the other provider's title where
     * that order gives the episode none. A copy whose title agrees with the
     * title in the episode's own file name names what that file names, so two copies named alike are
     * no doubt, even where Sonarr has renamed the episode since, and the two file titles are compared
     * both ways, so that either may be the one cut short. A copy whose name gives no title, or only a
     * placeholder such as "Episode 7", names no other episode, so it is no doubt either.
     *
     * @param string $fileName The name of the episode's own file, the one its match rests on.
     * @param FileEpisode $episode The episode the copy's media item holds.
     * @param string $providerTitle The provider's title of the episode, {@see EpisodeMapRepository::filesAndCopies()}, '' for none.
     */
    public static function copyNamesOther(string $copyName, string $fileName, FileEpisode $episode, string $providerTitle = ''): bool
    {
        if ($episode->sonarrSeason() !== null && self::numbersOtherThan($copyName, [$episode->sonarrSeason() . ':' . $episode->sonarrNumber()])) {
            return true;
        }
        $copyTitle = EpisodeMatchRun::titleText($copyName);
        if (!self::tellsTitle($copyTitle)) {
            return false;
        }
        $fileTitle = EpisodeMatchRun::titleText($fileName);
        if (self::tellsTitle($fileTitle) && !(EpisodeTitleAgreement::differs($copyTitle, [$fileTitle]) && EpisodeTitleAgreement::differs($fileTitle, [$copyTitle]))) {
            return false;
        }

        return self::namesOther($copyName, [self::tellsTitle($episode->name) ? $episode->name : $providerTitle]);
    }

    /** Whether a title says something of an episode: it is not empty and no placeholder such as "TBA" or "Episode 5". */
    public static function tellsTitle(string $title): bool
    {
        return trim($title) !== '' && !EpisodeTitleAgreement::placeholder($title);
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
