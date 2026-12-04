<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Config\Config;
use App\Library\Cleanup\BulkDeletionAssessment;
use App\Library\Cleanup\BulkDeletionGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The arithmetic the two unattended passes stake a library on.
 *
 * Every case here is a number taken from the measurement that produced the guard, so a
 * change to the rule has to argue with the library rather than with a round figure: the
 * incident is 136,787 of 136,994, and the largest single library that a user may remove
 * without being asked is 63,415 of the same denominator.
 */
final class BulkDeletionAssessmentTest extends TestCase
{
    /** @return list<array{int, int, int, bool, string}> */
    public static function cases(): array
    {
        return [
            // The measured incident: a config.json that named no libraries at all.
            [136787, 136994, 50, true, 'the whole library trips'],
            // The largest legitimate single-library removal on the same library. This is
            // the case the threshold exists to let through, and 46% is why it is 50.
            [63415, 136994, 50, false, 'removing one large library does not trip'],

            // Both sides of the line, exactly.
            [50, 100, 50, false, 'equalling the threshold is not exceeding it'],
            [51, 100, 50, true, 'one row past the threshold trips'],
            [49, 100, 50, false, 'one row short of the threshold does not trip'],

            // The documented off switch.
            [136994, 136994, 100, false, '100 disables the guard entirely'],

            // Degenerate inputs that must not divide by zero or fire on nothing.
            [0, 136994, 50, false, 'removing nothing never trips'],
            [10, 0, 50, false, 'an empty library has nothing to protect'],
            [0, 0, 50, false, 'no rows either side never trips'],

            // The floor, where a single row is most of the library.
            [1, 1, 1, true, 'one of one row trips even at the lowest threshold'],
        ];
    }

    #[DataProvider('cases')]
    public function testTripsMatchesTheMeasuredCases(
        int    $affected,
        int    $liveTotal,
        int    $threshold,
        bool   $expected,
        string $why,
    ): void {
        self::assertSame($expected, (new BulkDeletionAssessment($affected, $liveTotal, $threshold))->trips(), $why);
    }

    /** @return list<array{int, int, int, bool, bool, string}> */
    public static function casesWithEarlierFiles(): array
    {
        return [
            [3, 33, 27, false, false, 'thirty of sixty is the limit'],
            [4, 33, 27, true, false, 'thirty-one of sixty is past it'],
            [1, 2, 8, false, false, 'nine of ten is a handful'],
            [1, 1, 24, true, true, 'the last file of a library is past the limit by itself'],
            [1, 24, 24, false, false, 'twenty-five files never stop a scan'],
            [1, 23, 25, true, false, 'twenty-six of forty-eight do'],
            [2, 2, 0, true, true, 'nothing earlier is the rule as it was'],
            [0, 30, 40, false, false, 'a scan that removes nothing is not stopped by what went before'],
        ];
    }

    #[DataProvider('casesWithEarlierFiles')]
    public function testEarlierFilesAreJudgedWithThePass(int $affected, int $live, int $earlier, bool $trips, bool $alone, string $why): void
    {
        $assessment = new BulkDeletionAssessment($affected, $live, 50, $earlier);

        self::assertSame([$trips, $alone], [$assessment->trips(), $assessment->tripsAlone()], $why);
    }

    public function testDescribeNamesTheEarlierFilesApart(): void
    {
        self::assertSame(
            '4 now and 27 that automatic scans marked missing in the last 24 hours, together 31 of 60 indexed files (51.7%), past the 50% limit for automatic scans',
            (new BulkDeletionAssessment(4, 33, 50, 27))->describe(),
        );
    }

    public function testPercentIsTheShareOfTheLiveLibrary(): void
    {
        self::assertEqualsWithDelta(99.85, (new BulkDeletionAssessment(136787, 136994, 50))->percent(), 0.01);
        self::assertEqualsWithDelta(46.29, (new BulkDeletionAssessment(63415, 136994, 50))->percent(), 0.01);
    }

    public function testPercentOfAnEmptyLibraryIsZeroRatherThanADivision(): void
    {
        self::assertSame(0.0, (new BulkDeletionAssessment(10, 0, 50))->percent());
    }

    public function testDescribeCarriesBothCountsTheShareAndTheLimit(): void
    {
        $described = (new BulkDeletionAssessment(136787, 136994, 50))->describe();

        self::assertStringContainsString('136,787', $described, 'the count the user needs is the removal');
        self::assertStringContainsString('136,994', $described, 'and it is meaningless without its denominator');
        self::assertStringContainsString('99.8%', $described, '136,787/136,994 is 99.848, which %.1f rounds down');
        self::assertStringContainsString('50%', $described, 'the limit has to be named or it cannot be changed');
    }

    /**
     * The guard reads exactly one key, and reads it for both questions it answers. Two
     * keys, or one key read one way for {@see BulkDeletionGuard::isEnabled()} and another
     * for {@see BulkDeletionGuard::assess()}, is a guard that can be half-off.
     */
    public function testGuardReadsTheThresholdFromTheRegistryKey(): void
    {
        $config = $this->createMock(Config::class);
        $config->expects(self::atLeastOnce())
            ->method('settingInt')
            ->with('library.bulk_delete_guard_percent')
            ->willReturn(50);

        $guard = new BulkDeletionGuard($config);

        self::assertTrue($guard->isEnabled());
        self::assertSame(50, $guard->assess(1, 10)->thresholdPercent);
    }

    public function testGuardIsDisabledAtOneHundredAndEnabledBelowIt(): void
    {
        self::assertFalse($this->guardAt(100)->isEnabled(), '100 is the documented off switch');
        self::assertTrue($this->guardAt(99)->isEnabled());
        self::assertTrue($this->guardAt(1)->isEnabled());
    }

    private function guardAt(int $percent): BulkDeletionGuard
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn($percent);

        return new BulkDeletionGuard($config);
    }
    /** A fractional excess stops the purge before display rounding can hide it. */
    public function testFractionalPercentAboveTheLimitTripsWithoutRoundingDown(): void
    {
        $assessment = new BulkDeletionAssessment(101, 200, 50);

        self::assertTrue($assessment->trips());
        self::assertSame(50.5, $assessment->percent());
    }

}
