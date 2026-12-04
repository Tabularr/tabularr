<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * Everything {@see PathReachability} worked out about a path this process could not open:
 * the sentence for the reader, and the path that would work instead when there is one.
 *
 * The two travel together because they are decided together. Whether a drive letter can be
 * rewritten into a share is the same question as whether the message should point at the
 * share or say the app has to be run differently, and splitting them across two calls is
 * how the button and the sentence end up disagreeing.
 *
 * Both fields are `''` when there is nothing to add, so a caller can concatenate the
 * message unconditionally and test the suggestion with a single `!== ''`.
 */
final class ReachabilityVerdict
{
    /**
     * @param string $message Why the path is out of reach, or `''` when there is nothing
     *        to say beyond "it is not there".
     * @param string $suggestion A path that would work instead, which is the share a drive
     *        letter stands for and is already confirmed openable from here, or `''` when no
     *        such fix exists. It is offered in the Windows spelling the user recognizes,
     *        and the save pipeline normalizes it as it would a typed one.
     */
    public function __construct(
        public readonly string $message = '',
        public readonly string $suggestion = '',
    ) {}

    /** Whether there is a concrete path to offer the user in place of the one they typed. */
    public function hasSuggestion(): bool
    {
        return $this->suggestion !== '';
    }
}
