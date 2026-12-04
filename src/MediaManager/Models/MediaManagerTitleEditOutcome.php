<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * What one Save of Edit Title did in the media manager.
 *
 * A rejected Save carries the field errors and nothing else, because the media manager stored
 * nothing. An accepted one lists the kept keys, the refused fields, the tags the media manager's
 * own rules added or removed, the state it answered, and the value it holds for each field the
 * form can change. `refreshSettled` is false when the media manager was still refreshing the
 * title once the wait ran out, so the state may change.
 */
final readonly class MediaManagerTitleEditOutcome
{
    /**
     * @param list<string> $kept
     * @param list<MediaManagerTitleRefusal> $refused
     * @param list<MediaManagerTitleFieldOption> $addedTags the tags the rules added, as tokens of id and label
     * @param list<MediaManagerTitleFieldOption> $removedTags the tags the rules removed
     * @param array<string, list<string>> $fieldErrors field key => messages, with '' for the whole form
     * @param array<string, bool|string> $values field key => the value the media manager holds, as the form encodes it
     */
    private function __construct(
        public string                  $connectionName,
        public array                   $kept,
        public array                   $refused,
        public array                   $addedTags,
        public array                   $removedTags,
        public ?MediaManagerTitleState $state,
        public bool                    $refreshSettled,
        public array                   $fieldErrors,
        public array                   $values,
    ) {}

    /**
     * @param list<string> $kept
     * @param list<MediaManagerTitleRefusal> $refused
     * @param list<MediaManagerTitleFieldOption> $addedTags
     * @param list<MediaManagerTitleFieldOption> $removedTags
     * @param array<string, bool|string> $values
     */
    public static function accepted(
        string                 $connectionName,
        array                  $kept,
        array                  $refused,
        array                  $addedTags,
        array                  $removedTags,
        MediaManagerTitleState $state,
        bool                   $refreshSettled = true,
        array                  $values = [],
    ): self {
        return new self($connectionName, $kept, $refused, $addedTags, $removedTags, $state, $refreshSettled, [], $values);
    }

    /** @param array<string, list<string>> $fieldErrors */
    public static function rejected(string $connectionName, array $fieldErrors): self
    {
        return new self($connectionName, [], [], [], [], null, true, $fieldErrors, []);
    }

    /** Whether the media manager stored the Save. */
    public function isAccepted(): bool
    {
        return $this->state !== null;
    }

    /** Whether the Save stored every field as sent and changed no tag. */
    public function keptEverything(): bool
    {
        return $this->isAccepted() && $this->refused === [] && $this->addedTags === [] && $this->removedTags === [];
    }
}
