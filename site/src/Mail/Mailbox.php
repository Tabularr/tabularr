<?php

declare(strict_types=1);

namespace Site\Mail;

use SensitiveParameter;

/**
 * Sends the preset and feedback websites' mail through Hostinger's SMTP server, signed in as the mailbox
 * noreply@tabularr.com, with that address as the envelope sender and in From. Hostinger signs such mail with
 * tabularr.com's DKIM key, so it passes DMARC. PHP's mail() went through the host's sendmail, which put the
 * host's own address in the envelope, so SPF passed only for Hostinger's name and no DKIM key signed it.
 *
 * The connection is TLS from its first byte and the server's certificate is always verified, so the password
 * never leaves on a connection to a server that is not the one named. No answer this class gives holds it.
 */
final readonly class Mailbox
{
    /** The mailbox the websites send as, which exists in hPanel under Emails. */
    public const string ADDRESS = 'noreply@tabularr.com';

    /** The key of each website's `private/config.json` that holds the mailbox's password. */
    public const string KEY = 'mail.password';

    public const string HOST = 'smtp.hostinger.com';

    /** The port that speaks TLS from the first byte. */
    public const int PORT = 465;

    /** How long one answer of the server may take. */
    private const int SECONDS = 20;

    /**
     * @param string      $password    The mailbox's password from the website's private config, empty until the operator fills it.
     * @param string|null $authorities A file of the certificate authorities to trust in place of the system's, which tests give.
     */
    public function __construct(
        #[SensitiveParameter]
        private string $password,
        private string $host = self::HOST,
        private int $port = self::PORT,
        private ?string $authorities = null,
    ) {}

    /** Signs in and leaves without sending, and answers why the sign-in failed, or null when it worked. */
    public function signIn(): ?string
    {
        return $this->session(null);
    }

    /**
     * Sends one mail and answers why the server did not take it, or null when it did.
     *
     * @param array<string, string> $headers The mail's own headers, From among them. Date, Message-ID, To, and Subject are added.
     * @param string                $body    The encoded body in lines that end with CRLF, as the header Content-Transfer-Encoding says.
     */
    public function send(string $to, string $subject, array $headers, string $body): ?string
    {
        $lines = [
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@tabularr.com>',
            'To: ' . $to,
            'Subject: ' . (preg_match('/^[\x20-\x7E]*$/D', $subject) === 1 ? $subject : '=?UTF-8?B?' . base64_encode($subject) . '?='),
        ];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        return $this->session(['to' => $to, 'message' => implode("\r\n", $lines) . "\r\n\r\n" . $body]);
    }

    /**
     * One connection: the greeting, EHLO, the sign-in, the mail when there is one, and QUIT.
     *
     * @param array{to: string, message: string}|null $mail
     */
    private function session(?array $mail): ?string
    {
        if (trim($this->password) === '') {
            return self::KEY . ' in private/config.json is empty. Fill it with the password of the mailbox ' . self::ADDRESS . ', which hPanel sets under Emails.';
        }
        $context = stream_context_create(['ssl' => array_filter([
            'verify_peer'      => true,
            'verify_peer_name' => true,
            'peer_name'        => $this->host,
            'cafile'           => $this->authorities,
        ], static fn(mixed $value): bool => $value !== null)]);
        // PHP says why a connection failed in several warnings, the certificate's among them, and the
        // last one alone says only that it could not connect, so each is kept.
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = trim((string) preg_replace(['/^stream_socket_client\(\): /', '/\s+/'], ['', ' '], $message));

            return true;
        });
        $error = '';
        try {
            $connection = stream_socket_client('ssl://' . $this->host . ':' . $this->port, $errno, $error, self::SECONDS, STREAM_CLIENT_CONNECT, $context);
        } finally {
            restore_error_handler();
        }
        if ($connection === false) {
            $reason = implode(' ', array_unique(array_filter([...$warnings, trim($error ?? '')], static fn(string $part): bool => $part !== '')));

            return "The mail server at {$this->host} could not be reached over TLS on port {$this->port}" . ($reason === '' ? '.' : ": {$reason}");
        }
        stream_set_timeout($connection, self::SECONDS);
        $steps = [
            [null, 220, 'its greeting'],
            ['EHLO ' . (gethostname() ?: 'localhost'), 250, 'EHLO'],
            ['AUTH PLAIN ' . base64_encode("\0" . self::ADDRESS . "\0" . $this->password), 235, 'the sign-in'],
        ];
        if ($mail !== null) {
            $steps[] = ['MAIL FROM:<' . self::ADDRESS . '>', 250, 'the envelope sender'];
            $steps[] = ['RCPT TO:<' . $mail['to'] . '>', 250, 'the recipient'];
            $steps[] = ['DATA', 354, 'the mail'];
            // A line that starts with a dot gets a second one, so no line of the mail can end it early.
            $steps[] = [rtrim((string) preg_replace('/^\./m', '..', $mail['message']), "\r\n") . "\r\n.", 250, 'the mail'];
        }
        foreach ($steps as [$line, $wanted, $what]) {
            if ($line !== null) {
                fwrite($connection, $line . "\r\n");
            }
            [$code, $answer] = self::answer($connection);
            if ($code !== $wanted && !($wanted === 250 && $code === 251)) {
                fclose($connection);

                return match (true) {
                    $code === 0          => "The mail server at {$this->host} stopped answering at {$what}.",
                    $what === 'the sign-in' => 'The mail server refused the sign-in of ' . self::ADDRESS . ": {$answer}. Check " . self::KEY . ' in private/config.json.',
                    default              => "The mail server refused {$what}: {$answer}.",
                };
            }
        }
        fwrite($connection, "QUIT\r\n");
        self::answer($connection);
        fclose($connection);

        return null;
    }

    /**
     * The code of one answer, which may run over several lines, and its last line. The code is 0 when the
     * server closed the connection or let the time run out.
     *
     * @param resource $connection
     * @return array{int, string}
     */
    private static function answer($connection): array
    {
        do {
            $line = fgets($connection, 1024);
            if ($line === false) {
                return [0, ''];
            }
            $line = rtrim($line, "\r\n");
        } while (strlen($line) > 3 && $line[3] === '-');

        return [(int) substr($line, 0, 3), $line];
    }
}
