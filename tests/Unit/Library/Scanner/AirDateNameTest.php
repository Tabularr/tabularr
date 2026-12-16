<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Library\Scanner\AirDateName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(AirDateName::class)]
final class AirDateNameTest extends TestCase
{
    #[TestWith(['Some Talk (2019) - 2020-08-21 - A Guest.mkv', '2020-08-21', ' - A Guest.mkv'])]
    #[TestWith(['Some.Talk.2020.08.21.A.Guest.1080p.mkv', '2020-08-21', '.A.Guest.1080p.mkv'])]
    #[TestWith(['Some Talk 2020_08_21.mkv', '2020-08-21', '.mkv'])]
    #[TestWith(['Some Talk - 2020-13-41 - 2020-08-21 - A Guest.mkv', '2020-08-21', ' - A Guest.mkv'])]
    #[TestWith(['Some Talk - 2020-13-41 - A Guest.mkv', '', ''])]
    #[TestWith(['Some Talk 12020-08-211.mkv', '', ''])]
    #[TestWith(['Some Talk (2020) - A Guest.mkv', '', ''])]
    public function testItReadsTheFirstRealDateAndWhatFollowsIt(string $name, string $date, string $after): void
    {
        self::assertSame([$date, $after], [AirDateName::of($name), AirDateName::after($name)]);
    }
}
