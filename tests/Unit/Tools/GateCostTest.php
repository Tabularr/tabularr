<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\Support\Gate\LandsInARepository;

require_once dirname(__DIR__, 3) . '/tools/gate/load.php';

/** What a landing cost, and the line that says it cost more than it usually does. */
final class GateCostTest extends TestCase
{
    use LandsInARepository;

    /**
     * The gate's own record of December 2026. The tests grew dearer on December 18, and from December
     * 19 to 23 only the use of the computer went up and down, between 19 and 31 of its 32 processors.
     */
    public function testTheRecordOfDecemberSetsItOffForTheTestsAndNeverForABusyComputer(): void
    {
        /** @var list<array{string, float, string}> $rows */
        $rows = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/gate-landings-2026-12.json'), true, flags: JSON_THROW_ON_ERROR);
        $history = array_map(static fn(array $row): array => ['at' => $row[0], 'result' => 'landed', 'seconds' => $row[1], 'processors' => $row[2]], $rows);
        $days = [];
        $plain = [];
        foreach ($history as $index => $entry) {
            $day = substr($entry['at'], 0, 10);
            if (\GateCost::says($entry, array_slice($history, 0, $index)) !== '') {
                $days[$day] = ($days[$day] ?? 0) + 1;
            }
            // The same without the use of the computer, which a busy one would set off.
            $before = array_map(self::coreMinutes(...), array_slice($history, max(0, $index - 50), min($index, 50)));
            sort($before);
            if (count($before) >= 10 && self::coreMinutes($entry) > 1.2 * $before[intdiv(count($before) - 1, 2)]) {
                $plain[$day] = true;
            }
        }

        self::assertSame(['2026-12-18'], array_keys($days));
        self::assertGreaterThan(5, $days['2026-12-18']);
        self::assertArrayHasKey('2026-12-20', $plain, 'the record holds a landing that a busy computer alone made dearer');
    }

    /** @param array{seconds: float, processors: string} $entry */
    private static function coreMinutes(array $entry): float
    {
        return (float) $entry['processors'] * $entry['seconds'] / 60;
    }

    public function testItNamesThePartThatGrewMost(): void
    {
        $usual = array_fill(0, 12, self::landed(200.0, ['slow classes' => 120.0, 'PHPStan' => 20.0, 'fast tests' => 40.0, 'the rest' => 20.0]));

        self::assertSame(
            'This landing cost 270 core-minutes where the last 12 usually cost 200, with what a busy computer adds taken out of both. What grew most is PHPStan, from 20.0 to 75.0.',
            \GateCost::says(self::landed(270.0, ['slow classes' => 135.0, 'PHPStan' => 75.0, 'fast tests' => 40.0, 'the rest' => 20.0]), $usual),
        );
        self::assertSame('', \GateCost::says(self::landed(239.0, ['slow classes' => 159.0]), $usual), 'less than a fifth more');
        self::assertSame('', \GateCost::says(['result' => 'rejected'] + self::landed(900.0, []), $usual), 'only a landing that ran to its end has a cost to compare');
        self::assertSame('', \GateCost::says(self::landed(900.0, []), array_slice($usual, 0, 9)), 'nine landings make nothing usual');
    }

    /** The same work costs more core-minutes on a computer that is busy, so that alone says nothing. */
    public function testWhatABusyComputerAddsIsTakenOut(): void
    {
        $usual = array_fill(0, 12, self::landed(200.0, ['slow classes' => 200.0], 0.625));

        self::assertSame('', \GateCost::says(self::landed(255.0, ['slow classes' => 255.0], 0.97), $usual));
        self::assertNotSame('', \GateCost::says(self::landed(255.0, ['slow classes' => 255.0], 0.625), $usual));
    }

    /** Windows alone counts what a landing and each of its programs used. */
    #[RequiresOperatingSystemFamily('Windows')]
    #[RequiresPhpExtension('ffi')]
    public function testTheLogAndStatusSayItAndTheHistoryKeepsTheParts(): void
    {
        for ($i = 0; $i < 10; $i++) {
            \GateFile::append($this->state('history.jsonl'), ['at' => '2026-12-01T00:00:00+00:00', 'branch' => 'earlier', 'seconds' => 60, 'text' => ''] + self::landed(0.001, ['slow classes' => 0.0, 'fast tests' => 0.0]));
        }
        $this->branch('dear', ['src/B.php' => "<?php\n"]);

        $result = $this->land('dear', '--no-verify');

        self::assertSame(0, $result['exit'], 'it rejects nobody. ' . $result['out']);
        $cost = \GateFile::tail($this->state('history.jsonl'), 1)[0]['cost'] ?? null;
        self::assertIsArray($cost);
        self::assertIsArray($cost['parts']);
        self::assertGreaterThan(0.0, $cost['core_minutes']);
        self::assertSame([], array_diff(['fast tests', 'PHPStan', 'the rest'], array_keys($cost['parts'])));
        self::assertEqualsWithDelta($cost['core_minutes'], array_sum($cost['parts']), 0.01);
        self::assertStringContainsString('gate: This landing cost ', $result['out']);
        self::assertStringContainsString("\nCost\n  This landing cost ", str_replace("\r", '', $this->gate('status')['out']));
    }

    /**
     * @param array<string,float> $parts
     * @return array<string,mixed>
     */
    private static function landed(float $coreMinutes, array $parts, float $busy = 0.5): array
    {
        return ['result' => 'landed', 'cost' => ['core_minutes' => $coreMinutes, 'busy' => $busy, 'parts' => $parts]];
    }
}
