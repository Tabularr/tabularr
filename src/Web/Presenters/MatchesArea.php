<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\AppDestination;

/**
 * The areas of Metadata Matches, in the order the overview suggests working through them. Each area
 * has an address of its own under the overview's, a name the Matches list and the overview's card
 * share, and one sentence that says what it is for.
 *
 * The overview is no area: it leads the Matches list and has the page's own address. Compare
 * Providers is an area for people who add data to TMDB or TheTVDB, so nothing in it waits for the
 * person, and the overview never suggests it.
 */
enum MatchesArea: string
{
    case Titles = 'titles';
    case Episodes = 'episodes';
    case Servers = 'servers';
    case Compare = 'compare';

    /** The area's name, in the Matches list, its card on the overview, and its heading. */
    public function label(): string
    {
        return match ($this) {
            self::Titles   => 'Title Matching',
            self::Episodes => 'Episode Matching',
            self::Servers  => 'Media Server Matching',
            self::Compare  => 'Compare Providers',
        };
    }

    /**
     * The area's short name, which leads the name of one of its views anywhere outside the Matches
     * list, such as "Title: Missing TVDB", as {@see MatchesViewName::qualified()} writes it.
     */
    public function shortName(): string
    {
        return match ($this) {
            self::Titles   => 'Title',
            self::Episodes => 'Episode',
            self::Servers  => 'Media Server',
            self::Compare  => 'Compare',
        };
    }

    /** The sentence under the area's heading, which says what the area is for, with the area's name marked. */
    public function purposeHtml(): string
    {
        return OptionName::html($this->label()) . match ($this) {
            self::Titles   => ' finds the title on TMDB and TVDB that each folder holds.',
            self::Episodes => ' checks which episode order of TMDB or TVDB has the files of each series at the same episode number.',
            self::Servers  => ' lists the files that Plex, Jellyfin, or Emby shows as the wrong episode.',
            self::Compare  => ' lists where TMDB and TVDB disagree.',
        };
    }

    /** The question the area's card on the overview asks. */
    public function question(): string
    {
        return match ($this) {
            self::Titles   => 'Which title on TMDB or TVDB is each folder?',
            self::Episodes => 'Which episode is each file?',
            self::Servers  => 'Does Plex, Jellyfin, or Emby show the episode each file holds?',
            self::Compare  => 'Where do TMDB and TVDB disagree?',
        };
    }

    /** The area's own address, such as `/metadata-matches/titles`. */
    public function path(): string
    {
        return AppLink::url(AppDestination::ReviewMatches) . '/' . $this->value;
    }

    /**
     * The area's name as a link to its address, for a sentence that names the area as a place, such
     * as "waits under Episode Matching", so a person reaches the area from the sentence. A link reads
     * as a place to go, where a name in bold would read as a button to look for.
     */
    public function linkHtml(): string
    {
        return '<a class="reference-link" href="' . ViewEscape::escape($this->path()) . '">' . ViewEscape::escape($this->label()) . '</a>';
    }

    /**
     * A sentence as HTML, with each area it names after "under" or "in", such as "under Title
     * Matching", drawn as a link to that area by {@see self::linkHtml()}. The rest of the sentence
     * is escaped text. Only a name after "under" or "in" is linked, and not one followed by
     * "section", because Title Matching is also the name of a section of Settings → Metadata.
     */
    public static function sentenceHtml(string $text): string
    {
        $names = implode('|', array_map(static fn(self $area): string => preg_quote(ViewEscape::escape($area->label()), '/'), self::cases()));

        return (string) preg_replace_callback(
            '/\b(under|in) (' . $names . ')\b(?! section)/u',
            static fn(array $hit): string => $hit[1] . ' ' . (array_find(self::cases(), static fn(self $area): bool => ViewEscape::escape($area->label()) === $hit[2])?->linkHtml() ?? $hit[2]),
            ViewEscape::escape($text),
        );
    }

    /** The area that lists a view of {@see ReviewMatchesQuery}. */
    public static function ofView(string $view): self
    {
        return match ($view) {
            ReviewMatchesQuery::ORDERS => self::Episodes,
            ReviewMatchesQuery::WRONG, ReviewMatchesQuery::WRONG_WAITING => self::Servers,
            ReviewMatchesQuery::COMPARE_TITLES, ReviewMatchesQuery::COMPARE_RECORDS, ReviewMatchesQuery::COMPARE_SEASONS => self::Compare,
            default => self::Titles,
        };
    }
}
