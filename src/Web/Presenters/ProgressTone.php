<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The color of a progress bar's fill.
 *
 * `Accent` is the default. `Warning` and `Danger` color a meter near its limit.
 */
enum ProgressTone: string
{
    case Accent = 'accent';
    case Warning = 'warning';
    case Danger = 'danger';

    /** The tone's modifier class, written out whole so the class guard can read it. */
    public function modifier(): string
    {
        return match ($this) {
            self::Accent => '',
            self::Warning => 'progress--warning',
            self::Danger => 'progress--danger',
        };
    }
}
