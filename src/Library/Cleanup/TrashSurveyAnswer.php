<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

/**
 * What {@see TrashSurvey} learned about one trash root before its patience ran out.
 *
 * `state` is one of the {@see TrashRootJudgment} states, or {@see SILENT} when the root gave no
 * answer. `present` holds an answer for each path the child reached, so a path missing from it
 * is one the root stopped answering for. `volumes` holds the volume of each present copy's
 * folder when the question asked for it, and `outcomes` holds what a delete did to each path.
 *
 * A copy whose volume was never recorded is never concluded gone. Its folder may be on a disk
 * that took another's place, so a copy that answers as missing is not reachable rather than
 * missing, and Forget clears it. Under a root that answers from another volume, a copy is judged
 * by itself: one that answers as a file is there, and one that does not is not reachable.
 */
final readonly class TrashSurveyAnswer
{
    /** The root gave no answer within the patience, its child did not start, or its share's server gave none. */
    public const string SILENT = 'silent';

    /** The copy was deleted. */
    public const string DELETED = 'deleted';

    /** The copy was not there. */
    public const string MISSING = 'missing';

    /** The copy is a symbolic link, or not a regular file, and stays. */
    public const string REFUSED = 'refused';

    /** The copy's real path leaves its root, and it stays. */
    public const string OUTSIDE = 'outside';

    /** The copy was there and could not be deleted. */
    public const string FAILED = 'failed';

    /** Every outcome a delete line may carry. */
    public const array OUTCOMES = [self::DELETED, self::MISSING, self::REFUSED, self::OUTSIDE, self::FAILED];

    /**
     * @param array<string, bool> $present Whether each asked path is a file, by the caller's key.
     * @param bool $volumeRecorded Whether the copies were asked with the volume they were trashed on.
     * @param array<string, string|null> $volumes The volume of each present copy's folder, by key.
     * @param array<string, string> $outcomes What a delete did to each path, one of {@see OUTCOMES}.
     */
    public function __construct(
        public string $state,
        public array $present = [],
        public bool $volumeRecorded = true,
        public array $volumes = [],
        public array $outcomes = [],
    ) {}

    /** Whether the root is there, so its copies can be listed and deleted. */
    public function isPresent(): bool
    {
        return $this->state === TrashRootJudgment::PRESENT;
    }

    /** Whether the root is gone for good, so its copies are missing and nothing brings them back. */
    public function isGone(): bool
    {
        return $this->state === TrashRootJudgment::GONE;
    }

    /** Whether the root did not answer, or is missing and may come back. */
    public function isUnreachable(): bool
    {
        return $this->state === self::SILENT || $this->state === TrashRootJudgment::OFFLINE;
    }

    /** Whether the root gave no answer within the patience, so nothing at all is known about it. */
    public function isSilent(): bool
    {
        return $this->state === self::SILENT;
    }

    /** Whether the root answers from another volume than its copies were trashed on. */
    public function isElsewhere(): bool
    {
        return $this->state === TrashRootJudgment::ELSEWHERE;
    }

    /**
     * Whether the copy at `$key` answered as a file, false when it answered as missing, and
     * null when the root stopped answering before it was reached.
     */
    public function copyPresent(string $key): ?bool
    {
        return $this->present[$key] ?? null;
    }

    /**
     * Whether the copy at `$key` cannot be judged now: its root is not reachable, the root
     * stopped answering before the copy, the copy is missing and its volume was never
     * recorded, or the copy is not a file under a root that answers from another volume.
     */
    public function copyUnreachable(string $key): bool
    {
        if ($this->isUnreachable()) {
            return true;
        }
        if ($this->isElsewhere()) {
            return $this->copyPresent($key) !== true;
        }
        if (!$this->isPresent()) {
            return false;
        }
        $present = $this->copyPresent($key);

        return $present === null || (!$present && !$this->volumeRecorded);
    }

    /** What the delete did to the copy at `$key`, or null when the child had not reached it. */
    public function outcome(string $key): ?string
    {
        return $this->outcomes[$key] ?? null;
    }
}
