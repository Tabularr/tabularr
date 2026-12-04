<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/** One certification of a block, with the country the file writes in front of it, if any. */
final readonly class NfoCertification
{
    /** Characters of a rating, above which it is a sentence and not one. */
    private const int RATING = 40;

    public function __construct(
        public string $rating,
        public ?string $country = null,
    ) {}

    /**
     * The certifications of one `mpaa` or `certification` value, such as `TV-14`, `Rated R`,
     * `Australia:MA`, `de/16`, or `US:R / US:Rated R`. Equal ones count once.
     *
     * @return list<self>
     */
    public static function listOf(string $text): array
    {
        $found = [];
        // A slash inside one certification is its own, as in `de/16`.
        $parts = preg_split('~ / |\s*/\s*(?=[A-Za-z][A-Za-z .]{1,39}:)~', $text);
        foreach ($parts === false ? [] : $parts as $part) {
            $certification = self::one(trim($part));
            if ($certification !== null) {
                $found[$certification->country . ':' . $certification->rating] = $certification;
            }
        }

        return array_slice(array_values($found), 0, NfoLimits::LIST_ENTRIES);
    }

    private static function one(string $text): ?self
    {
        $country = null;
        $prefixed = '~^(?:(?!Rated:)([A-Za-z][A-Za-z .]{1,39}):|([a-z]{2})/)(.+)$~sD';
        if (preg_match($prefixed, $text, $match, PREG_UNMATCHED_AS_NULL) === 1) {
            $country = trim((string) ($match[1] ?? $match[2]));
            $text = trim((string) $match[3]);
        }
        $rating = preg_replace('/^Rated(?::\s*|\s+)(\S+)(?:\s.*)?$/si', '$1', $text) ?? $text;

        return $rating === '' || mb_strlen($rating) > self::RATING ? null : new self($rating, $country);
    }
}
