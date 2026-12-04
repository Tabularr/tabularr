<?php

declare(strict_types=1);

namespace App\Library\Identity;

/**
 * The parts a video stacks with, as the folder and the library both show them, or the problem
 * that keeps them from being joined.
 */
final readonly class JoinableStack
{
    /**
     * @param int $part The part the video itself is, 0 with a problem.
     * @param array<int, string> $paths The path of each part by its number, from 1.
     * @param string $joinedStem The stem the joined file takes.
     * @param string $detail The file name or the part number a problem is about.
     */
    private function __construct(
        public ?JoinableStackProblem $problem,
        public int                   $part = 0,
        public array                 $paths = [],
        public string                $joinedStem = '',
        public string                $detail = '',
    ) {}

    public static function problem(JoinableStackProblem $problem, string $detail = ''): self
    {
        return new self($problem, detail: $detail);
    }

    /** @param array<int, string> $paths */
    public static function of(int $part, array $paths, string $joinedStem): self
    {
        return new self(null, $part, $paths, $joinedStem);
    }
}
