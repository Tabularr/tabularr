<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeText;

/** What Tabularr hands on of one episode, under the number its file has, and where its still is. */
final readonly class EpisodeText
{
    /**
     * @param list<string> $directors The people who directed it, in the provider's order.
     * @param list<string> $writers The people who wrote it, in the provider's order.
     * @param string|null $still The public address of the episode's still on its provider's image host, or null for none.
     * @param list<LeftOut> $leftOut The fields Tabularr shows and does not hand on.
     */
    public function __construct(
        public int $season,
        public int $number,
        public ?string $title,
        public ?string $date,
        public ?string $summary,
        public array $directors = [],
        public array $writers = [],
        public ?string $still = null,
        public array $leftOut = [],
    ) {}

    /** Whether anything of the episode is handed on. */
    public function hasText(): bool
    {
        return $this->title !== null || $this->date !== null || $this->summary !== null || $this->directors !== [] || $this->writers !== [] || $this->still !== null;
    }
}
