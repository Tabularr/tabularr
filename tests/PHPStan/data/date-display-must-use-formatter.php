<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * Flagged: a presenter formats dates with raw date()/gmdate() instead of
 * going through DateFormatter.
 */
final class PresenterUsingRawDate
{
    public function format(int $ts): string
    {
        $a = gmdate('Y-m-d H:i:s', $ts);
        $b = date('H:i', $ts);
        return $a . ' ' . $b;
    }
}

namespace Tests\PHPStan\data;

/**
 * NOT flagged: not a view template path and not in the Presenters namespace,
 * so raw date() is allowed here (e.g. machine-facing metadata).
 */
final class NotAPresenter
{
    public function format(int $ts): string
    {
        return date('Y-m-d', $ts);
    }
}
