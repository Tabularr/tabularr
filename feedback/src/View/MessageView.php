<?php

declare(strict_types=1);

namespace FeedbackSite\View;

use FeedbackSite\Inbox\Message;

/** One whole message, drawn as text. */
final readonly class MessageView
{
    public function __construct(
        public Message $message,
        public SessionBar $bar,
    ) {}

    /** A link that opens a new mail to the reply address, which no character of it can leave. */
    public function mailto(): string
    {
        return 'mailto:' . str_replace('%40', '@', rawurlencode($this->message->reply));
    }
}
