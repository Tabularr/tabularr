<?php

declare(strict_types=1);

namespace Tests\Unit\Feedback;

use Closure;
use FeedbackSite\Form\Kind;
use FeedbackSite\Form\Refusal;
use FeedbackSite\Form\Submission;
use FeedbackSite\Host\FeedbackConfig;
use FeedbackSite\Inbox\MariaDbMessages;
use FeedbackSite\Inbox\Message;
use FeedbackSite\Inbox\Messages;
use FeedbackSite\Store\Database;
use FeedbackSite\Store\MessageStore;

/**
 * Keeps each message in a list in place of a database, refuses while told to, and reads the list as the
 * Inbox does. A message's id is its place in the list, from 1.
 */
final class KeptMessages implements MessageStore, Messages
{
    /** @var list<array{kind: string, message: string, reply: string, app: string, form: string, time: int}> */
    public array $kept = [];

    /** What every message is answered with while it is set. */
    public ?Refusal $refuses = null;

    public int $asked = 0;

    /** What happens while a message is written. */
    public ?Closure $during = null;

    /** Whether reading fails as a database that does not answer does, from the read of this number on. */
    public ?int $failsFromRead = null;

    /** How often the Inbox read the list. */
    public int $reads = 0;

    public function keep(Submission $sent, string $form, int $now): ?Refusal
    {
        $this->asked++;
        if ($this->during !== null) {
            ($this->during)();
        }
        if ($this->refuses !== null) {
            return $this->refuses;
        }
        $this->kept[] = ['kind' => $sent->kind->value, 'message' => $sent->message, 'reply' => $sent->reply, 'app' => $sent->app, 'form' => $form, 'time' => $now];

        return null;
    }

    /**
     * The newest message.
     *
     * @return array{kind: string, message: string, reply: string, app: string, form: string, time: int}
     */
    public function newest(): array
    {
        return $this->kept[count($this->kept) - 1];
    }

    /** Adds a message as the form keeps it, and answers its id. */
    public function add(string $message, int $time, string $kind = 'idea', string $reply = '', string $app = ''): int
    {
        $this->kept[] = ['kind' => $kind, 'message' => $message, 'reply' => $reply, 'app' => $app, 'form' => bin2hex(random_bytes(12)), 'time' => $time];

        return count($this->kept);
    }

    public function count(): int
    {
        $this->read();

        return count($this->kept);
    }

    public function page(int $offset, int $limit): array
    {
        $this->read();

        return array_map(
            static fn(Message $message): Message => new Message($message->id, $message->kind, mb_substr($message->message, 0, self::START, 'UTF-8'), $message->reply, $message->app, $message->receivedAt),
            array_slice($this->all(), $offset, $limit),
        );
    }

    public function find(int $id): ?Message
    {
        $this->read();

        return $this->all()[count($this->kept) - $id] ?? null;
    }

    public function before(int $id, ?string $since, int $limit): array
    {
        $this->read();
        $older = array_filter($this->all(), static fn(Message $message): bool => $message->id < $id && ($since === null || $message->receivedAt >= $since));

        return array_slice(array_values($older), 0, $limit);
    }

    /** @return list<Message> Newest first. */
    private function all(): array
    {
        $all = [];
        foreach ($this->kept as $index => $row) {
            $all[] = new Message($index + 1, Kind::from($row['kind']), $row['message'], $row['reply'], $row['app'], gmdate('Y-m-d H:i:s', $row['time']));
        }

        return array_reverse($all);
    }

    /** Counts a read, and fails it as the website's own database does where nothing answers. */
    private function read(): void
    {
        $this->reads++;
        if ($this->failsFromRead !== null && $this->reads >= $this->failsFromRead) {
            $config = FeedbackConfig::fromJson('{"url": "https://feedback.tabularr.com", "database": {"host": "127.0.0.1", "port": 1, "name": "f", "user": "f", "password": "f"}}');
            if ($config instanceof FeedbackConfig) {
                (new MariaDbMessages(new Database($config)))->count();
            }
        }
    }
}
