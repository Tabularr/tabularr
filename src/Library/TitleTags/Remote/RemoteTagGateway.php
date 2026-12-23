<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;

/**
 * One remote application's tag surface, as an outbound mapping needs it.
 *
 * Implementations live in the domain that owns the remote: `App\Connections\Servarr\Tags` and
 * `App\Connections\Plex\Tags`. Each is an adapter boundary and catches its own transport exceptions, so
 * nothing below returns anything but a `Result`.
 */
interface RemoteTagGateway extends ConnectionPort
{
    /** Whether only the library sync reads which titles carry each remote tag. */
    public function membershipComesFromLibrarySync(): bool;

    /**
     * Resolves a mapping's remote key to the identity a write needs, creating the tag
     * remotely when the key names a label that does not exist there yet.
     *
     * @return Result<RemoteTagIdentity>
     */
    public function ensureRemoteTag(RemoteTagConnection $target, string $remoteKey, string $remoteLabel): Result;

    /**
     * Adds or removes one tag on the given items.
     *
     * A failure means the request could not be attempted at all. A remote that accepted
     * part of the chunk answers with a successful `Result` whose outcome carries both
     * the titles that landed and the refusal, so the drain clears those rows and leaves
     * the rest for a later attempt.
     *
     * @param list<RemoteTagItem> $items
     * @return Result<RemoteTagApplyOutcome>
     */
    public function apply(
        RemoteTagConnection $target,
        RemoteTagIdentity $tag,
        array $items,
        RemoteTagOperation $operation,
    ): Result;

    /**
     * Whether the answer to a write tells what each item holds now, as Sonarr's, Radarr's, and
     * Lidarr's editor and Jellyfin's and Emby's read after the write do. A connection whose write
     * answers no state, as Plex's does, is read back with {@see readBack()}.
     */
    public function confirmsWrites(): bool;

    /**
     * Which of the items hold the tag now, keyed by each item's remote id. An item the answer
     * does not list is left out, because it is unread rather than untagged.
     *
     * @param list<RemoteTagItem> $items
     * @return Result<array<array-key, bool>>
     */
    public function readBack(RemoteTagConnection $target, RemoteTagIdentity $tag, array $items): Result;

    /**
     * Reads which of the items hold each of the tags now, in as few requests as the remote allows:
     * Plex reads its label catalog once for all the tags, and Jellyfin and Emby read each item once
     * for all the tags.
     *
     * Each answer goes to `$onAnswer` as it is read and is not kept, because the answers for every
     * item of a large library and every tag together do not fit in memory. An answer is keyed by
     * each tag's key and then by each item's remote id: one tag of every item from Plex, and every
     * tag of some items from Jellyfin and Emby. An item no answer lists for a tag is unread for that
     * tag rather than untagged. A failure `$onAnswer` returns ends the read and is its result.
     *
     * @param list<RemoteTagIdentity> $tags
     * @param list<RemoteTagItem> $items
     * @param callable(array<array-key, array<array-key, bool>>): Result<mixed> $onAnswer
     * @return Result<null>
     */
    public function readBackTags(RemoteTagConnection $target, array $tags, array $items, callable $onAnswer): Result;

    /**
     * The remote's whole tag catalog, and every tag's membership when the remote answers it
     * in the same request.
     *
     * A remote that answers membership only per tag returns the catalog alone, and the
     * satellite column its own metadata sync writes stands for membership.
     *
     * @return Result<RemoteTagSnapshot>
     */
    public function readSnapshot(RemoteTagConnection $target): Result;
}
