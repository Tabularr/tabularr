<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

use App\Core\Utils\CountFormatter;

/** What the metadata provider answered a media server's request with, or why it answered nothing. */
enum ProviderRequestOutcome: string
{
    case Answered = 'answered';

    /** The series is known, and no text of what was asked is known for sure. */
    case NotSure = 'not_sure';

    /** Nothing was answered, and the text a provider has is held back until its connection has a key of the person's own. */
    case OwnKeyNeeded = 'own_key_needed';

    /** The provider gives no pictures or extras, so it always answers these with nothing. */
    case NothingToAdd = 'nothing_to_add';

    /** No file, series, or item of the app's is what was asked. */
    case NotFound = 'not_found';

    /** The server asked more often than the provider answers. */
    case RateLimited = 'rate_limited';

    /** The request or the answer was larger than the provider takes or sends. */
    case TooLarge = 'too_large';

    /** The name in the Outcome filter. */
    public function label(): string
    {
        return match ($this) {
            self::Answered     => 'Answered',
            self::NotSure      => 'Not Sure',
            self::OwnKeyNeeded => 'Needs Your Own Key',
            self::NothingToAdd => 'Nothing to Add',
            self::NotFound     => 'Not Found',
            self::RateLimited  => 'Too Many Requests',
            self::TooLarge     => 'Too Large',
        };
    }

    /** Whether the request was refused before it was read, so what it asked for is not known. */
    public function refused(): bool
    {
        return $this === self::RateLimited || $this === self::TooLarge;
    }

    /**
     * Why a request got no text, as the clause after "because" in the Last Asked row. It gives the
     * reasons {@see sentence()} gives in Recent Requests, and is empty for an answered request.
     */
    public function reason(): string
    {
        return match ($this) {
            self::Answered     => '',
            self::NotSure      => 'Tabularr has no text of what Plex asked that it is sure of',
            self::OwnKeyNeeded => "TVDB's text needs a key of your own in the TVDB connection",
            self::NothingToAdd => 'Tabularr gives Plex no pictures or extras',
            self::NotFound     => 'Tabularr does not know the file or item Plex asked about',
            self::RateLimited  => 'Plex asked faster than Tabularr answers',
            self::TooLarge     => 'the request or the answer was too large',
        };
    }

    /** The sentence in the list, which says what was answered or why nothing was. */
    public function sentence(int $items): string
    {
        return match ($this) {
            self::Answered     => 'Answered with ' . CountFormatter::withNoun($items, 'item', 'items') . '.',
            self::NotSure      => 'Nothing was answered, because Tabularr has no text of it that it is sure of.',
            self::OwnKeyNeeded => "Nothing was answered, because TVDB's text needs a key of your own in the TVDB connection.",
            self::NothingToAdd => 'Nothing was answered, because Tabularr gives Plex no pictures or extras.',
            self::NotFound     => 'Nothing was answered, because Tabularr does not know this file or item.',
            self::RateLimited  => 'Refused, because Plex asked faster than Tabularr answers. Plex does not ask again until it refreshes the item.',
            self::TooLarge     => 'Refused, because the request or the answer was too large.',
        };
    }
}
