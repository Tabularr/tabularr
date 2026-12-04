<?php

declare(strict_types=1);

namespace FeedbackSite\Inbox;

/**
 * The kept messages as the Inbox reads them, newest first.
 *
 * A store that does not answer throws `DatabaseFailure`, which the Inbox shows as a page that says so.
 */
interface Messages
{
    /** How many characters of each message a page of the list holds. */
    public const int START = 400;

    public function count(): int;

    /**
     * A page of the list, newest first, each message cut to its first `START` characters.
     *
     * @return list<Message>
     */
    public function page(int $offset, int $limit): array;

    public function find(int $id): ?Message;

    /**
     * Whole messages older than an id, newest first, that arrived at the time given or later.
     *
     * @param string|null $since UTC as `Y-m-d H:i:s`, or null for every message.
     * @return list<Message>
     */
    public function before(int $id, ?string $since, int $limit): array;
}
