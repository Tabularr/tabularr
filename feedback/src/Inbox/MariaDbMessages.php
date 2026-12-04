<?php

declare(strict_types=1);

namespace FeedbackSite\Inbox;

use FeedbackSite\Store\Database;

/** Reads the rows of `messages` in MariaDB, newest first by their id. */
final readonly class MariaDbMessages implements Messages
{
    public function __construct(
        private Database $database,
    ) {}

    public function count(): int
    {
        return $this->database->number('SELECT COUNT(*) FROM messages');
    }

    public function page(int $offset, int $limit): array
    {
        return self::messages($this->database->rows(
            'SELECT id, kind, LEFT(message, ?) AS message, reply, app, received_at FROM messages ORDER BY id DESC LIMIT ? OFFSET ?',
            [self::START, $limit, $offset],
        ));
    }

    public function find(int $id): ?Message
    {
        $row = $this->database->row('SELECT id, kind, message, reply, app, received_at FROM messages WHERE id = ?', [$id]);

        return $row === null ? null : Message::fromRow($row);
    }

    public function before(int $id, ?string $since, int $limit): array
    {
        return self::messages($this->database->rows(
            'SELECT id, kind, message, reply, app, received_at FROM messages WHERE id < ? AND received_at >= ? ORDER BY id DESC LIMIT ?',
            [$id, $since ?? '1000-01-01 00:00:00', $limit],
        ));
    }

    /**
     * @param list<array<string, string|int|null>> $rows
     * @return list<Message>
     */
    private static function messages(array $rows): array
    {
        return array_values(array_filter(array_map(Message::fromRow(...), $rows)));
    }
}
