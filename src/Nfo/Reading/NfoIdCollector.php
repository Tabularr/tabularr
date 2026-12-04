<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

use App\MetadataProvider\Models\TvdbId;

/**
 * Gathers the ids of one block. Two ids of one kind that differ drop that kind, because nothing
 * in the file says which is right.
 */
final class NfoIdCollector
{
    /** The element names that hold an id. */
    public const array TAGS = ['uniqueid', 'id', 'imdbid', 'imdb_id', 'tmdbid', 'tvdbid', 'tvmazeid'];

    /** How tools write a kind, as a `uniqueid` type or as an element's name. */
    private const string KIND = '/^(?:the)?(imdb|tmdb|moviedb|tvdb|tvmaze)(?:_?id)?$/D';

    /** Each address an id is read from: its kind, the root it speaks of, and its form. */
    private const array ADDRESSES = [
        ['imdb', null, '~^https?://(?:www\.|m\.)?imdb\.com/(?:[a-z]{2}/)?title/(tt\d{5,10})(?:[/?#]|$)~iD'],
        ['tmdb', NfoRoot::Movie, '~^https?://(?:www\.)?themoviedb\.org/movie/(\d{1,10})(?:[-/?#]|$)~iD'],
        ['tmdb', NfoRoot::Show, '~^https?://(?:www\.)?themoviedb\.org/tv/(\d{1,10})(?:[-/?#]|$)~iD'],
        ['tvdb', NfoRoot::Show, '~^https?://(?:www\.)?thetvdb\.com/(?:index\.php)?\?tab=series&id=(\d{1,10})(?:[&#]|$)~iD'],
        ['tvdb', NfoRoot::Show, '~^https?://(?:www\.)?thetvdb\.com/(?:index\.php)?\?id=(\d{1,10})&tab=series(?:[&#]|$)~iD'],
        ['tvdb', NfoRoot::Show, '~^https?://(?:www\.)?thetvdb\.com/dereferrer/series/(\d{1,10})(?:[/?#]|$)~iD'],
    ];

    /** @var array<string, string|int|null> kind => value, null once two differ */
    private array $values = [];

    /** Takes an id element. One that names no kind counts only when its id is written as IMDb's. */
    public function addElement(NfoElement $element): void
    {
        $name = $element->name === 'uniqueid' ? strtolower(trim($element->attributes['type'] ?? '')) : $element->name;
        $value = trim($element->text);
        $bare = $name === '' || $name === 'id';

        if ($bare && self::imdb($value) !== null) {
            $this->add('imdb', $value);
        } elseif (preg_match(self::KIND, $name, $match) === 1) {
            $this->add($match[1] === 'moviedb' ? 'tmdb' : $match[1], $value);
        }
    }

    /**
     * Takes the id of an address of IMDb, TMDB, or TheTVDB. An address that speaks of the other
     * root gives none, because a movie and a show may have the same number.
     */
    public function addAddress(string $address, NfoRoot $root): void
    {
        foreach (self::ADDRESSES as [$kind, $speaksOf, $pattern]) {
            if (($speaksOf === null || $speaksOf === $root) && preg_match($pattern, $address, $match) === 1) {
                $this->add($kind, $match[1]);
            }
        }
    }

    /** The root an address speaks of, or null when it speaks of none or of either. */
    public static function rootOfAddress(string $address): ?NfoRoot
    {
        foreach (self::ADDRESSES as [, $speaksOf, $pattern]) {
            if ($speaksOf !== null && preg_match($pattern, $address) === 1) {
                return $speaksOf;
            }
        }

        return null;
    }

    public function ids(): NfoIds
    {
        $imdb = $this->values['imdb'] ?? null;

        return new NfoIds(
            is_string($imdb) ? $imdb : null,
            $this->numberOf('tmdb'),
            $this->numberOf('tvdb'),
            $this->numberOf('tvmaze'),
        );
    }

    private function numberOf(string $kind): ?int
    {
        $value = $this->values[$kind] ?? null;

        return is_int($value) ? $value : null;
    }

    private function add(string $kind, string $raw): void
    {
        $value = match ($kind) {
            'imdb'  => self::imdb($raw),
            // A Sonarr that serves another source's data writes stand-ins TheTVDB never issued.
            'tvdb'  => self::number($raw) === null ? null : TvdbId::of(self::number($raw)),
            default => self::number($raw),
        };
        if ($value === null) {
            return;
        }
        $differs = array_key_exists($kind, $this->values) && $this->values[$kind] !== $value;
        $this->values[$kind] = $differs ? null : $value;
    }

    /** IMDb's id in its own spelling, which has at least seven digits. */
    private static function imdb(string $raw): ?string
    {
        return preg_match('/^tt(\d{5,10})$/iD', $raw, $match) === 1 && (int) $match[1] > 0 ? sprintf('tt%07d', (int) $match[1]) : null;
    }

    private static function number(string $raw): ?int
    {
        return preg_match('/^\d{1,10}$/D', $raw) === 1 && (int) $raw > 0 ? (int) $raw : null;
    }
}
