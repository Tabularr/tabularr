<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Library\TitleTags\Sync\TagSyncMode;

/** One connection's app card and nav item: its mode, its last run, its catalog, its links and its review list. */
final readonly class TagConnectionSummary
{
    /**
     * @param int|null $reviewCount the remote tags waiting in To review, or null when the
     *        connection is not on Review or its review list failed to load
     * @param int|null $catalogLinkCount the links whose tag the connection's catalog holds, or
     *        null to take every link as one
     */
    public function __construct(
        public int $connectionId,
        public string $name,
        public string $type,
        public TagSyncMode $mode,
        public ?string $lastRunAt,
        public ?string $lastError,
        public int $catalogCount,
        public int $linkCount,
        public ?int $reviewCount,
        public ?string $reviewError,
        public ?int $catalogLinkCount = null,
    ) {}

    /**
     * How many of the app's own tags are linked. A link whose tag number the app no longer has,
     * or whose tag its first push has not made yet, keeps syncing but is not one of them.
     */
    public function linkedInCatalog(): int
    {
        return $this->catalogLinkCount ?? $this->linkCount;
    }

    /**
     * The SQL test that the link `$alias` names a tag its connection's catalog holds: a Sonarr,
     * Radarr, or Lidarr tag by its number, and a media server label by its name without case.
     */
    public static function inCatalogSql(string $alias): string
    {
        return "(EXISTS (SELECT 1 FROM mediamanager_tags ct
                          WHERE ct.connection_id = {$alias}.connection_id AND ct.remote_tag_id = {$alias}.remote_key)
                 OR EXISTS (SELECT 1 FROM mediaserver_labels cl
                             WHERE cl.connection_id = {$alias}.connection_id
                               AND UNICODE_LOWER(cl.name) = UNICODE_LOWER({$alias}.remote_key)))";
    }

    /** The connection app's noun for a tag at the given count. */
    public function tagNoun(int $count = 1): string
    {
        return ConnectionTypeCatalog::tagNoun($this->type, $count);
    }

    /** The state of this connection, as {@see stateOf()} reads it. */
    public function state(): string
    {
        return self::stateOf($this->mode, $this->lastError, $this->linkCount);
    }

    /**
     * `automatic`, `review` or `off`, or `error` while the last sync failed. An Off connection
     * syncs only its linked tags, so without a link its error says nothing.
     */
    public static function stateOf(TagSyncMode $mode, ?string $lastError, int $linkCount): string
    {
        $syncs = $mode !== TagSyncMode::Off || $linkCount > 0;

        return $syncs && $lastError !== null && $lastError !== '' ? 'error' : $mode->value;
    }
}
