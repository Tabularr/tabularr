<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\MediaServer\ProviderSetup\ProviderAddress;
use App\MetadataProvider\EpisodeText\EpisodeText;
use App\MetadataProvider\EpisodeText\SeasonText;
use App\MetadataProvider\EpisodeText\SeriesKey;
use App\MetadataProvider\EpisodeText\SeriesText;

/**
 * The documents Plex's metadata provider API asks for: a show's or a movie's title, original title,
 * date, summary, tagline, content rating, genres, and studio, a season's title and summary, and an
 * episode's title, date, summary, directors, writers, and TMDB's still. Each holds what Tabularr shows,
 * less what {@see \App\MetadataProvider\EpisodeText\HandOnRule} keeps out, and a field with no value
 * is left out of the document, so Plex keeps what the agent's other providers give there.
 *
 * No document holds an external id, because it would stand beside Plex's own on the same episode.
 * The one image is an episode's still, at the public address on TMDB's image host, as `thumb` and
 * as a `snapshot` in `Image`, the way Plex's own example provider gives TMDB's stills. Plex keeps a
 * still a person chose or uploaded through a refresh, which a lab Plex 1.43.3 showed on 2026-11-29.
 * A show and a season get no image, because Plex Series gives theirs. A person is given by name
 * alone, as Plex lists an episode's directors and writers itself.
 */
final readonly class PlexProviderDocuments
{
    private const string METADATA = '/library/metadata';

    /** Plex's types of a show, a season, and an episode, which the provider of TV shows answers. */
    private const array SHOW_TYPES = [2, 3, 4];

    /** Plex's type of a movie, which the provider of movies answers alone. */
    private const array MOVIE_TYPES = [1];

    /**
     * @param bool $movies Whether the documents are those of the provider of movies, which Plex knows
     *                     under an identifier of its own, see {@see ProviderAddress}.
     */
    public function __construct(private PlexProviderKey $key, private bool $movies = false) {}

    /** The identifier of the provider these documents come from, which is also the scheme of its items. */
    public function identifier(): string
    {
        return $this->key->identifier() . ($this->movies ? ProviderAddress::MOVIES_IDENTIFIER : '');
    }

    /**
     * What the provider is and where it answers. The version is the document's own, because an
     * anonymous caller does not learn which build runs.
     *
     * @return array<string, mixed>
     */
    public function provider(string $title): array
    {
        $identifier = $this->identifier();

        return ['MediaProvider' => [
            'identifier' => $identifier,
            'title'      => $title,
            'version'    => '1.1.0',
            'Types'      => array_map(static fn(int $type): array => ['type' => $type, 'Scheme' => [['scheme' => $identifier]]], $this->movies ? self::MOVIE_TYPES : self::SHOW_TYPES),
            'Feature'    => [
                ['type' => 'metadata', 'key' => self::METADATA],
                ['type' => 'match', 'key' => self::METADATA . '/matches'],
            ],
        ]];
    }

    /**
     * @param list<array<string, mixed>> $metadata
     * @return array<string, mixed>
     */
    public function container(array $metadata, int $offset = 0, ?int $total = null): array
    {
        return ['MediaContainer' => [
            'offset'     => $offset,
            'totalSize'  => $total ?? count($metadata),
            'identifier' => $this->identifier(),
            'size'       => count($metadata),
            'Metadata'   => $metadata,
        ]];
    }

    /** @return array<string, mixed> */
    public function show(SeriesText $series, bool $children): array
    {
        $show = [
            ...$this->item($series->key),
            'type' => 'show',
            ...self::titleFields($series),
        ];
        if ($children) {
            $show['Children'] = $this->children(array_map(fn(SeasonText $season): array => $this->season($series, $season, null), $series->seasons));
        }

        return self::filled($show);
    }

    /** @return array<string, mixed> */
    public function movie(SeriesText $movie): array
    {
        return self::filled([
            ...$this->item($movie->key, movie: true),
            'type' => 'movie',
            ...self::titleFields($movie),
        ]);
    }

    /**
     * The fields a show and a movie both have.
     *
     * @return array<string, mixed>
     */
    private static function titleFields(SeriesText $title): array
    {
        return [
            'title'                 => $title->title,
            'originallyAvailableAt' => $title->date,
            'year'                  => $title->year,
            'summary'               => $title->summary,
            'tagline'               => $title->tagline,
            'originalTitle'         => $title->originalTitle,
            'contentRating'         => $title->contentRating,
            'studio'                => $title->studio,
            'duration'              => $title->duration === null ? null : $title->duration * 1000,
            'Genre'                 => self::tags($title->genres),
            'Country'               => self::tags($title->countries),
            'Collection'            => self::tags($title->collection === null ? [] : [$title->collection]),
            'Role'                  => self::roles($title->credits),
            'Director'              => self::tags(self::creditNames($title->credits, 'director')),
            'Writer'                => self::tags(self::creditNames($title->credits, 'writer')),
            'Producer'              => self::tags(self::creditNames($title->credits, 'producer')),
        ];
    }

    /**
     * A title's actors as Plex's API lists them, a name each with the character as `role`, or null
     * for none. No picture of a person is given, because Plex keeps its own.
     *
     * @param list<array{name: string, role: string, character: ?string}> $credits
     * @return list<array{tag: string, role?: string}>|null
     */
    private static function roles(array $credits): ?array
    {
        $roles = [];
        foreach ($credits as $credit) {
            if ($credit['role'] === 'actor') {
                $roles[] = ['tag' => $credit['name']] + ($credit['character'] === null || $credit['character'] === '' ? [] : ['role' => $credit['character']]);
            }
        }

        return $roles === [] ? null : $roles;
    }

    /**
     * The names of a title's credits in one role, each once.
     *
     * @param list<array{name: string, role: string, character: ?string}> $credits
     * @return list<string>
     */
    private static function creditNames(array $credits, string $role): array
    {
        return array_values(array_unique(array_column(array_filter($credits, static fn(array $credit): bool => $credit['role'] === $role), 'name')));
    }

    /**
     * @param list<EpisodeText>|null $episodes null leaves them out
     * @return array<string, mixed>
     */
    public function season(SeriesText $series, SeasonText $season, ?array $episodes): array
    {
        $document = [
            ...$this->item($series->key, $season->number),
            'type'    => 'season',
            'title'   => $season->title(),
            'index'   => $season->number,
            'summary' => $season->summary,
            ...$this->parent('parent', $series->key, null, 'show', $series->title ?? ''),
        ];
        if ($episodes !== null) {
            $document['Children'] = $this->children(array_map(fn(EpisodeText $episode): array => $this->episode($series, $episode), $episodes));
        }

        return self::filled($document);
    }

    /**
     * The pictures of an item, which only an episode with a still has.
     *
     * @param list<array{type: string, url: string, alt: string}> $images
     * @return array<string, mixed>
     */
    public function images(array $images): array
    {
        return ['MediaContainer' => [
            'offset'     => 0,
            'totalSize'  => count($images),
            'identifier' => $this->identifier(),
            'size'       => count($images),
            'Image'      => $images,
        ]];
    }

    /**
     * An episode's still as Plex lists a picture, or none.
     *
     * @return list<array{type: string, url: string, alt: string}>
     */
    public static function stillOf(EpisodeText $episode): array
    {
        return $episode->still === null ? [] : [['type' => 'snapshot', 'url' => $episode->still, 'alt' => $episode->title ?? '']];
    }

    /** @return array<string, mixed> */
    public function episode(SeriesText $series, EpisodeText $episode): array
    {
        $still = self::stillOf($episode);

        return self::filled([
            ...$this->item($series->key, $episode->season, $episode->number),
            'type'                  => 'episode',
            'title'                 => $episode->title,
            'index'                 => $episode->number,
            'parentIndex'           => $episode->season,
            'originallyAvailableAt' => $episode->date,
            'year'                  => $episode->date === null ? null : (int) substr($episode->date, 0, 4),
            'summary'               => $episode->summary,
            'Director'              => self::tags($episode->directors),
            'Writer'                => self::tags($episode->writers),
            'thumb'                 => $episode->still,
            'Image'                 => $still === [] ? null : $still,
            ...$this->parent('parent', $series->key, $episode->season, 'season', $series->season($episode->season)->title()),
            ...$this->parent('grandparent', $series->key, null, 'show', $series->title ?? ''),
        ]);
    }

    /** @return array<string, string> */
    private function item(SeriesKey $series, ?int $season = null, ?int $episode = null, bool $movie = false): array
    {
        $item = PlexProviderItemKey::of($series, $this->key, $season, $episode, $movie);

        return [
            'ratingKey' => $item->text(),
            'key'       => self::METADATA . '/' . $item->text(),
            'guid'      => $this->identifier() . '://' . $item->type . '/' . $item->text(),
        ];
    }

    /** @return array<string, string> */
    private function parent(string $prefix, SeriesKey $series, ?int $season, string $type, string $title): array
    {
        $item = $this->item($series, $season);

        return [
            $prefix . 'RatingKey' => $item['ratingKey'],
            $prefix . 'Key'       => $item['key'],
            $prefix . 'Guid'      => $item['guid'],
            $prefix . 'Type'      => $type,
            $prefix . 'Title'     => $title,
        ];
    }

    /**
     * @param list<array<string, mixed>> $metadata
     * @return array<string, mixed>
     */
    private function children(array $metadata): array
    {
        return ['size' => count($metadata), 'Metadata' => $metadata];
    }

    /**
     * People or genres as Plex's API lists them, a name each, or null for none.
     *
     * @param list<string> $names
     * @return list<array{tag: string}>|null
     */
    private static function tags(array $names): ?array
    {
        return $names === [] ? null : array_map(static fn(string $name): array => ['tag' => $name], $names);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function filled(array $fields): array
    {
        return array_filter($fields, static fn(mixed $value): bool => $value !== null && $value !== '');
    }
}
