<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * What a {@see PathAnswerProbe} heard: every path answered, a path was silent, or the child
 * that asks did not start in time and no path was asked.
 *
 * A caller reports a silent path as not answering and a path left unchecked as not checked
 * yet, because a slow start says nothing about the storage behind the path.
 */
final readonly class PathAnswers
{
    /**
     * @param list<string> $unanswered The silent path first, then the paths not yet asked.
     * @param list<string> $unchecked Every path the child would have asked, when it did not
     *        start in time. Empty whenever `$unanswered` is not.
     */
    private function __construct(
        public array $unanswered,
        public array $unchecked,
    ) {}

    public static function answered(): self
    {
        return new self([], []);
    }

    /** @param list<string> $unanswered The silent path first, then the paths not yet asked. */
    public static function silent(array $unanswered): self
    {
        return new self($unanswered, []);
    }

    /** @param list<string> $paths The paths the child would have asked. */
    public static function notStarted(array $paths): self
    {
        return new self([], $paths);
    }

    public function allAnswered(): bool
    {
        return $this->unanswered === [] && $this->unchecked === [];
    }
}
