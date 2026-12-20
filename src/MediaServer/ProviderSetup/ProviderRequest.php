<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

/**
 * One request a media server made of the metadata provider, filled in while it is answered.
 *
 * A new one is made for each request and dropped after it, because a long-lived worker keeps no
 * state of one request. It holds what was asked by the app's own title id and numbers, and the
 * name the server gave for a match, and which connected Plex it came from, never the address, its
 * secret, a token, or the body.
 */
final class ProviderRequest
{
    /** Asking for the provider itself. */
    public const string KIND_PROVIDER = 'provider';

    /** A match by file name, for a movie, a show, a season, or an episode. */
    public const string KIND_MATCH_MOVIE = 'match_movie';
    public const string KIND_MATCH_SHOW = 'match_show';
    public const string KIND_MATCH_SEASON = 'match_season';
    public const string KIND_MATCH_EPISODE = 'match_episode';

    /** An item by the key the app gave it, its children, its grandchildren, its pictures, or its extras. A movie is an item of its own kind. */
    public const string KIND_ITEM = 'item';
    public const string KIND_MOVIE = 'movie';
    public const string KIND_CHILDREN = 'children';
    public const string KIND_GRANDCHILDREN = 'grandchildren';
    public const string KIND_IMAGES = 'images';
    public const string KIND_EXTRAS = 'extras';

    /** A path the provider does not have. */
    public const string KIND_OTHER = 'other';

    /** The longest name or ID that is kept. */
    private const int NAME_LENGTH = 200;

    public string $kind = self::KIND_OTHER;

    public ?int $titleId = null;

    public ?int $season = null;

    public ?int $episode = null;

    /**
     * Every episode of the file a match for an episode named, each as its season and number, of which
     * {@see $season} and {@see $episode} are the first. It is kept for a file of more than one.
     *
     * @var list<array{int, int}>
     */
    public array $fileEpisodes = [];

    /** The name the server gave for a match, or null. */
    public ?string $askedName = null;

    /**
     * The ID the server asked by, or null: the key of an item without its signature, such as
     * "episode-12-3-4", or the GUID Plex sent with a match. The list shows it where Plex gave no
     * name.
     */
    public ?string $askedId = null;

    public ProviderRequestOutcome $outcome = ProviderRequestOutcome::NotFound;

    /** How many movies, shows, seasons, or episodes were answered. */
    public int $items = 0;

    /**
     * How many fields of what was asked were left out of the answer, because TheTVDB's text needs the
     * user's own key and that key did not fetch it.
     */
    public int $leftOutOwnKey = 0;

    /**
     * How many episodes the answer was made from, which sets what the request costs against the
     * provider's rate. A page of a list counts every episode of the list, because the whole list is
     * read to make the page. It is not kept as part of the row.
     */
    public int $episodes = 0;

    /**
     * @param string $connection the key of the Plex connection whose address the request came from,
     *        or '' for any other caller, which the Recent Requests list keeps apart
     */
    public function __construct(
        public readonly string $serverId,
        public readonly string $server,
        public readonly string $connection = '',
    ) {}

    /** Keeps the name a server gave for a match, cut to a length a list shows. */
    public function named(mixed $name): void
    {
        $this->askedName = self::listed($name);
    }

    /** Keeps the ID a server asked by, cut to a length a list shows. */
    public function askedBy(mixed $id): void
    {
        $this->askedId = self::listed($id);
    }

    /** A text without its control characters and cut to a length a list shows, or null for none. */
    private static function listed(mixed $text): ?string
    {
        $text = is_string($text) ? trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text) ?? '') : '';

        return $text === '' ? null : mb_substr($text, 0, self::NAME_LENGTH);
    }

    /**
     * Sets the outcome from what was answered: answered with items, else the reason given.
     */
    public function answered(int $items, ProviderRequestOutcome $otherwise): void
    {
        $this->items = max(0, $items);
        $this->outcome = $this->items > 0 ? ProviderRequestOutcome::Answered : $otherwise;
    }
}
