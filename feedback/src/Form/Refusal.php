<?php

declare(strict_types=1);

namespace FeedbackSite\Form;

use FeedbackSite\Store\MessageStore;

/**
 * Why a message was not sent, with what the person is told.
 *
 * Every case but `TooLarge` and `NotAForm` shows the form again with what was typed.
 */
enum Refusal
{
    case NoMessage;
    case LongMessage;
    case BadReply;
    case LongApp;
    case Trap;
    case TooFast;
    case OldForm;
    case SentBefore;
    case Sending;
    case Elsewhere;
    case SenderLimit;
    case Busy;
    case Full;
    case NotKept;
    case Unavailable;
    case TooLarge;
    case NotAForm;

    /** The HTTP status of the answer. */
    public function status(): int
    {
        return match ($this) {
            self::Elsewhere                                 => 403,
            self::TooLarge                                  => 413,
            self::NotAForm                                  => 415,
            self::SenderLimit, self::Busy                   => 429,
            self::Full, self::NotKept, self::Unavailable    => 503,
            default                                         => 422,
        };
    }

    /**
     * What the person is told, without its last full stop.
     *
     * @param string $wait How long until the form takes a message again, such as "in about 5 hours".
     */
    public function sentence(string $wait): string
    {
        return match ($this) {
            self::NoMessage   => 'It holds no message',
            self::LongMessage => 'The message is longer than 5,000 characters',
            self::BadReply    => 'The reply address is not an email address',
            self::LongApp     => 'The Tabularr Details field is longer than 200 characters',
            self::Trap        => 'A hidden field was filled in, as a spam program does, and a browser extension can do it too. Your text is below, and the hidden field is empty now. Send it again',
            self::TooFast     => 'The form was sent within 3 seconds of opening, as a spam program does. Your text is below. Send it again',
            self::OldForm     => 'The form was open for more than a day, or this website changed in the meantime. Your text is below. Send it again',
            self::SentBefore  => 'The message this page held was sent before, so it was not sent twice. Your text is below. Send it again if you want a second one',
            self::Sending     => 'Another try of this page is being sent, or was cut off. Your text is below. Send it again in two minutes, and it goes only if that try did not',
            self::Elsewhere   => 'It came from a page of another website. Your text is below. Send it again from here',
            self::SenderLimit => "The messages the form takes in a day from your internet address, or from the network it is in, are used up. Your text is below. Send it again after midnight UTC, {$wait}",
            self::Busy        => 'Many messages arrived in the last minute. Your text is below. Send it again in a minute',
            self::Full        => 'The form holds ' . number_format(MessageStore::MOST) . ' messages, the most it keeps. Your text is below. Send it again in a few days',
            self::NotKept     => 'The message could not be saved. Your text is below. Send it again in a few minutes',
            self::Unavailable => 'The form cannot send a message at the moment. Try again later',
            self::TooLarge    => 'It is larger than the form takes. Go back in your browser to find your text, and shorten it to 5,000 characters',
            self::NotAForm    => 'It did not come from the form. Go back in your browser to find your text, and send it from the form',
        };
    }

    /** Whether an issue on GitHub is offered as another way. */
    public function offersAnIssue(): bool
    {
        return in_array($this, [self::Trap, self::Elsewhere, self::SenderLimit, self::Full, self::NotKept, self::Unavailable], true);
    }

    /** The field to correct, or null when no field is the reason. */
    public function field(): ?Field
    {
        return match ($this) {
            self::NoMessage, self::LongMessage => Field::Message,
            self::BadReply                     => Field::Reply,
            self::LongApp                      => Field::App,
            default                            => null,
        };
    }

    /** What to do about the field. */
    public function correction(): string
    {
        return match ($this) {
            self::NoMessage => 'Write a message.',
            self::BadReply  => 'Correct the address, or clear it.',
            default         => 'Shorten the text.',
        };
    }
}
