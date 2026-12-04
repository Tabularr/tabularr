<?php

declare(strict_types=1);

namespace Tests\Unit\Backup\SettingsBundle;

use App\Backup\SettingsBundle\ImportOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Import report flags reflect each independent result and required action. */
final class ImportOutcomeTest extends TestCase
{
    #[DataProvider('outcomes')]
    public function testIndependentOutcomesSetTheReportFlags(
        int $count,
        string $tags,
        bool $missingPath,
        bool $keyNeeded,
        bool $note,
        bool $off,
        bool $replaced,
        bool $landed,
        bool $attention,
    ): void {
        $outcome = new ImportOutcome(
            'Import report',
            [['label' => 'Settings', 'count' => 0], ['label' => 'Schedules', 'count' => $count]],
            $tags,
            $missingPath ? ['unmounted path'] : [],
            $keyNeeded ? ['Sonarr'] : [],
            [],
            $replaced ? ['Column preset "Mine"'] : [],
            $off ? ['Nightly scan: new schedule'] : [],
            $note ? ['Skipped setting'] : [],
            '',
            2,
        );

        self::assertSame($landed, $outcome->landedSomething());
        self::assertSame($attention, $outcome->needsAttention());
    }

    /** @return iterable<string, array{int, string, bool, bool, bool, bool, bool, bool, bool}> */
    public static function outcomes(): iterable
    {
        yield 'empty' => [0, '', false, false, false, false, false, false, false];
        yield 'positive count behind zero' => [2, '', false, false, false, false, false, true, false];
        yield 'negative count' => [-1, '', false, false, false, false, false, false, false];
        yield 'tags alone' => [0, 'Imported title tags', false, false, false, false, false, true, false];
        yield 'missing path alone' => [0, '', true, false, false, false, false, false, true];
        yield 'key needed alone' => [0, '', false, true, false, false, false, false, true];
        yield 'note alone' => [0, '', false, false, true, false, false, false, true];
        yield 'switched off alone' => [0, '', false, false, false, true, false, false, true];
        yield 'replaced preset alone' => [0, '', false, false, false, false, true, false, true];
    }
}
