<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Core\Models\Result;

/**
 * Renders an event's `data` from its subject, with the public API's resource shapes.
 *
 * It is a port, declared here and implemented in `App\Web\Api\V1\Notifications`, because the
 * resource classes are Delivery and the raise sites sit below them. The kernel binds it, so no
 * resource shape gets a second producer.
 */
interface NotificationPayloads
{
    /**
     * The event's `data` with every path in the dialect's view. A failure is a subject the
     * readers could not find or read, and the flush skips the event for that dialect.
     *
     * @return Result<array<string, mixed>>
     */
    public function render(NotificationEvent $event, NotificationPathDialect $dialect): Result;

    /**
     * The one title every file belongs to, read in one query, or null when the files belong
     * to several titles or one belongs to none.
     *
     * @param list<int> $fileIds
     * @return Result<int|null>
     */
    public function titleOf(array $fileIds): Result;
}
