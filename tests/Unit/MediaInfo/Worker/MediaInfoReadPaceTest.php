<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Worker;

use App\Config\SettingsRegistry;
use App\Core\Utils\NameMark;
use App\MediaInfo\Worker\MediaInfoReadPace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The pace against a model of a drive, stepped 100 times a second.
 *
 * The model gives each number of reads at once a throughput the reads share and a time to
 * open one file, and each file a size. The figures of the spinning drive are the ones measured
 * on a single drive on 2026-12-01: at Fast 11, 32, and 13 files a second at 1, 2, and 4 reads at
 * once, and at Standard 195, 158, and 117 MB a second.
 */
final class MediaInfoReadPaceTest extends TestCase
{
    private const float TICK = 0.01;

    private const int MB = 1048576;

    /** Seconds to open one file at Fast on a spinning drive, by the number of reads at once. */
    private const array SPINNING_FAST_OPEN = [1 => 0.08, 2 => 0.05, 3 => 0.14, 4 => 0.30, 5 => 0.5, 6 => 0.6, 7 => 0.7, 8 => 0.8];

    /** MB a second a spinning drive delivers at Standard, by the number of reads at once. */
    private const array SPINNING_STANDARD_MB = [1 => 195, 2 => 158, 3 => 135, 4 => 117, 5 => 105, 6 => 95, 7 => 88, 8 => 80];

    private float $clock = 0.0;

    private int $files = 0;

    private int $bytes = 0;

    public function testItStartsAtTwoReadsAndAtOneWhereOneIsAllTheComputerAllows(): void
    {
        self::assertSame(SettingsRegistry::MEDIAINFO_READS_AUTO_START, new MediaInfoReadPace(8, true)->limit());
        self::assertSame(2, new MediaInfoReadPace(2, true)->limit());
        self::assertSame(1, new MediaInfoReadPace(1, true)->limit());
        self::assertSame(1, new MediaInfoReadPace(0, true)->limit());
    }

    /** At Fast a single spinning drive reads most files with 2 reads at once, so Automatic stays there. */
    public function testItStaysAtTwoOnASpinningDriveAtFast(): void
    {
        $pace = new MediaInfoReadPace(8, true);

        $limits = $this->simulate($pace, 240.0, self::fastSizes(1), self::spinningFast(...));

        self::assertSame('Automatic reads MediaInfo from 2 files at once, because neither 3 or 4 at once nor 1 at a time was clearly faster.', $pace->takeNews());
        self::assertGreaterThan(0.8, self::shareAt($limits, 2));
        self::assertLessThanOrEqual(4, max($limits));
    }

    /** At Standard a single spinning drive delivers the most to one read, so Automatic goes down to 1. */
    public function testItGoesDownToOneOnASpinningDriveAtStandard(): void
    {
        $pace = new MediaInfoReadPace(8, true);

        $limits = $this->simulate($pace, 1800.0, self::standardSizes(2), self::spinningStandard(...));

        self::assertSame('Automatic reads MediaInfo from 1 file at a time, because 1 at a time was clearly faster than 2 at once.', $pace->takeNews());
        self::assertGreaterThan(0.7, self::shareAt($limits, 1));
    }

    /** A drive that reads faster with each read added takes Automatic to the ceiling and no further. */
    public function testItClimbsToTheCeilingOnStorageThatKeepsGettingFaster(): void
    {
        $pace = new MediaInfoReadPace(6, true);

        $limits = $this->simulate($pace, 240.0, self::fastSizes(3), static fn(int $reads): array => [400.0 * self::MB * $reads, 0.03]);

        self::assertTrue($pace->hasSettled());
        self::assertSame(6, $pace->limit());
        self::assertSame(6, max($limits));
        self::assertSame(NameMark::fromStars('Automatic reads MediaInfo from 6 files at once, which is the most that *Automatic* allows on this computer.'), $pace->summary());
    }

    /**
     * The files' own sizes do not move it. A drive that delivers the same at every number of
     * reads is given Standard reads of 6 to 750 MB that come a season at a time, and Automatic
     * settles at the 2 it started with, for every order of the files. It measures 3 and 4 again
     * from time to time, finds no gain, and so spends nearly the whole run at 2.
     */
    #[DataProvider('seeds')]
    public function testFilesThatDifferAHundredfoldDoNotMoveItWhereBytesAreMeasured(int $seed): void
    {
        $pace = new MediaInfoReadPace(8, true);

        $limits = $this->simulate($pace, 1800.0, self::standardSizes($seed), static fn(int $reads): array => [150.0 * self::MB, 0.015]);

        self::assertStringStartsWith('Automatic reads MediaInfo from 2 files at once, because', (string) $pace->takeNews(), 'No number is faster, so it stays where it started.');
        self::assertNull($pace->takeNews(), 'A later look that finds nothing faster is no news.');
        self::assertGreaterThan(0.7, self::shareAt($limits, 2), 'The search and the looks take the rest.');
        self::assertLessThanOrEqual(4, max($limits));
    }

    /**
     * Where bytes are not measured a step is counted in files, and the same files must not
     * walk it up to the ceiling: it ends within one read of where it started.
     */
    #[DataProvider('seeds')]
    public function testFilesThatDifferAHundredfoldDoNotWalkItUpWhereOnlyFilesAreCounted(int $seed): void
    {
        $pace = new MediaInfoReadPace(8, false);

        $limits = $this->simulate($pace, 3600.0, self::standardSizes($seed), static fn(int $reads): array => [150.0 * self::MB, 0.015]);

        self::assertLessThanOrEqual(3, $pace->limit());
        self::assertLessThanOrEqual(4, max($limits));
    }

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        foreach ([11, 12, 13, 14, 15, 16, 17, 18] as $seed) {
            yield 'order ' . $seed => [$seed];
        }
    }

    /** Counted in files alone it still finds the 2 reads a spinning drive reads Fast files best with. */
    public function testItStaysAtTwoOnASpinningDriveAtFastWhereOnlyFilesAreCounted(): void
    {
        $pace = new MediaInfoReadPace(8, false);

        $this->simulate($pace, 600.0, self::fastSizes(4), self::spinningFast(...));

        self::assertTrue($pace->hasSettled());
        self::assertSame(2, $pace->limit());
    }

    /** A read that waits without reading sets the step aside, so a stalled share decides nothing. */
    public function testAStepWithAStalledReadDecidesNothing(): void
    {
        $pace = new MediaInfoReadPace(8, true);

        $now = 0.0;
        for ($files = 0; $files < 5000; $files += 10) {
            $now += 1.0;
            self::assertNull($pace->observe($now, 2, $files, $files * self::MB, true));
        }

        self::assertSame(2, $pace->limit());
        self::assertFalse($pace->hasSettled());
    }

    /** A step is set aside while fewer reads run than the number measured, as when the queue ran dry. */
    public function testAStepWithFreeSlotsDecidesNothing(): void
    {
        $pace = new MediaInfoReadPace(8, true);

        $now = 0.0;
        for ($files = 0; $files < 5000; $files += 10) {
            $now += 1.0;
            self::assertNull($pace->observe($now, 1, $files, $files * self::MB));
        }

        self::assertSame(2, $pace->limit());
    }

    /** When the storage changes under a settled pace, as with the next library on another drive, it measures again. */
    public function testItMeasuresAgainWhenTheSettledPaceChangesForGood(): void
    {
        $pace = new MediaInfoReadPace(4, true);
        $disk = new \ArrayObject(['spinning' => true]);
        $model = static function (int $reads) use ($disk): array {
            return $disk['spinning'] === true ? self::spinningFast($reads) : [400.0 * self::MB * $reads, 0.03];
        };

        $limits = $this->simulate($pace, 240.0, self::fastSizes(5), $model);
        self::assertGreaterThan(0.8, self::shareAt($limits, 2));
        self::assertNotNull($pace->takeNews());

        $disk['spinning'] = false;
        $this->simulate($pace, 240.0, self::fastSizes(6), $model, 240.0);

        self::assertTrue($pace->hasSettled());
        self::assertSame(4, $pace->limit());
        self::assertSame(NameMark::fromStars('Automatic reads MediaInfo from 4 files at once, which is the most that *Automatic* allows on this computer.'), $pace->takeNews());
    }

    /** The sentence about where it settled is news once, and a search that ends at the same place has none. */
    public function testWhereItSettledIsNewsOnce(): void
    {
        $pace = new MediaInfoReadPace(8, true);

        $this->simulate($pace, 240.0, self::fastSizes(7), self::spinningFast(...), untilSettled: true);

        self::assertSame($pace->summary(), $pace->takeNews());
        self::assertNull($pace->takeNews());

        $this->simulate($pace, 600.0, self::fastSizes(7), self::spinningFast(...), 240.0);

        self::assertNull($pace->takeNews(), 'The looks that follow find the same number, and say nothing.');
    }

    public function testThePaceIsStaleOnceNothingWasMeasuredForTheKeepTime(): void
    {
        $pace = new MediaInfoReadPace(8, true);
        self::assertFalse($pace->isStale(1000.0), 'A pace nothing used yet is new.');

        $pace->observe(100.0, 2, 0, 0);

        self::assertFalse($pace->isStale(100.0 + SettingsRegistry::MEDIAINFO_READS_AUTO_KEEP_SECONDS));
        self::assertTrue($pace->isStale(101.0 + SettingsRegistry::MEDIAINFO_READS_AUTO_KEEP_SECONDS));
    }

    public function testTheNoteNamesTheNumberInUseAndWhetherItIsStillMeasured(): void
    {
        $pace = new MediaInfoReadPace(8, true);
        self::assertSame('measuring with 2 reads at once', $pace->note());

        $this->simulate($pace, 600.0, self::standardSizes(2), self::spinningStandard(...), untilSettled: true);

        self::assertSame('1 read at a time, because 1 at a time was clearly faster than 2 at once', $pace->note());
    }

    /**
     * One slow step must not end the search. The step at 4 reads, the first doubled number,
     * comes out no faster than 2, as when another program took the drive for a moment, so 3 is
     * measured, which is clearly faster, and the search goes on to the ceiling.
     */
    public function testOneSlowStepOnTheWayUpDoesNotEndTheSearch(): void
    {
        $pace = new MediaInfoReadPace(8, true);
        $slowOnce = true;

        for ($step = 0; $step < 30 && !$pace->hasSettled(); $step++) {
            $reads = $pace->limit();
            $rate = 500.0 * $reads;
            if ($reads === 4 && $slowOnce) {
                $slowOnce = false;
                $rate = 1000.0;
            }
            $this->measureOneStep($pace, $rate);
        }

        self::assertSame(NameMark::fromStars('Automatic reads MediaInfo from 8 files at once, which is the most that *Automatic* allows on this computer.'), $pace->summary());
    }

    /**
     * A gain that shows in files a second and in bytes a second alike is taken at once, and on
     * storage that reads faster with each read added the climb doubles the reads at each step,
     * so it reaches 8 in two steps after the two at 2, where adding one read at a time took six.
     * On a quiet disk with 16 processors the climb of one at a time took about 37 s of a 95 s
     * run, and Automatic read 86 to 88 percent of the files a fixed 8 read.
     */
    public function testAGainInFilesAndBytesAlikeIsTakenAtOnceAndTheClimbDoubles(): void
    {
        $pace = new MediaInfoReadPace(8, true);
        $limits = [];

        while (!$pace->hasSettled() && count($limits) < 40) {
            $this->measureOneStep($pace, 100.0 * $pace->limit(), 100 * $pace->limit());
            $limits[] = $pace->limit();
        }

        self::assertSame(8, $pace->limit());
        self::assertSame([2, 4, 8, 8], $limits, 'Two steps at 2, then one at 4 and one at 8.');
    }

    /**
     * The climb that doubles the reads takes short steps, so storage that reads faster with each
     * read added has Automatic at its ceiling of 8 within the first seconds of a run. With a step
     * of 4 seconds at each number, Automatic was below 8 for the first 16 seconds and more.
     */
    public function testTheDoublingClimbReachesTheCeilingWithinTheFirstSeconds(): void
    {
        $pace = new MediaInfoReadPace(8, true);

        $limits = $this->simulate($pace, 60.0, self::fastSizes(5), static fn(int $reads): array => [400.0 * self::MB * $reads, 0.03]);

        $first = array_search(8, $limits, true);
        self::assertIsInt($first, 'Automatic never reached 8.');
        self::assertLessThan(6.0, $first * self::TICK, 'Automatic reached 8 only after ' . $first * self::TICK . ' s.');
        self::assertSame(8, $pace->limit());
    }

    /**
     * A short step of the first climb that meets small files on a slow share does not double the
     * reads. These are the first three steps of a share held to 20 MB a second on lab guest 955:
     * two at 2 reads, and a step of one second at 4 that met small files and finished 86 files a
     * second against 15 while it read fewer bytes. Taken as a gain, it led Automatic to settle at
     * 4 where every number read the same. It measures 2 again in a long step instead.
     */
    public function testAShortStepOfSmallFilesOnASlowShareDoesNotDoubleTheReads(): void
    {
        $pace = new MediaInfoReadPace(8, true);

        foreach ([[1.0, 56.8, 9.29], [2.7, 15.1, 15.73], [1.0, 85.8, 10.86]] as [$seconds, $filesASecond, $megabytesASecond]) {
            $this->measureStepOf($pace, $seconds, (int) round($filesASecond * $seconds), $megabytesASecond);
        }

        self::assertFalse($pace->hasSettled());
        self::assertSame(2, $pace->limit(), 'The step at 4 reads passed for a gain.');
    }

    /**
     * Once a doubled number is not clearly faster the climb goes back to one read at a time
     * from the best, so storage that gains with each read up to 5 and loses a tenth with each
     * read past that, as reads that compete for it do, settles at 5.
     */
    public function testAfterADoubledNumberIsNotFasterItAddsOneReadAtATime(): void
    {
        $pace = new MediaInfoReadPace(8, true);

        for ($step = 0; $step < 60 && !$pace->hasSettled(); $step++) {
            $reads = $pace->limit();
            $rate = 1000.0 * min($reads, 5) * 0.9 ** max(0, $reads - 5);
            $this->measureOneStep($pace, $rate, (int) round($rate / 10.0));
        }

        self::assertTrue($pace->hasSettled());
        self::assertSame(5, $pace->limit());
    }

    /**
     * A slowdown that passes, as when another program takes the storage for half a minute,
     * starts the search again, which can settle lower while the slowdown lasts. Automatic then
     * measures more reads again after 4 settled steps rather than 16, so it is back where it was
     * soon after the storage is. On guest 738 it kept 3 reads for the last 53 s of a scan that
     * had settled at 4, and the MediaInfo step took 110.7 s against 77 to 81 s without the slowdown.
     */
    public function testAfterASlowdownThatPassesItIsBackWithinAFewSteps(): void
    {
        $pace = new MediaInfoReadPace(4, true);
        for ($step = 0; $step < 20 && !$pace->hasSettled(); $step++) {
            $this->measureOneStep($pace, 500.0 * $pace->limit());
        }
        self::assertSame(4, $pace->limit());

        // Two slow steps at 4, and while it searches 3 reads are the faster, then the storage is fast again.
        $slowSteps = 0;
        for ($step = 0; $step < 20 && ($slowSteps < 2 || !$pace->hasSettled()); $step++) {
            $limit = $pace->limit();
            $this->measureOneStep($pace, $limit === 4 ? 600.0 : 500.0 * $limit);
            $slowSteps += $limit === 4 ? 1 : 0;
        }
        self::assertSame(3, $pace->limit(), 'It settled lower while the slowdown lasted.');

        $steps = 0;
        while (!($pace->limit() === 4 && $pace->hasSettled()) && $steps < 40) {
            $this->measureOneStep($pace, 500.0 * $pace->limit());
            $steps++;
        }

        self::assertSame(4, $pace->limit());
        self::assertLessThanOrEqual(SettingsRegistry::MEDIAINFO_READS_AUTO_LOOK_AGAIN_AFTER_SLOWDOWN_STEPS + 1, $steps);
    }

    /**
     * A pace settled below its ceiling that slows starts its search again without doubling its
     * reads, because more reads on a share that slowed load it more while the step at the doubled
     * number is measured. Doubling stays for a pace that quickened, as on the next library on a
     * faster drive. Settled at 4 of 8, the search after two slow steps measured 8 reads first,
     * one step more than it took before the climb doubled, and the heaviest.
     */
    public function testASlowdownBelowTheCeilingDoesNotDoubleTheReads(): void
    {
        $pace = new MediaInfoReadPace(8, true);
        for ($step = 0; $step < 30 && !$pace->hasSettled(); $step++) {
            $this->measureOneStep($pace, 500.0 * min($pace->limit(), 4));
        }
        self::assertTrue($pace->hasSettled());
        self::assertSame(4, $pace->limit());

        $this->measureOneStep($pace, 300.0);
        $this->measureOneStep($pace, 300.0);

        self::assertFalse($pace->hasSettled(), 'Two slow steps start the search again.');
        self::assertLessThanOrEqual(5, $pace->limit(), 'The search after a slowdown measures one more at most.');
    }

    /**
     * Storage that gains 4 percent with each read added never shows a clear gain from one more,
     * and shows one from two more, so Automatic climbs it two at a time.
     */
    public function testItClimbsStorageThatGainsALittleWithEachReadTwoAtATime(): void
    {
        $pace = new MediaInfoReadPace(8, true);

        for ($step = 0; $step < 40 && !$pace->hasSettled(); $step++) {
            $this->measureOneStep($pace, 1000.0 * 1.04 ** $pace->limit());
        }

        self::assertSame(NameMark::fromStars('Automatic reads MediaInfo from 8 files at once, which is the most that *Automatic* allows on this computer.'), $pace->summary());
    }

    /**
     * A settled pace measures more reads again after a number of steps that doubles. While
     * nothing is faster it comes back each time, and once more reads are faster it climbs.
     */
    public function testASettledPaceMeasuresMoreReadsAgainLessAndLessOften(): void
    {
        $pace = new MediaInfoReadPace(8, true);
        for ($step = 0; $step < 10 && !$pace->hasSettled(); $step++) {
            $this->measureOneStep($pace, 1000.0);
        }
        self::assertSame(2, $pace->limit());
        self::assertNotNull($pace->takeNews());

        $settledSteps = [];
        for ($look = 0; $look < 2; $look++) {
            $steps = 0;
            while ($pace->hasSettled()) {
                $this->measureOneStep($pace, 1000.0);
                $steps++;
            }
            $settledSteps[] = $steps;
            while (!$pace->hasSettled()) {
                self::assertContains($pace->limit(), [3, 4, 1], 'A look measures one and two more, and one fewer.');
                $this->measureOneStep($pace, 1000.0);
            }
            self::assertSame(2, $pace->limit());
        }
        self::assertSame(
            [SettingsRegistry::MEDIAINFO_READS_AUTO_LOOK_AGAIN_STEPS, 2 * SettingsRegistry::MEDIAINFO_READS_AUTO_LOOK_AGAIN_STEPS],
            $settledSteps,
        );
        self::assertNull($pace->takeNews());

        for ($step = 0; $step < 200 && !($pace->limit() === 8 && $pace->hasSettled()); $step++) {
            $this->measureOneStep($pace, 500.0 * $pace->limit());
        }

        self::assertSame(8, $pace->limit());
        self::assertTrue($pace->hasSettled());
    }

    /** Where only files are counted, a settled pace is not measured again and two more are never tried. */
    public function testAPaceCountedInFilesNeverMeasuresTwoMoreOrLooksAgain(): void
    {
        $pace = new MediaInfoReadPace(8, false);
        $limits = [];

        for ($step = 0; $step < 60; $step++) {
            $this->measureOneStep($pace, 1000.0);
            $limits[] = $pace->limit();
        }

        self::assertTrue($pace->hasSettled());
        self::assertSame(2, $pace->limit());
        self::assertSame(3, max($limits));
    }

    /**
     * The figures of a lab disk held to 100 reads a second, read at Fast: every number of
     * reads delivers the same, a step finishes 3.6 to 18 files a second by the files that come
     * up, and each file more a second costs 0.11 MB a second of reading. With 2 MB counted for
     * each file the steps with many small files passed for a gain and Automatic climbed to 8.
     * It learns the 0.11 MB from the first two steps, and stays at 2.
     */
    public function testAStretchOfSmallFilesOnASlowDiskDoesNotPassForAFasterNumber(): void
    {
        $pace = new MediaInfoReadPace(8, true);
        $filesASecond = [3.6, 9.5, 14.3, 5.7, 17.3, 4.8, 18.0, 6.1, 11.0, 3.9, 16.2, 7.7];
        $limits = [];

        for ($step = 0; $step < 60; $step++) {
            $files = $filesASecond[$step % count($filesASecond)];
            $this->measureOneStep($pace, 12.2 - 0.11 * $files, (int) round($files * 10.0));
            $limits[] = $pace->limit();
        }

        self::assertTrue($pace->hasSettled());
        self::assertSame(2, $pace->limit());
        self::assertLessThanOrEqual(4, max($limits));
        self::assertStringStartsWith('Automatic reads MediaInfo from 2 files at once, because neither 3 or 4 at once nor 1 at a time', (string) $pace->takeNews());
    }

    /**
     * Lets one whole step be measured at the number in use, at `$megabytesASecond`.
     *
     * The files that end before the step starts are the reads the number before left running.
     */
    private function measureOneStep(MediaInfoReadPace $pace, float $megabytesASecond, int $files = 200): void
    {
        $this->clock += 1.0;
        $this->files += 20;
        $pace->observe($this->clock, $pace->limit(), $this->files, $this->bytes);
        $this->clock += 10.0;
        $this->files += $files;
        $this->bytes += (int) ($megabytesASecond * 10.0 * self::MB);
        $pace->observe($this->clock, $pace->limit(), $this->files, $this->bytes);
    }

    /**
     * Has `$pace` measure one step of `$seconds` at its limit, in which `$files` files end and the
     * reads ask for `$megabytesASecond` MB a second, after the files the number before left running.
     */
    private function measureStepOf(MediaInfoReadPace $pace, float $seconds, int $files, float $megabytesASecond): void
    {
        $this->clock += 1.0;
        $this->files += 20;
        $pace->observe($this->clock, $pace->limit(), $this->files, $this->bytes);
        $this->clock += $seconds;
        $this->files += $files;
        $this->bytes += (int) ($megabytesASecond * $seconds * self::MB);
        $pace->observe($this->clock, $pace->limit(), $this->files, $this->bytes);
    }

    /**
     * Runs the model for `$seconds` and returns the limit at each tick.
     *
     * @param \Closure(): int $nextSize The bytes the next file's read asks for.
     * @param callable(int): array{float, float} $model Bytes a second shared by the reads, and seconds to open a file, for a number of reads at once.
     * @return non-empty-list<int>
     */
    private function simulate(MediaInfoReadPace $pace, float $seconds, \Closure $nextSize, callable $model, float $from = 0.0, bool $untilSettled = false): array
    {
        /** @var list<array{float, float, int}> $reads Each read's seconds left to open, bytes left, and bytes in all. */
        $reads = [];
        $ended = 0;
        $bytesOfEnded = 0;
        $limits = [];
        for ($now = $from; $now < $from + $seconds; $now += self::TICK) {
            while (count($reads) < $pace->limit()) {
                $size = $nextSize();
                $reads[] = [-1.0, (float) $size, $size];
            }
            $bytes = $bytesOfEnded;
            foreach ($reads as [, $left, $size]) {
                $bytes += $size - (int) $left;
            }
            $pace->observe($now, count($reads), $ended, $bytes);
            $limits[] = $pace->limit();
            if ($untilSettled && $pace->hasSettled()) {
                break;
            }

            [$throughput, $open] = $model(count($reads));
            $share = $throughput / count($reads) * self::TICK;
            foreach ($reads as $key => [$opening, $left, $size]) {
                $opening = $opening < 0.0 ? $open : $opening;
                if ($opening > 0.0) {
                    $reads[$key] = [max(0.0, $opening - self::TICK), $left, $size];
                    continue;
                }
                $left -= $share;
                if ($left <= 0.0) {
                    unset($reads[$key]);
                    $ended++;
                    $bytesOfEnded += $size;
                    continue;
                }
                $reads[$key] = [0.0, $left, $size];
            }
            $reads = array_values($reads);
        }

        if ($limits === []) {
            self::fail('The simulation ran no step.');
        }

        return $limits;
    }

    /** @return array{float, float} */
    private static function spinningFast(int $reads): array
    {
        return [150.0 * self::MB, self::SPINNING_FAST_OPEN[$reads]];
    }

    /** @return array{float, float} */
    private static function spinningStandard(int $reads): array
    {
        return [self::SPINNING_STANDARD_MB[$reads] * (float) self::MB, 0.012];
    }

    /** Fast reads: about 0.3 MB each, and now and then a few MB. */
    private static function fastSizes(int $seed): \Closure
    {
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));

        return static fn(): int => $random->getInt(1, 20) === 1
            ? $random->getInt(2 * self::MB, 6 * self::MB)
            : $random->getInt(150_000, 450_000);
    }

    /**
     * Standard reads as measured on 120 files: a season of 8 to 26 files shares its number of
     * subtitle tracks, and with it a size of about 6, 32, 100, 320, or 640 MB.
     */
    private static function standardSizes(int $seed): \Closure
    {
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $left = 0;
        $median = 0;

        return static function () use ($random, &$left, &$median): int {
            if ($left === 0) {
                $left = $random->getInt(8, 26);
                $draw = $random->getInt(1, 120);
                $median = match (true) {
                    $draw <= 14 => 6,
                    $draw <= 70 => 32,
                    $draw <= 93 => 100,
                    $draw <= 115 => 320,
                    default => 640,
                };
            }
            $left--;

            return (int) ($median * self::MB * $random->getInt(70, 140) / 100);
        };
    }

    /**
     * The share of the run spent at `$number` reads at once.
     *
     * @param non-empty-list<int> $limits
     */
    private static function shareAt(array $limits, int $number): float
    {
        return count(array_keys($limits, $number, true)) / count($limits);
    }

    /**
     * The time the pool spends checking its next files, in which no read can start, is left out
     * of the step, so a slow share's checks do not read as a slow number of reads. Without it a
     * step of 120 files in 4 s with 2 s of checking read as 20 files a second, not 30.
     */
    public function testTheTimeTheNextFilesAreMadeReadyIsLeftOutOfTheStep(): void
    {
        $pace = new MediaInfoReadPace(4, false);
        $limit = $pace->limit();
        $pace->observe(100.0, $limit, 50, 0);
        $pace->pause(2.0);

        $line = $pace->observe(106.0, $limit, 170, 0);

        self::assertNotNull($line);
        self::assertStringContainsString('30.0 files a second', $line);
    }
}
