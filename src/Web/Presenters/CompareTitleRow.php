<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Core\Utils\TitleYear;

/**
 * One row of Missing Titles in Compare Providers: a title one site has and the other lacks, its
 * id on the site that has it, what Tabularr knows about why the other site lacks it, and the
 * buttons that search the lacking site for its name and open the lacking site's page for adding it.
 * The row of Title Matching for the lacking site, `$match`, gives the card its poster, its folder,
 * Search Match, and the comparison, so the title looks as it does under Title Matching.
 *
 * A search that found nothing is a strong hint but no proof that the site lacks the title, so the
 * row says what Tabularr knows rather than that the title is missing, and a title whose id on the
 * lacking site a media manager names says so, because the site may list it under another name.
 * When the lacking site answered that it holds nothing under that id, the site deleted the record
 * or merged it into another title's, so the row says so and offers no Add, because adding the
 * title again would make a second record of it. A row whose id a media manager in use names opens
 * the title in that manager, `$managerUrl`, where the row may tell the person to remove the title
 * and add it again under the new id. While more than one connection of that manager's kind is on,
 * `$managerConnection` names the one the link opens, so the person knows which of them it is.
 */
final readonly class CompareTitleRow
{
    public function __construct(
        public int $titleId,
        public ?MediaKind $kind,
        public string $title,
        public ?int $year,
        public string $hasId,
        public string $hasUrl,
        public string $knows,
        public string $searchUrl,
        public string $addUrl,
        public bool $namedGone = false,
        public ?ReviewMatchRow $match = null,
        public string $managerUrl = '',
        public string $managerName = '',
        public string $goneHtml = '',
        public string $managerConnection = '',
    ) {}

    /**
     * The warning of a row whose ID the lacking site no longer holds, as one paragraph: the
     * sentence that says so, then what to do about it after a space, so the advice wraps under the
     * sentence's text in the warning's color. It is '' when the ID is not gone.
     */
    public function goneMessageHtml(): string
    {
        return $this->goneHtml === '' ? '' : $this->goneHtml . ' ' . ViewEscape::escape($this->knows);
    }

    /**
     * The gist of a gone ID in a few words, which leads the row's warning: the ID the media manager
     * names, that the site no longer holds it, and the two things the site did with the record,
     * deleted or merged, set apart. It is '' unless the ID is gone and no mark of the person's
     * stands before it, and {@see self::knows()} then holds what to do about it.
     */
    public static function goneHtml(string $lacks, bool $markedNotOn, string $namedBy, string $namedId, bool $namedGone): string
    {
        if ($markedNotOn || $namedId === '' || !$namedGone) {
            return '';
        }

        return ViewEscape::escape($namedBy . ' names ' . $lacks . ' ' . $namedId . ' for this title, but that ID no longer exists, so ' . $lacks . ' ')
            . '<b>deleted</b> the record or <b>merged</b> it into another title' . ViewEscape::escape("'s record.");
    }

    /**
     * What Tabularr knows of why the site lacks the title: a person's mark first, then the id a
     * media manager names, which the site may have deleted or merged into another title's record,
     * then the search that found nothing.
     *
     * A media manager lists a series under its TVDB id and a movie under its TMDB id, as Sonarr and
     * Radarr do, and cannot change the id of a title it holds. A gone id of that kind leaves the
     * person a title to remove and add again in the manager, while any other id is one the manager
     * reads from its own metadata source and names anew once that source does.
     */
    public static function knows(string $lacks, bool $markedNotOn, string $namedBy, string $namedId, bool $namedGone = false, ?MediaKind $kind = null): string
    {
        $noun = $kind === MediaKind::Movie ? 'movie' : 'series';
        $key = $kind === MediaKind::Movie ? 'TMDB' : 'TVDB';
        $inManager = $key === $lacks
            ? $namedBy . ' lists the ' . $noun . ' under that ID and cannot change it, so remove the ' . $noun . ' in ' . $namedBy
                . ' without deleting its files, and add it again under the new ID.'
            : $namedBy . ' lists the ' . $noun . ' under its ' . $key . ' ID and reads ' . $lacks . ' ' . $namedId . ' from its own metadata source, so it names the new ID'
                . ' once that source does, and nothing is left to do in ' . $namedBy . '.';

        return match (true) {
            $markedNotOn    => 'You marked it as not on ' . $lacks . '.',
            $namedId !== '' && $namedGone => 'Search ' . $lacks . ' for the title it was merged into rather than adding this title again. '
                . $inManager . ' Search Match below changes only Tabularr\'s match.',
            $namedId !== '' => $namedBy . ' names ' . $lacks . ' ' . $namedId . ', so ' . $lacks . ' may list it under another name.',
            default         => 'A search of ' . $lacks . ' found nothing.',
        };
    }

    /** The title with its year, as every row of Metadata Matches names it. */
    public function name(): string
    {
        return TitleYear::name($this->title, $this->year);
    }

    /** The kind in the Kind column: Movie or Series. */
    public function kindLabel(): string
    {
        return $this->kind === MediaKind::Movie ? 'Movie' : 'Series';
    }
}
