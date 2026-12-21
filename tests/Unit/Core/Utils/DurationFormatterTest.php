<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\DurationFormatter;
use App\Core\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every named style of {@see DurationFormatter}. The elapsed and position styles read the cases
 * JavaScript's `app/count-formatter` reads, so the two languages write the same text.
 */
final class DurationFormatterTest extends TestCase
{
    /** @return array<string, array{float|int, string}> */
    private static function shared(string $style): array
    {
        $text = file_get_contents(dirname(__DIR__, 3) . '/Fixtures/duration-formats.json');
        self::assertNotFalse($text);
        $all = Json::decodeArrayOrEmpty($text);
        self::assertIsArray($all[$style] ?? null);
        $cases = [];
        foreach ($all[$style] as $case) {
            self::assertIsArray($case);
            [$value, $expected] = $case;
            self::assertTrue(is_int($value) || is_float($value));
            self::assertIsString($expected);
            $cases[$style . ' ' . $value] = [$value, $expected];
        }

        return $cases;
    }

    /** @return array<string, array{float|int, string}> */
    public static function elapsedCases(): array
    {
        return self::shared('elapsed');
    }

    /** @return array<string, array{float|int, string}> */
    public static function elapsedMsCases(): array
    {
        return self::shared('elapsedMs');
    }

    /** @return array<string, array{float|int, string}> */
    public static function positionCases(): array
    {
        return self::shared('position');
    }

    #[DataProvider('elapsedCases')]
    public function testElapsed(float|int $seconds, string $expected): void
    {
        self::assertSame($expected, DurationFormatter::elapsed((int) $seconds));
    }

    #[DataProvider('elapsedMsCases')]
    public function testElapsedMs(float|int $milliseconds, string $expected): void
    {
        self::assertSame($expected, DurationFormatter::elapsedMs((int) $milliseconds));
    }

    #[DataProvider('positionCases')]
    public function testPosition(float|int $seconds, string $expected): void
    {
        self::assertSame($expected, DurationFormatter::position((float) $seconds));
    }

    public function testPositionTenthsFloorsWithSlack(): void
    {
        self::assertSame('1:09.4', DurationFormatter::positionTenths(69.4));
        self::assertSame('0:00.0', DurationFormatter::positionTenths(-2));
        self::assertSame('1:00:00.5', DurationFormatter::positionTenths(3600.55));
    }

    /**
     * A cut a person set to 5:10.00 in Adjust Cuts arrives as 309.999 s, a millisecond before its
     * keyframe, and the dialog rounds it to the hundredth, so a cut reads as it was set, while a
     * cut a hundredth or more below keeps its floor and a runtime of the same seconds keeps the
     * player's floor.
     */
    public function testACutReadsAsTheDialogShowsIt(): void
    {
        self::assertSame('5:10.0', DurationFormatter::cutTenths(309.999));
        self::assertSame('5:10', DurationFormatter::cut(309.999));
        self::assertSame('5:09.9', DurationFormatter::cutTenths(309.99));
        self::assertSame('5:09', DurationFormatter::cut(309.99));
        self::assertSame('5:09', DurationFormatter::position(309.999));
        self::assertSame('5:09.9', DurationFormatter::positionTenths(309.999));
    }

    /** @return array<string, array{float|int, string}> */
    public static function remainingCases(): array
    {
        return self::shared('remaining');
    }

    #[DataProvider('remainingCases')]
    public function testRemainingNamesTheLargestUnit(float|int $seconds, string $expected): void
    {
        self::assertSame($expected, DurationFormatter::remaining((int) $seconds));
    }

    public function testRuntimeRoundsToTheMinute(): void
    {
        self::assertSame('', DurationFormatter::runtime(null));
        self::assertSame('', DurationFormatter::runtime(0.0));
        self::assertSame('', DurationFormatter::runtime(29.0));
        self::assertSame('1m', DurationFormatter::runtime(30.0));
        self::assertSame('57m', DurationFormatter::runtime(3420.0));
        self::assertSame('2h', DurationFormatter::runtime(7190.0));
        self::assertSame('1h 02m', DurationFormatter::runtime(3720.0));
    }

    /** A file's exact length, to the second, as the file's details show it: the minutes after an hour have two digits. */
    public function testExactKeepsTheSeconds(): void
    {
        self::assertSame('', DurationFormatter::exact(null));
        self::assertSame('', DurationFormatter::exact(0.4));
        self::assertSame('45s', DurationFormatter::exact(45.0));
        self::assertSame('31m 2s', DurationFormatter::exact(1862.0));
        self::assertSame('1h 02m 3s', DurationFormatter::exact(3723.0));
        self::assertSame('2h 00m 0s', DurationFormatter::exact(7200.0));
    }

    public function testColumnClockPadsTheHours(): void
    {
        self::assertSame('00:00:00', DurationFormatter::columnClock(-1));
        self::assertSame('01:02:03', DurationFormatter::columnClock(3723));
        self::assertSame('125:00:00', DurationFormatter::columnClock(450000));
    }
}
