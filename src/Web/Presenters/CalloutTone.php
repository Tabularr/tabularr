<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The tone of a callout, which sets its fill, its edge and its icon's color.
 *
 * The accent is a status with no tone of its own, the info blue is help, and a guide is an
 * instruction about the control beside it. docs/STYLE_GUIDELINES.md "Help widgets" sets which.
 */
enum CalloutTone: string
{
    case Accent = 'accent';
    case Info = 'info';
    case Success = 'success';
    case Warning = 'warning';
    case Danger = 'danger';
    case Guide = 'guide';

    /** The tone's modifier class, written out whole so the class guard can read it. */
    public function modifier(): string
    {
        return match ($this) {
            self::Accent => '',
            self::Info => 'callout--info',
            self::Success => 'callout--success',
            self::Warning => 'callout--warning',
            self::Danger => 'callout--danger',
            self::Guide => 'callout--guide',
        };
    }
}
