<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;

/**
 * One line of a card on the Metadata Matches overview: a count, and the rest of the sentence it
 * starts, in the form for one and the form for more, so "1 series has" and "2 series have" both
 * read right.
 */
final readonly class MatchesCount
{
    public function __construct(
        public int $count,
        public string $one,
        public string $many,
        public MatchesTone $tone = MatchesTone::Quiet,
    ) {}

    /** The rest of the sentence after the count. */
    public function text(): string
    {
        return CountFormatter::noun($this->count, $this->one, $this->many);
    }

    /** The whole sentence, for a test or a screen reader. */
    public function sentence(): string
    {
        return CountFormatter::format($this->count) . ' ' . $this->text();
    }

    /** Whether the line waits for the person and holds something. */
    public function waits(): bool
    {
        return $this->count > 0 && $this->tone->waits();
    }
}
