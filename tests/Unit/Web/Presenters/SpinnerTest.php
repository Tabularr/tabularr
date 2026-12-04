<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Config\Icon;
use App\Web\Presenters\Spinner;
use PHPUnit\Framework\TestCase;

/**
 * The spinner every view draws: the busy icon, turning, hidden from assistive technology.
 */
final class SpinnerTest extends TestCase
{
    public function testTheSpinnerIsTheTurningBusyIcon(): void
    {
        self::assertSame(
            '<i class="' . Icon::BusySpinner->classes() . ' fa-spin spinner" aria-hidden="true"></i>',
            Spinner::html(),
        );
    }

    public function testTheLargeSpinnerIsTheLogoGridWithAHook(): void
    {
        self::assertSame(
            '<span class="spinner spinner--lg hook" aria-hidden="true">'
            . str_repeat('<span class="spinner__cell"></span>', 9)
            . '</span>',
            Spinner::html(large: true, extra: 'hook'),
        );
    }
}
