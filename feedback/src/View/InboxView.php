<?php

declare(strict_types=1);

namespace FeedbackSite\View;

use FeedbackSite\Inbox\Message;

/** A page of the Inbox's list, newest first, with the bar of the operator's session. */
final readonly class InboxView
{
    /** How many characters of a message its row shows. */
    public const int START = 140;

    /** The days the download form names first. */
    public const int DAYS = 30;

    /**
     * @param list<Message> $messages
     */
    public function __construct(
        public array $messages,
        public int $total,
        public int $page,
        public int $pages,
        public SessionBar $bar,
    ) {}

    /** The line above the table: how many messages there are, or that there are none yet. */
    public function count(): string
    {
        return match ($this->total) {
            0       => 'No messages yet.',
            1       => '1 message, newest first.',
            default => number_format($this->total) . ' messages, newest first.',
        };
    }

    /** The address of the page of newer messages, or null on the first. */
    public function newer(): ?string
    {
        return $this->page > 1 ? self::address($this->page - 1) : null;
    }

    /** The address of the page of older messages, or null on the last. */
    public function older(): ?string
    {
        return $this->page < $this->pages ? self::address($this->page + 1) : null;
    }

    private static function address(int $page): string
    {
        return $page === 1 ? '/inbox' : '/inbox?page=' . $page;
    }
}
