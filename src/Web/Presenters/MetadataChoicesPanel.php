<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Core\Utils\ListWords;
use App\Library\Merge\MergeExplanation;

/** What the detail panel says about a title's metadata choices, for a title that has any or whose library path has a first source. */
final readonly class MetadataChoicesPanel
{
    /** The word for each field {@see MergeExplanation::missing()} names. */
    private const array FIELD_WORDS = [
        'title' => 'title', 'summary_id' => 'summary', 'tagline' => 'tagline', 'genres_json' => 'genres', 'release_date' => 'release date',
        'duration' => 'runtime', 'studio' => 'studio', 'certification' => 'certification', 'status' => 'status',
        'countries_json' => 'countries', 'collection' => 'collection',
    ];

    /**
     * @param string $chosen What was chosen, such as "First Source: TMDB, Language: Spanish (Mexico)".
     * @param string $first The first source's name, the title's own or its library path's, or '' where neither chose one.
     * @param string $source The first source, as a {@see \App\Config\Model\MetadataSource} value.
     * @param bool $holds Whether the first source holds anything of the title.
     * @param bool $provider Whether it is a metadata provider.
     * @param string $next The source whose values show while the first holds nothing, or ''.
     * @param string $missing What the first source leaves empty and who gives it, or ''.
     */
    public function __construct(
        public int $titleId,
        public string $chosen,
        public string $first,
        public string $source,
        public bool $holds,
        public bool $provider,
        public string $next,
        public string $missing,
    ) {}

    /** Why a first source that holds nothing shows nothing. */
    public function emptyText(): string
    {
        return $this->first . ' is this title\'s first source and ' . ($this->provider ? 'has no match for it' : 'does not hold it')
            . ($this->next === '' ? '.' : ', so ' . $this->next . "'s values show.");
    }

    /** What the first source leaves empty, for its own block. */
    public function firstText(): string
    {
        return $this->first . ' is this title\'s first source.' . ($this->missing === '' ? '' : ' It has ' . $this->missing . '.');
    }

    /** "no tagline or studio, so those come from Sonarr, and no collection, so that comes from TMDB". */
    public static function missingText(MergeExplanation $explained, ?MediaKind $kind): string
    {
        $parts = [];
        foreach ($explained->missing() as $source => $fields) {
            $words = array_map(static fn(string $field): string => self::FIELD_WORDS[$field] ?? $field, $fields);
            $parts[] = 'no ' . ListWords::joined($words, 'or') . ', so ' . (count($words) === 1 ? 'that comes' : 'those come') . ' from ' . MetadataSourceName::of($source, $kind);
        }

        return implode(', and ', $parts);
    }
}
