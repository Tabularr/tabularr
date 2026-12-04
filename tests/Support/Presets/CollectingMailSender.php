<?php

declare(strict_types=1);

namespace Tests\Support\Presets;

use PresetSite\Mail\Mail;
use PresetSite\Mail\MailSender;

/**
 * Keeps the preset website's mails in place of a host that delivers them.
 */
final class CollectingMailSender implements MailSender
{
    /** @var list<Mail> */
    public array $mails = [];

    /** Whether no mail is taken. */
    public bool $isBroken = false;

    public function send(Mail $mail): bool
    {
        if (!$this->isBroken) {
            $this->mails[] = $mail;
        }

        return !$this->isBroken;
    }
}
