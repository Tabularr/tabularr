<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

use App\Core\Utils\LanguageMatcher;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;

/** Resolves original-language tokens while keeping missing tags outside language lists. */
final class TrackRemovalLanguages
{
    public const string NO_ORIGINAL_LANGUAGE = 'The title has no original language';

    public function __construct(private readonly LanguageMatcher $matcher, private readonly TrackLanguageNormalizer $normalizer) {}

    public static function isUntagged(string $language): bool
    {
        return in_array(strtolower(trim($language)), ['', 'und', 'null'], true);
    }

    /** @param list<string> $list */
    public function matches(string $language, array $list, string $original): bool
    {
        if (self::isUntagged($language)) {
            return false;
        }
        $resolved = [];
        foreach ($list as $value) {
            if (strcasecmp($value, 'original') === 0) {
                $code = $this->normalizer->normalize($original);
                $value = $code === null ? null : $this->normalizer->wholeLanguageOf($code);
            }
            if ($value !== null) {
                array_push($resolved, $value, ...$this->writtenFormsOf($value));
            }
        }
        return $resolved !== [] && $this->matcher->matches($language, $resolved);
    }

    /**
     * The written forms a list's language holds, so Norwegian names Bokmål and Nynorsk. A tag with
     * a region names itself alone.
     *
     * @return list<string>
     */
    private function writtenFormsOf(string $value): array
    {
        $code = str_contains($value, '-') || str_contains($value, '_') ? null : $this->normalizer->normalize($value);

        return $code === null ? [] : $this->normalizer->writtenFormsOf($code);
    }

    /**
     * Whether the keep list names `original` for a title with no original language. The
     * task cannot tell which track is the original then, so it keeps every track.
     *
     * @param list<string> $keep
     */
    public function keepNeedsMissingOriginal(array $keep, string $original): bool
    {
        return array_any($keep, static fn(string $value): bool => strcasecmp($value, 'original') === 0)
            && $this->normalizer->normalize($original) === null;
    }

    /**
     * Why a keep list keeps a track's language, in the words a note gives, or null when the list
     * does not keep it. A language the list names itself is "in" the list, and one it keeps only
     * through `original` is the title's original language.
     *
     * @param list<string> $keep
     */
    public function keptBy(string $language, string $name, array $keep, string $original, string $label): ?string
    {
        if (!$this->matches($language, $keep, $original)) {
            return null;
        }
        $named = array_values(array_filter($keep, static fn(string $value): bool => strcasecmp($value, 'original') !== 0));

        return 'its language, ' . $name . ', is '
            . ($this->matches($language, $named, $original) ? 'in ' . $label : 'the title\'s original language, which ' . $label . ' names');
    }

    /** @param list<string> $keep
     * @param list<string> $remove
     */
    public function notice(array $keep, array $remove, string $original): ?string
    {
        $usesOriginal = array_any([...$keep, ...$remove], static fn(string $value): bool => strcasecmp($value, 'original') === 0);
        return $usesOriginal && $this->normalizer->normalize($original) === null ? self::NO_ORIGINAL_LANGUAGE : null;
    }
}
