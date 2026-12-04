<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/**
 * The tag one new remote tag lands on, or why it cannot land.
 *
 * `$tagId` is null for a tag still to be created, and `$label` is then the label it gets.
 */
final readonly class TagNameResolution
{
    private function __construct(
        public ?TagSyncResolution $resolution,
        public ?int $tagId,
        public string $label,
        public ?string $linkedConnectionName,
        public bool $restoresTag,
        public bool $nameTaken,
        public ?int $takenByTagId,
        public ?TagSyncSkipReason $skipReason,
    ) {}

    public static function formerLink(int $tagId, string $label, string $connectionName, bool $restoresTag): self
    {
        return new self(TagSyncResolution::FormerLink, $tagId, $label, $connectionName, $restoresTag, false, null, null);
    }

    public static function linkedName(int $tagId, string $label, string $connectionName, bool $restoresTag): self
    {
        return new self(TagSyncResolution::LinkedName, $tagId, $label, $connectionName, $restoresTag, false, null, null);
    }

    public static function label(int $tagId, string $label, bool $restoresTag): self
    {
        return new self(TagSyncResolution::Label, $tagId, $label, null, $restoresTag, false, null, null);
    }

    public static function chosen(int $tagId, string $label, bool $restoresTag): self
    {
        return new self(TagSyncResolution::Chosen, $tagId, $label, null, $restoresTag, false, null, null);
    }

    public static function created(string $label, bool $nameTaken, ?int $takenByTagId): self
    {
        return new self(TagSyncResolution::Created, null, $label, null, false, $nameTaken, $takenByTagId, null);
    }

    /** A remote tag that cannot land: the user archived its tag, or its name is no label. */
    public static function refused(TagSyncSkipReason $reason, ?int $tagId, string $label): self
    {
        return new self(null, $tagId, $label, null, false, false, null, $reason);
    }
}
