<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

/**
 * What one remote application currently says about its own tags.
 *
 * `complete` decides whether the refresher writes the satellite column. Sonarr, Radarr and
 * Lidarr answer every tag's membership in one `GET /tag/detail`, so their snapshot rewrites
 * `mediamanager_titles.tags_json` outright. Plex answers membership one label and one section
 * per request, which on 485 labels and 17 sections is about 8,200 requests. Its snapshot is
 * the catalog alone, and the `mediaserver_titles.labels_json` the Plex sync writes from each
 * title's full metadata stands for membership.
 *
 * `roles` and `rules` describe what the tags drive in the app. Plex has neither. `rules` is
 * null when the snapshot says nothing about rules, and the refresher then keeps the stored ones.
 */
final readonly class RemoteTagSnapshot
{
    /**
     * `$membership` and `$roles` are keyed by `RemoteTagIdentity::$key`. PHP folds an all-digit
     * key to an integer, which is why the key type is `array-key` and not `string`.
     *
     * @param list<RemoteTagIdentity> $catalog every tag the remote holds
     * @param array<array-key, list<string>> $membership remote tag key to the remote item ids carrying it, empty when not complete
     * @param array<array-key, array<string, list<array{id: int, name: string}>>> $roles remote tag key to settings using it, keyed by `RemoteTagRole` value
     * @param list<RemoteAutoTagRule>|null $rules every auto tagging rule, empty when the app has none, null when not read
     */
    public function __construct(
        public array $catalog,
        public array $membership,
        public bool $complete,
        public array $roles = [],
        public ?array $rules = null,
    ) {}
}
