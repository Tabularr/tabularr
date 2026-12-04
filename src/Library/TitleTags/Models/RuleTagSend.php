<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

/**
 * Whether an Auto Tagging rule's tag goes to one Sonarr, Radarr, or Lidarr connection.
 *
 * `$remoteName` is the app tag the send uses: the linked one, a catalog tag with the same name,
 * or the name a first push creates. `$blockingRules` names the app's own auto tagging rules
 * that add that app tag, and a send is never made while one does.
 */
final readonly class RuleTagSend
{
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
