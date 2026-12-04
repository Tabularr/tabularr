<?php

declare(strict_types=1);

namespace FeedbackSite\Mail;

/** Takes a mail to the server that delivers it. */
interface MailSender
{
    /** Hands one mail over, and answers why it was not taken, or null when it was. */
    public function send(Mail $mail): ?string;
}
