<?php

declare(strict_types=1);

namespace Tests\Support\Feedback;

use FeedbackSite\Mail\Mail;
use FeedbackSite\Mail\MailSender;

/** Keeps each notice in place of the mail server, and refuses while told to. */
final class KeptNotices implements MailSender
{
    /** @var list<array{subject: string, text: string}> */
    public array $sent = [];

    public bool $refuse = false;

    public function send(Mail $mail): ?string
    {
        if ($this->refuse) {
            return 'The test refuses the notice.';
        }
        $this->sent[] = ['subject' => $mail->subject, 'text' => str_replace("\r\n", "\n", (string) base64_decode($mail->body(), true))];

        return null;
    }
}
