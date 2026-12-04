<?php

declare(strict_types=1);

namespace PresetSite\Submissions;

use PresetSite\Accounts\Limit;
use PresetSite\Text\Counted;

/**
 * Why a preset is not taken, although nothing is wrong with it.
 */
enum SendRefusal
{
    case NoDraft;
    case Changed;
    case WaitingMany;
    case WaitingOne;
    case WaitingVersion;
    case Today;
    case Same;
    case NotReplaced;
    case OtherKind;
    case Blocked;

    public function sentence(): string
    {
        return match ($this) {
            self::NoDraft        => 'What you prepared is older than a day, so it is gone. Paste the preset again.',
            self::Changed        => 'You have prepared another preset since that page was opened. Look at this one, and send it here.',
            self::WaitingMany    => ucfirst(Counted::word(Submissions::MOST_WAITING)) . ' of your presets wait at the moment. Withdraw one, or wait until one is decided.',
            self::WaitingOne     => 'Your GitHub account is younger than 30 days, so one of your presets can wait at a time.',
            self::WaitingVersion => 'A new version of that preset waits already. Withdraw it, or wait until it is decided.',
            self::Today          => 'You sent ' . Counted::of(Limit::Submission->most(), 'preset') . ' today. Send this one tomorrow, after midnight UTC.',
            self::Same           => 'You have already sent this preset.',
            self::NotReplaced    => 'The preset you want to replace is not public any more. Send this one as a new preset.',
            self::OtherKind      => 'A new version must be of the same kind as the preset it replaces.',
            self::Blocked        => 'This account cannot send presets. Your account page says why.',
        };
    }
}
