<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * What a {@see PathAnswerPoller} pass heard about its paths: the ones still silent, each with
 * its silence so far, the ones left unchecked because their child did not start in time, and
 * the ones that answered late.
 *
 * Every other path answered. A path left unchecked was not asked, so a caller keeps what it
 * knew about it and blames nothing on its storage.
 *
 * A path answered late when its question was opened by an earlier pass, which it outlasted,
 * and ended before this one. It counts as answered, which is what a caller waiting for a
 * silent share to come back reads. It does not say the path answers now, because a child also
 * ends when its stat fails, and a Linux CIFS client that has marked its server down fails each
 * stat only after 10.24 s, measured on Debian 13 on 2026-12-03. A caller that is about to stat
 * the path in its own process asks {@see answeredLate()} and leaves such a path for its next
 * pass, which asks again.
 */
final readonly class PathSilences
{
    /**
     * @param array<string, float> $silent Each silent path with the seconds since it was first asked.
     * @param array<string, true> $unchecked The paths whose child did not start in time.
     * @param array<string, true> $late The paths whose question an earlier pass opened and
     *        which answered since.
     */
    public function __construct(
        public array $silent = [],
        public array $unchecked = [],
        public array $late = [],
    ) {}

    public function answerOf(string $path): PathAnswer
    {
        return match (true) {
            isset($this->silent[$path]) => PathAnswer::Silent,
            isset($this->unchecked[$path]) => PathAnswer::Unchecked,
            default => PathAnswer::Answered,
        };
    }

    /** Whether `$path` answered only after an earlier pass had given up waiting for it. */
    public function answeredLate(string $path): bool
    {
        return isset($this->late[$path]);
    }

    public function allAnswered(): bool
    {
        return $this->silent === [] && $this->unchecked === [];
    }
}
