<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

/**
 * Everything one connection's sync plan reads, loaded once.
 *
 * A catalog entry's `key` is what a link on this connection stores: the tag id for Sonarr,
 * Radarr and Lidarr, and the label name for Plex. `id` is the app's own tag id in both.
 * `linkIdsByTag` lists every link, on any connection, of each tag this connection links.
 */
final readonly class TagSyncSnapshot
{
    /**
     * @param list<array{key: string, id: string, name: string, titles: int}> $catalog
     * @param list<array{id: int, remote_key: string, remote_name: string, tag_id: int, direction: string, label: string, archived: bool}> $links
     * @param array<array-key, string> $skips lowercased remote key to `skip_kind`
     * @param array<int, list<int>> $linkIdsByTag
     */
    private function __construct(
        public array $catalog,
        public array $links,
        public array $skips,
        public array $linkIdsByTag,
        public TagNameIndex $names,
    ) {}

    /**
     * @param list<array{key: string, id: string, name: string, titles: int}> $catalog
     * @param list<array{id: int, remote_key: string, remote_name: string, tag_id: int, direction: string, label: string, archived: bool}> $links
     * @param array<array-key, string> $skips
     * @param array<int, list<int>> $linkIdsByTag
     */
    public static function of(array $catalog, array $links, array $skips, array $linkIdsByTag, TagNameIndex $names): self
    {
        return new self($catalog, $links, $skips, $linkIdsByTag, $names);
    }
}
