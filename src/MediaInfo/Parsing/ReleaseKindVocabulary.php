<?php

declare(strict_types=1);

namespace App\MediaInfo\Parsing;

/**
 * The closed set of MusicBrainz release-group types that `media_title_details.release_kind` and
 * `mediainfo_music_tags.release_type` hold, spelled with the casing Lidarr reports in
 * `albumType`.
 *
 * A tag can carry a primary and secondary types joined into one string, such as
 * `album / compilation` or `album; live`, or text that names no type at all. The first part
 * that names a known type wins, because MusicBrainz and Lidarr both lead with the primary
 * type. A value with no known part becomes `Other`, so the sub-type filter never offers a
 * bucket holding one tagger's typo.
 */
final class ReleaseKindVocabulary
{
    public const string OTHER = 'Other';

    /** @var array<string, string> Lowercased MusicBrainz type to its stored spelling. */
    public const array CANONICAL = [
        'album'           => 'Album',
        'single'          => 'Single',
        'ep'              => 'EP',
        'broadcast'       => 'Broadcast',
        'compilation'     => 'Compilation',
        'soundtrack'      => 'Soundtrack',
        'spokenword'      => 'Spokenword',
        'interview'       => 'Interview',
        'audiobook'       => 'Audiobook',
        'audio drama'     => 'Audio drama',
        'live'            => 'Live',
        'remix'           => 'Remix',
        'dj-mix'          => 'DJ-mix',
        'mixtape/street'  => 'Mixtape/Street',
        'demo'            => 'Demo',
        'field recording' => 'Field recording',
        'other'           => 'Other',
    ];

    /**
     * The stored spelling of a raw release type, or null when the value is empty.
     *
     * `Single, Remixes` splits on its comma too. A comma never appears inside a type name,
     * although {@see MultiValueSplitter} keeps it for names such as `Surname, Forename`.
     */
    public static function canonical(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }

        $whole = self::CANONICAL[strtolower($raw)] ?? null;
        if ($whole !== null) {
            return $whole;
        }

        foreach (MultiValueSplitter::split($raw) as $part) {
            foreach (explode(',', $part) as $piece) {
                $known = self::CANONICAL[strtolower(trim($piece))] ?? null;
                if ($known !== null) {
                    return $known;
                }
            }
        }

        return self::OTHER;
    }
}
