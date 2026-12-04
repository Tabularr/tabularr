<?php

declare(strict_types=1);

namespace FeedbackSite\Inbox;

use FeedbackSite\Form\Kind;
use FeedbackSite\Form\Submission;

/** One kept message as the Inbox reads it. Every text is a stranger's, shown as text alone. */
final readonly class Message
{
    /**
     * @param string $receivedAt UTC, as `Y-m-d H:i:s`.
     */
    public function __construct(
        public int $id,
        public Kind $kind,
        public string $message,
        public string $reply,
        public string $app,
        public string $receivedAt,
    ) {}

    /**
     * A row of `messages`, or null when it is not one.
     *
     * @param array<string, string|int|null> $row
     */
    public static function fromRow(array $row): ?self
    {
        $kind = Kind::tryFrom((string) ($row['kind'] ?? ''));
        $id   = (int) ($row['id'] ?? 0);

        return $kind === null || $id < 1 ? null : new self(
            $id,
            $kind,
            (string) ($row['message'] ?? ''),
            (string) ($row['reply'] ?? ''),
            (string) ($row['app'] ?? ''),
            (string) ($row['received_at'] ?? ''),
        );
    }

    /** The time it arrived, to the minute. */
    public function when(): string
    {
        return substr($this->receivedAt, 0, 16) . ' UTC';
    }

    /** The start of the message on one line, cut at a character and never in one. */
    public function start(int $characters): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $this->message));

        return self::shown(mb_strlen($line, 'UTF-8') > $characters ? rtrim(mb_substr($line, 0, $characters, 'UTF-8')) . '…' : $line);
    }

    /**
     * A text as a page draws it: each character the form takes out, which no reader sees or which
     * reorders the text around it, written as its code point. A row that reached the table another
     * way then draws as it reads, and the download keeps it as it is.
     */
    public static function shown(string $text): string
    {
        return (string) preg_replace_callback(Submission::UNSEEN, static fn(array $found): string => sprintf('⟨U+%04X⟩', mb_ord($found[0], 'UTF-8')), mb_scrub($text, 'UTF-8'));
    }
}
