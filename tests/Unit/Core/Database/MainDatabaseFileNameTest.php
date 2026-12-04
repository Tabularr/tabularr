<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\Cli\RunOptions;
use App\Core\Database\MainDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** {@see MainDatabase::fileName()} reads the `tabularr.db-file` define and nothing else. */
final class MainDatabaseFileNameTest extends TestCase
{
    /** @return iterable<string, array{list<string>, string}> */
    public static function defines(): iterable
    {
        yield 'no define' => [[], 'tabularr.db'];
        yield 'the define names a file' => [['tabularr.db-file=custom.db'], 'custom.db'];
        yield 'an empty value falls back' => [['tabularr.db-file='], 'tabularr.db'];
        yield 'surrounding space is trimmed' => [[' tabularr.db-file = spaced.db '], 'spaced.db'];
        yield 'the last one wins' => [['tabularr.db-file=first.db', 'tabularr.db-file=second.db'], 'second.db'];
        yield 'an equals sign belongs to the filename' => [['tabularr.db-file=custom=name.db'], 'custom=name.db'];
        yield 'other defines are ignored' => [['library.episode-range-pattern=/x/', 'tabularr.db-file'], 'tabularr.db'];
    }

    /** @param list<string> $defines */
    #[DataProvider('defines')]
    public function testTheFileNameComesFromTheDefine(array $defines, string $expected): void
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDefines')->willReturn($defines);

        self::assertSame($expected, MainDatabase::fileName($runOptions));
    }
}
