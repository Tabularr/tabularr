<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

/**
 * Whether an Auto Tagging rule's tag goes to one connection that carries tags: Sonarr, Radarr,
 * Lidarr, Plex, Jellyfin, or Emby.
 *
 * `$remoteName` is the app tag the send uses: the linked one, a catalog tag with the same name,
 * or the name a first push creates, which a media server makes when the first title carries it.
 * `$blockingRules` names a Sonarr, Radarr, or Lidarr app's own auto tagging rules that add that
 * app tag, and a send is never made while one does. A send of a tag the rule's
 * save makes, such as a starter's tag the library lacks, carries `NEW_TAG_ID` as its tag id
 * until that save gives the tag its own.
 */
final readonly class RuleTagSend
{
    /** The tag id of a tag the rule's save makes, which the rule dialog's tag picker holds as -1. */
    public const int NEW_TAG_ID = -1;

    /** @param list<string> $blockingRules */
    public function __construct(
        public int $tagId,
        public string $tagLabel,
        public int $connectionId,
        public string $connectionName,
        public string $connectionType,
        public ?int $mappingId,
        public ?string $direction,
        public bool $mappingEnabled,
        public string $remoteName,
        public bool $createsRemote,
        public array $blockingRules,
    ) {}

    /** The key a form posts for this send, the tag id and the connection id. */
    public function key(): string
    {
        return $this->tagId . ':' . $this->connectionId;
    }

    /** Whether a link sends the tag to the app today. */
    public function sends(): bool
    {
        return $this->mappingId !== null && $this->mappingEnabled && in_array($this->direction, ['bidirectional', 'outbound'], true);
    }

    /** Whether the app's own rules keep this send from being made. */
    public function blocked(): bool
    {
        return $this->blockingRules !== [];
    }
}
