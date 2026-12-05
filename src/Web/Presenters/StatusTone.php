<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Config\Icon;

/**
 * The tone of a status line, which sets its color and the icon before its message.
 *
 * A neutral line reports progress or a fact and draws no icon of its own. An info line reports
 * news, a person's own choice, or a limit, which the warning tone would draw as a fault.
 */
enum StatusTone: string
{
    case Neutral = 'neutral';
    case Error = 'error';
    case Success = 'success';
    case Warning = 'warning';
    case Info = 'info';

    /** The tone's modifier class, written out whole so the class guard can read it. */
    public function modifier(): string
    {
        return match ($this) {
            self::Neutral => '',
            self::Error => 'inline-status--error',
            self::Success => 'inline-status--success',
            self::Warning => 'inline-status--warning',
            self::Info => 'inline-status--info',
        };
    }

    /** The icon a line of this tone leads with, or null for a neutral line. */
    public function icon(): ?Icon
    {
        return match ($this) {
            self::Neutral => null,
            self::Error => Icon::StatusError,
            self::Success => Icon::StatusSuccess,
            self::Warning => Icon::StatusWarning,
            self::Info => Icon::StatusInfo,
        };
    }
}
