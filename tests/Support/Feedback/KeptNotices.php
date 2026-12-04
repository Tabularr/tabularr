<?php

declare(strict_types=1);

namespace Tests\Support\Feedback;

use FeedbackSite\Mail\Mail;
use FeedbackSite\Mail\MailSender;

/** Keeps each notice in place of the host's mail program, and refuses while told to. */
final class KeptNotices implements MailSender
{
    /** @var list<array{subject: string, text: string}> */
    public array $sent = [];

    public bool $refuse = false;

    public function send(Mail $mail): bool
    {
        if ($this->refuse) {
            return false;
        }
        $this->sent[] = ['subject' => $mail->subject, 'text' => str_replace("\r\n", "\n", (string) base64_decode($mail->body(), true))];

        return true;
    }
}
