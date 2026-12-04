<?php

declare(strict_types=1);

namespace PresetSite\Mail;

/**
 * Hands a mail to the host's own mail program, which needs no password.
 *
 * The answer says that the host took the mail, and not that it arrived.
 */
final readonly class PhpMailSender implements MailSender
{
    public function send(Mail $mail): bool
    {
        return function_exists('mail') && mail(Mail::TO, $mail->subject, $mail->body(), $mail->headers(), '-f' . Mail::FROM);
    }
}
