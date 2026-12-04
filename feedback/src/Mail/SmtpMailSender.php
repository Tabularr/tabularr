<?php

declare(strict_types=1);

namespace FeedbackSite\Mail;

use Site\Mail\Mailbox;

/**
 * Sends a mail through the mailbox noreply@tabularr.com, which Hostinger signs with tabularr.com's DKIM key.
 *
 * The answer says that the mail server took the mail, and not that it arrived.
 */
final readonly class SmtpMailSender implements MailSender
{
    public function __construct(
        private Mailbox $mailbox,
    ) {}

    public function send(Mail $mail): ?string
    {
        return $this->mailbox->send(Mail::TO, $mail->subject, $mail->headers(), $mail->body());
    }
}
