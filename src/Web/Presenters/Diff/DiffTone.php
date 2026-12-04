<?php

declare(strict_types=1);

namespace App\Web\Presenters\Diff;

/**
 * The color a diff row and its kind chip take. Danger tints a removed side, success an added
 * one, warning and accent tint every side that holds content, and info marks the edge only.
 */
enum DiffTone: string
{
    case Danger = 'danger';
    case Success = 'success';
    case Warning = 'warning';
    case Info = 'info';
    case Accent = 'accent';
    case None = 'none';
}
