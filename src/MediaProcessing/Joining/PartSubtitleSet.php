<?php

declare(strict_types=1);

namespace App\MediaProcessing\Joining;

/**
 * The parts' subtitle files grouped by what follows each video's stem, such as `.en.srt`, or
 * the problem that keeps them from being joined.
 */
final readonly class PartSubtitleSet
{
    /**
     * @param array<string, list<string>> $pathsBySuffix One path per part, in part order.
     */
    private function __construct(
        public array                $pathsBySuffix,
        public ?PartSubtitleProblem $problem = null,
        public string               $fileName = '',
        public int                  $part = 0,
    ) {}

    /** @param array<string, list<string>> $pathsBySuffix */
    public static function of(array $pathsBySuffix): self
    {
        return new self($pathsBySuffix);
    }

    /** `$fileName` is the subtitle the problem is about, and `$part` the part that lacks it. */
    public static function problem(PartSubtitleProblem $problem, string $fileName, int $part = 0): self
    {
        return new self([], $problem, $fileName, $part);
    }

    /** @return list<string> Every subtitle file the set joins. */
    public function paths(): array
    {
        return array_merge(...array_values($this->pathsBySuffix));
    }
}
