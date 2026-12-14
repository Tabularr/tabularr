<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\TitleYear;
use App\Web\Config\GeneralSearchTypeCatalog;
use App\Web\Models\GeneralSearchResult;

/**
 * Single owner of the two lines every general-search hit renders as: the bold
 * headline and the muted meta line beneath it.
 *
 * One rule shapes both: the headline names the thing that was matched, and carries only
 * that thing's own identity. A movie's identity includes its year, so
 * `The Dark Knight (2008)` is right. An episode's does not. The year on an episode row is
 * its air year, and printed in the movie idiom as `One More Time (2026)` it reads as the
 * year of a title called "One More Time". What identifies an episode among its siblings is
 * its season and episode ordinal, so that leads:
 *
 *     S03E02: One More Time            JUJUTSU KAISEN   2026
 *     Track 11: One More Time          April Wine   The Nature of the Beast   1981
 *
 * The parent title, the artist and the year are all context rather than
 * identity, so they belong on the meta line together, each a part of the line that the view
 * sets apart by a gap.
 *
 * A file's headline is its filename, and its meta line is the title it belongs to.
 *
 * The type word, "Episode" or "Track", is absent from an entry's meta line, because the
 * ordinal already says it and the row's trailing type icon carries the label for the types
 * whose meta line would otherwise be empty.
 */
final class GeneralSearchResultPresenter
{
    /** The headline, naming what this row is. */
    public static function title(GeneralSearchResult $hit): string
    {
        $entryKind = GeneralSearchTypeCatalog::entryKindOf($hit->entityType);
        if ($entryKind !== null) {
            return match ($entryKind) {
                MediaKind::Series => self::ordinalHeadline(
                    self::episodeOrdinal($hit->volumeNumber, $hit->entryNumber),
                    $hit->title,
                ),
                MediaKind::Music => self::ordinalHeadline(
                    self::trackOrdinal($hit->entryNumber),
                    $hit->title,
                ),
                MediaKind::Movie => $hit->title,
            };
        }

        return GeneralSearchTypeCatalog::titleKindOf($hit->entityType) !== null
            ? TitleYear::name($hit->title, $hit->releaseYear)
            : $hit->title;
    }

    /**
     * The parts of the muted second line, where this row sits and when it came out, or the
     * kind of the row alone when it has none.
     *
     * @return list<string>
     */
    public static function meta(GeneralSearchResult $hit): array
    {
        $entryKind = GeneralSearchTypeCatalog::entryKindOf($hit->entityType);
        if ($hit->entityType === GeneralSearchTypeCatalog::FILE) {
            $parts = match ($hit->titleKind) {
                MediaKind::Music => [$hit->artist, $hit->parentTitle, self::year($hit->releaseYear)],
                MediaKind::Movie, MediaKind::Series, null => [TitleYear::name($hit->parentTitle, $hit->releaseYear)],
            };
        } elseif ($entryKind !== null) {
            $parts = match ($entryKind) {
                MediaKind::Series => [$hit->parentTitle, self::year($hit->releaseYear)],
                MediaKind::Music => [
                    $hit->artist,
                    $hit->parentTitle,
                    self::discLabel($hit->volumeNumber),
                    self::year($hit->releaseYear),
                ],
                MediaKind::Movie => [],
            };
        } else {
            $parts = match (GeneralSearchTypeCatalog::titleKindOf($hit->entityType)) {
                MediaKind::Music => [$hit->artist],
                MediaKind::Movie, MediaKind::Series, null => [],
            };
        }

        $line = array_values(array_filter(
            $parts,
            static fn(string $part): bool => $part !== '',
        ));

        return $line === [] ? [GeneralSearchTypeCatalog::label($hit->entityType)] : $line;
    }

    /**
     * `S03E02: One More Time`, degrading to whichever half exists. An entry
     * whose name is missing keeps the ordinal as its whole headline rather than
     * borrowing its parent's title, which would render a season of episodes as
     * the same repeated show name.
     */
    private static function ordinalHeadline(string $ordinal, string $name): string
    {
        if ($ordinal === '') {
            return $name === '' ? '-' : $name;
        }

        return $name === '' ? $ordinal : $ordinal . ': ' . $name;
    }

    /**
     * Zero-padded to two digits, the convention every scene release and media
     * server uses. Season 0 is real (specials), so it is padded like any other
     * rather than suppressed.
     */
    private static function episodeOrdinal(?int $season, ?int $episode): string
    {
        if ($season === null && $episode === null) {
            return '';
        }
        if ($episode === null) {
            return EpisodeCode::season((int) $season);
        }

        return $season === null ? EpisodeCode::episodeOnly($episode) : EpisodeCode::episode($season, $episode);
    }

    private static function trackOrdinal(?int $number): string
    {
        return $number === null ? '' : 'Track ' . $number;
    }

    /**
     * Only a multi-disc release earns the disc on its meta line; on the single-disc
     * majority "Disc 1" is noise that pushes the album title out of view.
     */
    private static function discLabel(?int $disc): string
    {
        return $disc === null || $disc <= 1 ? '' : 'Disc ' . $disc;
    }

    private static function year(?int $year): string
    {
        return $year === null || $year <= 0 ? '' : (string) $year;
    }
}
