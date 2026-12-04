<?php

declare(strict_types=1);

namespace PresetSite\Mail;

use Site\Mail\Mailbox;

/**
 * One mail to the reviewer, in plain text. It holds no word a stranger typed, so nothing in it can pass
 * for an instruction or end the mail.
 */
final readonly class Mail
{
    public const string TO = 'presets@tabularr.com';

    /** The mailbox the mail is sent as, which Hostinger signs with tabularr.com's DKIM key. */
    public const string FROM = Mailbox::ADDRESS;

    private const array HEADERS = [
        'From'                      => 'Tabularr presets <' . self::FROM . '>',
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
     * The mail that something waits.
     *
     * @param int    $waiting     How many presets wait for approval.
     * @param int    $collections How many collections wait for approval.
     * @param int    $reported    How many public ones have reports nobody closed.
     * @param int    $new         How many of all three together no mail has named.
     * @param string $oldest      When the one that waits longest came.
     * @param string $url         The site's own address.
     */
    public static function waiting(int $waiting, int $collections, int $reported, int $new, string $oldest, string $url): self
    {
        $presets = $waiting === 0 ? '' : $waiting . ($waiting === 1 ? ' preset' : ' presets');
        $sets    = $collections === 0 ? '' : $collections . ($collections === 1 ? ' collection' : ' collections');
        $says    = implode(' and ', array_filter([
            $presets . $sets === '' ? '' : implode(' and ', array_filter([$presets, $sets])) . ($waiting + $collections === 1 ? ' waits' : ' wait') . ' for approval',
            $reported === 0 ? '' : $reported . ($reported === 1 ? ' preset is reported' : ' presets are reported'),
        ]));

        return new self($says, implode("\n", [
            $says . ' on presets.tabularr.com.',
            match (true) {
                $new === 0                                    => 'None is new. This mail comes once a week while something waits.',
                $new === $waiting + $collections + $reported => $new === 1 ? 'It is new.' : 'All are new.',
                default                                       => "{$new} of them " . ($new === 1 ? 'is new.' : 'are new.'),
            },
            'The oldest came at ' . substr($oldest, 0, 16) . ' UTC.',
            '',
            ...($waiting === 0 ? [] : [$url . '/review']),
            ...($collections === 0 ? [] : [$url . '/review/collections']),
            ...($reported === 0 ? [] : [$url . '/review/reports']),
            '',
            'At most one mail in an hour says this.',
            '',
        ]));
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
