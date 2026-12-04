<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\RuntimeSteps\R85TableChangeCounts;
use App\Core\Database\Migration\Steps\V279TableChangeCounts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V279TableChangeCounts.php
 *
 * V279 and R85 count the tables they shipped with, from lists of their own, so a table added to
 * `TableChangeCounts` later never changes what either step does on the next upgrade, as
 * docs/DATABASE.md "Schema and migrations" requires of every step.
 */
final class V279TableChangeCountsTest extends TestCase
{
    /** @return iterable<string, array{class-string, string}> */
    public static function steps(): iterable
    {
        yield 'V279' => [V279TableChangeCounts::class, 'TableChangeCounts::MAIN'];
        yield 'R85' => [R85TableChangeCounts::class, 'TableChangeCounts::RUNTIME'];
    }

    /** @param class-string $step */
    #[DataProvider('steps')]
    public function testTheStepNamesItsOwnTables(string $step, string $liveList): void
    {
        $file = (new \ReflectionClass($step))->getFileName();
        self::assertIsString($file);
        $source = (string) file_get_contents($file);

        self::assertStringNotContainsString($liveList, $source, 'The step reads the live list of watched tables.');
        self::assertStringContainsString('private const array TABLES', $source);
    }
}
