<?php

declare(strict_types=1);

namespace Site\Markdown;

/**
 * A page's body as HTML, with its contents column and what the page check needs.
 */
final readonly class RenderedPage
{
    /**
     * @param list<array{level: int, id: string, text: string}> $toc The `##` and `###` headings.
     * @param list<string> $ids Every heading id on the page.
     * @param list<array{file: string, anchor: string}> $anchors Every anchor a link points at.
     * @param list<string> $problems
     * @param list<string> $taskKeys The keys of the tasks whose blocks the page places.
     * @param list<string> $folds The labels of the page's folds, as plain text.
     */
    public function __construct(
        public string $bodyHtml,
        public array $toc,
        public array $ids,
        public array $anchors,
        public array $problems,
        public int $words,
        public array $taskKeys = [],
        public array $folds = [],
    ) {}

    /**
     * Reading time at 200 words a minute, at least one minute.
     */
    public function minutesToRead(): int
    {
        return self::minutesFor($this->words);
    }

    /**
     * The reading time of a number of words.
     */
    public static function minutesFor(int $words): int
    {
        return max(1, (int) ceil($words / 200));
    }
}
