<?php

declare(strict_types=1);

namespace FeedbackSite\Mail;

use FeedbackSite\Store\MessageStore;
use Site\Mail\Mailbox;

/**
 * One mail in plain text, with fixed headers. The website mails only the notice that messages arrived.
 *
 * A notice holds no message and no address, so nothing a visitor typed is ever in a mail.
 */
final readonly class Mail
{
    public const string TO = 'contact@tabularr.com';

    /** The mailbox the mail is sent as, which Hostinger signs with tabularr.com's DKIM key. */
    public const string FROM = Mailbox::ADDRESS;

    private const array HEADERS = [
        'From'                      => 'Tabularr feedback <' . self::FROM . '>',
        'MIME-Version'              => '1.0',
        'Content-Type'              => 'text/plain; charset=utf-8',
        'Content-Transfer-Encoding' => 'base64',
        'Auto-Submitted'            => 'auto-generated',
    ];

    private function __construct(
        public string $subject,
        private string $text,
    ) {}

    /**
     * The mail that says how many messages arrived since the last one, and where to read them.
     *
     * @param int    $arrived The messages since the last notice.
     * @param int    $held    The messages the table holds, which says whether the form is full.
     * @param string $inbox   The address of the Inbox.
     */
    public static function notice(int $arrived, int $held, string $inbox): self
    {
        $named = self::count($arrived, 'new message');

        return new self('Tabularr feedback: ' . $named, implode("\n", [
            ucfirst($named) . ' arrived since the last notice. Read ' . ($arrived === 1 ? 'it' : 'them') . ' in the Inbox:',
            $inbox,
            '',
            ...($held >= MessageStore::MOST ? ['The Inbox holds ' . number_format($held) . ' messages, the most it keeps, so the form takes no more until some are deleted.', ''] : []),
            'This mail holds no message and no address. It comes once an hour at most.',
            '',
        ]));
    }

    /** A number with its noun, such as "1 new message" or "20,000 new messages". */
    public static function count(int $number, string $noun): string
    {
        return number_format($number) . ' ' . $noun . ($number === 1 ? '' : 's');
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return self::HEADERS;
    }

    /** The encoded body, in lines of at most 76 characters. */
    public function body(): string
    {
        return chunk_split(base64_encode(str_replace("\n", "\r\n", $this->text)));
    }
}
