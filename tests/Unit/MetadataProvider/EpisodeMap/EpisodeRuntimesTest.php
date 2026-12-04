<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeMap;

use App\MetadataProvider\EpisodeMap\EpisodeRuntimes;
use PHPUnit\Framework\TestCase;

/**
 * The sorted list of the provider's runtimes that counts the episodes as long as a file. It counts
 * what holding every runtime against the file counts, at the edges of the range too, which the
 * last tests hold over many made-up lists.
 */
final class EpisodeRuntimesTest extends TestCase
{
    public function testItCountsTheRuntimesWithinNinetySecondsOrATwentieth(): void
    {
        $runtimes = new EpisodeRuntimes([1320.0, 1320.0, 1410.0, 1411.0, 2640.0, 2700.0, null, 0.0, -5.0]);

        self::assertSame(6, $runtimes->timed(), 'A runtime that is missing, zero, or below zero is not one.');
        self::assertSame(3, $runtimes->alike(1320.0), 'Ninety seconds either way: 1320 twice and 1410.');
        self::assertSame(2, $runtimes->alike(2700.0), 'A twentieth of 2,700 is 135 seconds, which 2,640 lies within.');
        self::assertSame(0, $runtimes->alike(60.0));
    }

    public function testAnEmptyListCountsNothing(): void
    {
        $runtimes = new EpisodeRuntimes([]);

        self::assertSame(0, $runtimes->timed());
        self::assertSame(0, $runtimes->alike(1320.0));
    }

    public function testAnInfiniteRuntimeIsAsLongAsEveryFiniteFile(): void
    {
        $runtimes = new EpisodeRuntimes([INF, 1320.0, NAN]);

        self::assertSame(2, $runtimes->timed(), 'A runtime that is not a number is not one.');
        self::assertSame(2, $runtimes->alike(1320.0));
        self::assertSame(1, $runtimes->alike(50000.0));
        self::assertSame(self::holdEveryRuntime([INF, 1320.0, NAN], INF), $runtimes->alike(INF));
        self::assertSame(self::holdEveryRuntime([INF, 1320.0, NAN], NAN), $runtimes->alike(NAN));
    }

    /**
     * The merge gate runs PHPUnit with opcache on, and opcache's optimizer once turned the test
     * "not above zero" into "at or below zero", which a runtime that is not a number passes. This
     * counts the same list in a PHP process with opcache on, so a plain run that has it off still
     * sees what the gate sees.
     */
    public function testARuntimeThatIsNotANumberIsNoRuntimeWithOpcacheOn(): void
    {
        $code = 'require ' . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . ';'
            . ' echo (new App\MetadataProvider\EpisodeMap\EpisodeRuntimes([INF, 1320.0, NAN, -NAN, 0.0]))->timed();';
        $process = proc_open(
            [PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(0, proc_close($process), (string) $stderr);
        self::assertSame('2', $stdout, 'Only the infinite runtime and 1320 are runtimes.');
    }

    /** Runtimes that lie exactly on, or a hair inside or outside, each end of a file's range. */
    public function testTheEdgesOfTheRangeCountAsHoldingEveryRuntimeCounts(): void
    {
        foreach ([0.5, 20.0, 1320.0, 1800.0, 1890.0, 1890.5, 2640.0, 7200.0, 86400.0, 1e7, 2e12] as $seconds) {
            $edges = [];
            foreach ([$seconds - 90.0, $seconds + 90.0, $seconds / 1.05, $seconds / 0.95, $seconds - 89.0, $seconds + 89.0, $seconds / 1.05 + 1.0, $seconds / 0.95 - 1.0] as $edge) {
                foreach ([-1e-9, -1e-15, 0.0, 1e-15, 1e-9] as $nudge) {
                    $edges[] = $edge + $nudge * max(1.0, abs($edge));
                    $edges[] = $edge + $nudge;
                }
            }
            $edges[] = $seconds;

            self::assertSame(self::holdEveryRuntime($edges, $seconds), (new EpisodeRuntimes($edges))->alike($seconds), (string) $seconds);
        }
    }

    /** Lists of runtimes in whole minutes, as the providers give them, and in odd seconds, with repeats. */
    public function testTheListCountsWhatHoldingEveryRuntimeCounts(): void
    {
        mt_srand(20261129);
        for ($round = 0; $round < 300; $round++) {
            $durations = [];
            $count = mt_rand(0, 60);
            for ($i = 0; $i < $count; $i++) {
                $durations[] = match (mt_rand(0, 4)) {
                    0 => null,
                    1 => 60.0 * mt_rand(0, 120),
                    2 => mt_rand(-100, 9000000) / 1000,
                    3 => (float) mt_rand(1, 300),
                    default => 1320.0,
                };
            }
            $runtimes = new EpisodeRuntimes($durations);
            for ($file = 0; $file < 25; $file++) {
                $seconds = mt_rand(0, 1) === 0 ? 60.0 * mt_rand(1, 120) + mt_rand(-95, 95) : mt_rand(1, 9000000) / 1000;

                self::assertSame(self::holdEveryRuntime($durations, $seconds), $runtimes->alike($seconds), json_encode([$durations, $seconds], JSON_THROW_ON_ERROR));
            }
        }
    }

    /**
     * The count as the matcher made it before the list, by holding every runtime against the file.
     *
     * @param list<float|null> $durations
     */
    private static function holdEveryRuntime(array $durations, float $seconds): int
    {
        $same = 0;
        foreach ($durations as $duration) {
            if ($duration !== null && $duration > 0) {
                $same += EpisodeRuntimes::same($seconds, $duration) ? 1 : 0;
            }
        }

        return $same;
    }
}
