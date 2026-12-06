<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\FieldName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FieldNameTest extends TestCase
{
    /** @return iterable<string, array{list<string>, string}> */
    public static function names(): iterable
    {
        yield 'group and field' => [['Video', 'Width'], 'Video Width'];
        yield 'with a track' => [['Audio', 'Track 2', 'Language'], 'Audio Track 2 Language'];
        yield 'a field that repeats its group' => [['File', 'File Size'], 'File Size'];
        yield 'a calculated group' => [['Calc: Title', 'Title Avg Size'], 'Calc: Title Avg Size'];
        yield 'the same word in another case' => [['File', 'file size'], 'File size'];
        yield 'an empty group' => [['', 'Kind'], 'Kind'];
        yield 'only a group' => [['Title', ''], 'Title'];
        yield 'a word that only starts alike' => [['File', 'Filename'], 'File Filename'];
    }

    /** @param list<string> $parts */
    #[DataProvider('names')]
    public function testThePartsReadAsOneName(array $parts, string $expected): void
    {
        self::assertSame($expected, FieldName::of(...$parts));
    }
}
