<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo;

use App\MediaInfo\MediaInfoParseSpeed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each stored value maps to one case and one mediainfo option, an unknown value reads as
 * mediainfo's default, and the detailed read is that default.
 */
final class MediaInfoParseSpeedTest extends TestCase
{
    /** @return iterable<string, array{string, MediaInfoParseSpeed, list<string>}> */
    public static function storedValues(): iterable
    {
        yield 'fast' => ['0', MediaInfoParseSpeed::Fast, ['--ParseSpeed=0']];
        yield 'standard adds nothing' => ['0.5', MediaInfoParseSpeed::Standard, []];
        yield 'a level mediainfo reads like its default' => ['0.3', MediaInfoParseSpeed::Standard, []];
        yield 'a full parse, which is not offered' => ['1', MediaInfoParseSpeed::Standard, []];
        yield 'padded' => [' 0 ', MediaInfoParseSpeed::Fast, ['--ParseSpeed=0']];
        yield 'unknown' => ['-1', MediaInfoParseSpeed::Standard, []];
        yield 'empty' => ['', MediaInfoParseSpeed::Standard, []];
    }

    /** @param list<string> $arguments */
    #[DataProvider('storedValues')]
    public function testAStoredValueReadsAsItsCaseAndOption(string $stored, MediaInfoParseSpeed $case, array $arguments): void
    {
        $speed = MediaInfoParseSpeed::fromStored($stored);

        self::assertSame([$case, $arguments], [$speed, $speed->arguments()]);
    }

    /** The setting's disclosure and the topic doc list the same fields, so neither drifts. */
    public function testTheDocTableListsEveryFieldTheDisclosureShows(): void
    {
        $lines = file(dirname(__DIR__, 3) . '/docs/MEDIAINFO_PARSE_SPEED.md', FILE_IGNORE_NEW_LINES) ?: [];
        $section = array_slice($lines, (int) array_search('## What Fast reads differently', $lines, true));
        $rows = [];
        foreach (array_slice($section, 1) as $line) {
            if (str_starts_with($line, '## ')) {
                break;
            }
            if (str_starts_with($line, '| ') && !str_starts_with($line, '| Track ')) {
                $rows[] = array_map(trim(...), explode('|', trim($line, '| ')));
            }
        }

        $expected = array_map(
            static fn(array $difference): array => [$difference['track'], $difference['field'], $difference['fast'], $difference['share']],
            MediaInfoParseSpeed::FAST_DIFFERENCES,
        );
        self::assertSame($expected, $rows);
    }

    public function testTheDetailedReadIsMediaInfosOwnDefault(): void
    {
        self::assertSame(MediaInfoParseSpeed::Standard, MediaInfoParseSpeed::detailed());
    }
}
