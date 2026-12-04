<?php

declare(strict_types=1);

namespace Site\Search;

/**
 * What a visitor typed, cut to the limits search reads: 100 characters and 8 words.
 */
final readonly class SearchQuery
{
    public const int MAX_CHARACTERS = 100;

    public const int MAX_WORDS = 8;

    /**
     * @param string $text The query as the box shows it, at most `MAX_CHARACTERS` long.
     * @param list<string> $words The folded words every result must match, at most `MAX_WORDS`.
     */
    private function __construct(
        public string $text,
        public array $words,
    ) {}

    public static function parse(string $raw): self
    {
        $text = mb_substr(trim(mb_scrub($raw, 'UTF-8')), 0, self::MAX_CHARACTERS);

        return new self($text, array_slice(array_values(array_unique(Words::split($text))), 0, self::MAX_WORDS));
    }

    public function isEmpty(): bool
    {
        return $this->words === [];
    }
}
