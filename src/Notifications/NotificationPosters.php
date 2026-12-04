<?php

declare(strict_types=1);

namespace App\Notifications;

use App\ImageCache\CoverImage;

/**
 * Finds the poster a chat message attaches for a title.
 *
 * It is a port, declared here and implemented in `App\Library\Artwork`, because the artwork
 * sources are Domain and the senders sit below them. The kernel binds it, so a message shows
 * the poster the app's pages show.
 */
interface NotificationPosters
{
    /**
     * The title's poster, or null when it has none, no source answers, or `$outOfTime`
     * answers true before one does. A title no source answers for is asked again next time,
     * so a message never stores a miss the title's pages would then show.
     *
     * @param (\Closure(): bool)|null $outOfTime Whether the round's poster budget is spent.
     */
    public function poster(int $titleId, ?\Closure $outOfTime = null): ?CoverImage;
}
