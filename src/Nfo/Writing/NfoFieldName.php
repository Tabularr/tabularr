<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

use App\Nfo\Reading\NfoElement;

/** Names the fields of an NFO block, and says them to a person. */
final class NfoFieldName
{
    /** The tags of which each kind is a field of its own, with the attribute that names the kind. */
    private const array KINDS = ['uniqueid' => 'type', 'namedseason' => 'number', 'seasonplot' => 'number', 'rating' => 'name'];

    private const array LABELS = [
        'title'          => 'Title',
        'originaltitle'  => 'Original Title',
        'sorttitle'      => 'Sort Title',
        'showtitle'      => 'Series',
        'plot'           => 'Plot',
        'outline'        => 'Outline',
        'tagline'        => 'Tagline',
        'year'           => 'Year',
        'premiered'      => 'Premiered',
        'aired'          => 'Aired',
        'releasedate'    => 'Release Date',
        'enddate'        => 'End Date',
        'status'         => 'Status',
        'mpaa'           => 'Content Rating',
        'certification'  => 'Certification',
        'runtime'        => 'Runtime',
        'studio'         => 'Studio',
        'genre'          => 'Genres',
        'tag'            => 'Tags',
        'country'        => 'Countries',
        'set'            => 'Collection',
        'season'         => 'Season',
        'episode'        => 'Episode',
        'director'       => 'Directors',
        'credits'        => 'Writers',
        'writer'         => 'Writers',
        'producer'       => 'Producers',
        'actor'          => 'Actors',
        'thumb'          => 'Images',
        'fanart'         => 'Backgrounds',
        'trailer'        => 'Trailer',
        'fileinfo'       => 'File Details',
        'id'             => 'ID',
        'rating'         => 'Rating',
        'userrating'     => 'User Rating',
        'watched'        => 'Watched',
        'playcount'      => 'Play Count',
        'dateadded'      => 'Date Added',
        'uniqueid:tvdb'  => 'TVDB ID',
        'uniqueid:tmdb'  => 'TMDB ID',
        'uniqueid:imdb'  => 'IMDb ID',
        'uniqueid:tvmaze' => 'TVmaze ID',
        'rating:imdb'    => 'IMDb Rating',
        'rating:themoviedb' => 'TMDB Rating',
        'rating:metacritic' => 'Metacritic Rating',
        'rating:tomatometerallcritics' => 'Rotten Tomatoes Critics',
        'rating:tomatometerallaudience' => 'Rotten Tomatoes Audience',
        'albumArtistCredits' => 'Artists',
        'albumartist'    => 'Album Artists',
        'artist'         => 'Artists',
        'review'         => 'Review',
        'type'           => 'Album Type',
        'releasetype'    => 'Release Type',
        'label'          => 'Label',
        'style'          => 'Styles',
        'musicbrainzalbumid' => 'MusicBrainz Release ID',
        'musicbrainzreleasegroupid' => 'MusicBrainz Release Group ID',
        'musicbrainzartistid' => 'MusicBrainz Artist ID',
        'musicbrainzalbumartistid' => 'MusicBrainz Album Artist ID',
    ];

    /** The field a tag belongs to. */
    public static function of(NfoElement $element): string
    {
        $attribute = self::KINDS[$element->name] ?? null;
        $kind = $attribute === null ? '' : trim($element->attributes[$attribute] ?? '');

        return $kind === '' ? $element->name : $element->name . ':' . strtolower($kind);
    }

    /** The field's name as a person reads it. A tag the app does not know keeps its own. */
    public static function label(string $name): string
    {
        if (preg_match('/^(namedseason|seasonplot):(\d+)$/', $name, $match) === 1) {
            $season = $match[2] === '0' ? 'Specials' : 'Season ' . $match[2];

            return $season . ($match[1] === 'namedseason' ? ' Name' : ' Plot');
        }

        return self::LABELS[$name] ?? $name;
    }
}
