<?php

declare(strict_types=1);

namespace PresetSite\Mail;

/** Takes a mail to the program that delivers it. */
interface MailSender
{
    /** Hands one mail over, and answers whether it was taken. */
    public function send(Mail $mail): bool;
}
