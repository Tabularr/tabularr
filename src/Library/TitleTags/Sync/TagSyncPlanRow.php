<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/**
 * One row of a sync plan: a remote tag the connection has not linked, or one of its links.
 *
 * An Import or Review row carries the tag it lands on, a Skip row its reason, a Rename row the
 * link and its old name, and a RemoteDeleted row the link and what happens to its tag. The
 * preview shows these rows and the apply writes them, so the two agree by construction.
 */
final readonly class TagSyncPlanRow
{
    private function __construct(
        public TagSyncRowKind $kind,
        public string $remoteKey,
        public string $remoteName,
        public int $titles,
        public ?TagNameResolution $resolution = null,
        public ?string $color = null,
        public ?string $icon = null,
        public ?int $groupId = null,
        public ?string $groupName = null,
        public ?string $groupError = null,
        public ?TagSyncSkipReason $skipReason = null,
        public ?int $filterNumber = null,
        public ?TagFilter $filter = null,
        public ?int $mappingId = null,
        public ?int $tagId = null,
        public ?string $tagLabel = null,
        public ?string $previousName = null,
        public ?TagRemoteDeleteOutcome $deleteOutcome = null,
        public bool $followGroupColor = false,
        public bool $followGroupIcon = false,
        public bool $showInMediaPanel = true,
    ) {}

    /** A new remote tag that imports now, or waits for review, landing where `$resolution` says. */
    public static function landing(
        TagSyncRowKind $kind,
        string $remoteKey,
        string $remoteName,
        int $titles,
        TagNameResolution $resolution,
        ?string $color,
        ?string $icon,
        ?int $groupId,
        ?string $groupName,
        ?string $groupError,
        bool $followGroupColor = false,
        bool $followGroupIcon = false,
        bool $showInMediaPanel = true,
    ): self {
        return new self(
            kind: $kind,
            remoteKey: $remoteKey,
            remoteName: $remoteName,
            titles: $titles,
            resolution: $resolution,
            color: $color,
            icon: $icon,
            groupId: $groupId,
            groupName: $groupName,
            groupError: $groupError,
            followGroupColor: $followGroupColor,
            followGroupIcon: $followGroupIcon,
            showInMediaPanel: $showInMediaPanel,
            tagId: $resolution->tagId,
            tagLabel: $resolution->label,
        );
    }

    /**
     * A new remote tag left out. `$filterNumber` counts from 1 and names the filter for the
     * filter reasons, and `$tagId` names the archived tag for {@see TagSyncSkipReason::ArchivedHere}.
     */
    public static function skip(
        string $remoteKey,
        string $remoteName,
        int $titles,
        TagSyncSkipReason $reason,
        ?int $filterNumber = null,
        ?TagFilter $filter = null,
        ?int $tagId = null,
        ?string $tagLabel = null,
    ): self {
        return new self(
            kind: TagSyncRowKind::Skip,
            remoteKey: $remoteKey,
            remoteName: $remoteName,
            titles: $titles,
            skipReason: $reason,
            filterNumber: $filterNumber,
            filter: $filter,
            tagId: $tagId,
            tagLabel: $tagLabel,
        );
    }

    /** A link whose remote tag the app renamed. */
    public static function rename(
        int $mappingId,
        string $remoteKey,
        string $remoteName,
        int $titles,
        string $previousName,
        int $tagId,
        string $tagLabel,
    ): self {
        return new self(
            kind: TagSyncRowKind::Rename,
            remoteKey: $remoteKey,
            remoteName: $remoteName,
            titles: $titles,
            mappingId: $mappingId,
            tagId: $tagId,
            tagLabel: $tagLabel,
            previousName: $previousName,
        );
    }

    /** A link whose remote tag the app deleted. */
    public static function remoteDeleted(
        int $mappingId,
        string $remoteKey,
        string $remoteName,
        int $tagId,
        string $tagLabel,
        TagRemoteDeleteOutcome $outcome,
    ): self {
        return new self(
            kind: TagSyncRowKind::RemoteDeleted,
            remoteKey: $remoteKey,
            remoteName: $remoteName,
            titles: 0,
            mappingId: $mappingId,
            tagId: $tagId,
            tagLabel: $tagLabel,
            deleteOutcome: $outcome,
        );
    }

    /**
     * The row as plain values, which a preview renders and a test compares with what an
     * apply wrote.
     *
     * @return array<string, scalar|null>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'remote_key' => $this->remoteKey,
            'remote_name' => $this->remoteName,
            'titles' => $this->titles,
            'resolution' => $this->resolution?->resolution?->value,
            'tag_id' => $this->tagId,
            'tag_label' => $this->tagLabel,
            'linked_connection_name' => $this->resolution?->linkedConnectionName,
            'restores_tag' => $this->resolution?->restoresTag,
            'name_taken' => $this->resolution?->nameTaken,
            'taken_by_tag_id' => $this->resolution?->takenByTagId,
            'color' => $this->color,
            'icon' => $this->icon,
            'group_id' => $this->groupId,
            'group_name' => $this->groupName,
            'group_error' => $this->groupError,
            'show_in_media_panel' => $this->showInMediaPanel,
            'skip_reason' => $this->skipReason?->value,
            'filter_number' => $this->filterNumber,
            'mapping_id' => $this->mappingId,
            'previous_name' => $this->previousName,
            'delete_outcome' => $this->deleteOutcome?->value,
        ];
    }
}
