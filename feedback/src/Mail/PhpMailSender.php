<?php

declare(strict_types=1);

namespace FeedbackSite\Mail;

/**
 * Hands a mail to the host's own mail program, which needs no password.
 *
 * The answer says that the host took the mail. It does not say that the mail arrived. A host may have
 * turned `mail()` off, and then no mail is taken.
 */
final readonly class PhpMailSender implements MailSender
{
    public function send(Mail $mail): bool
    {
        return function_exists('mail') && mail(Mail::TO, $mail->subject, $mail->body(), $mail->headers(), '-f' . Mail::FROM);
    }
}
