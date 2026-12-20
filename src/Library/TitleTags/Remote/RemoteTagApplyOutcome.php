<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

/**
 * What one push request achieved, and what the remote kept.
 *
 * A remote can accept some of a chunk and refuse the rest, so the outcome carries the
 * titles that landed alongside the refusal. `reported` holds the post-write tags of each item
 * the remote answered for, and `revertedTitleIds` names the accepted titles where the remote
 * undid the change before answering. A remote that answers no state reports none, and the
 * request's state stands for it. `heldElsewhere` names each copy the gateway did not send,
 * with the sentence that says which folder the remote holds its item at. `unanswered` says that
 * the remote gave no answer to any request that failed, so the error names no refusal of its own.
 */
final readonly class RemoteTagApplyOutcome
{
    /**
     * @param list<int> $acceptedTitleIds
     * @param list<RemoteTagItemState> $reported
     * @param list<int> $revertedTitleIds a subset of `acceptedTitleIds`
     * @param array<int, string> $heldElsewhere media_title_id to the reason it was not sent
     */
    public function __construct(
        public array $acceptedTitleIds,
        public ?string $error = null,
        public array $reported = [],
        public array $revertedTitleIds = [],
        public array $heldElsewhere = [],
        public bool $unanswered = false,
    ) {}

    /** @param list<int> $titleIds */
    public static function allAccepted(array $titleIds): self
    {
        return new self($titleIds);
    }

    /** The same outcome, whose failed requests all met no answer. */
    public function withoutAnswer(): self
    {
        return clone($this, ['unanswered' => true]);
    }

    /**
     * The accepted titles that kept the requested state.
     *
     * @return list<int>
     */
    public function keptTitleIds(): array
    {
        return array_values(array_diff($this->acceptedTitleIds, $this->revertedTitleIds));
    }
}
