<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Remote;

use App\Library\TitleTags\Remote\ReadBackLabels;
use PHPUnit\Framework\TestCase;

/** What an answer changes, against what each item's row held when the read-back began. */
final class ReadBackLabelsTest extends TestCase
{
    public function testAnAnswerNamesOnlyTheRowsItChanges(): void
    {
        $labels = self::labels();
        foreach (range(1, 20) as $item) {
            $labels->add((string) $item, $item % 2 === 0 ? ['KIDS', 'Mine'] : ['Mine']);
        }

        self::assertSame(
            [2 => ['Kids' => false], 9 => ['Kids' => true, '77' => true]],
            $labels->changes([
                'Kids' => ['1' => false, '2' => false, '9' => true, '10' => true, 'no-row' => true],
                '77' => ['9' => true, '10' => false],
                'Not asked' => ['1' => true],
            ]),
        );
    }

    public function testEverySpellingGoesAndALabelIsAddedAsTheCatalogSpellsIt(): void
    {
        $labels = self::labels();
        $labels->add('1', ['kids', 'Mine', 'KIDS']);
        $labels->add('2', []);

        self::assertSame(['Mine'], $labels->after('1', ['kids', 'Mine', 'KIDS'], ['Kids' => false]));
        self::assertSame(['Kids', 'Family'], $labels->after('2', [], ['Kids' => true, '77' => true]));
    }

    public function testALabelChangedSinceTheReadBeganStays(): void
    {
        $labels = self::labels();
        $labels->add('1', ['Kids']);
        $labels->add('2', []);

        self::assertSame([], $labels->after('1', [], ['Kids' => true]));
        self::assertSame(['KIDS'], $labels->after('2', ['KIDS'], ['Kids' => false]));
    }

    private static function labels(): ReadBackLabels
    {
        return new ReadBackLabels(2, [
            'Kids' => ['spellings' => ['Kids' => true, 'kids' => true, 'KIDS' => true], 'label' => 'Kids'],
            '77' => ['spellings' => ['77' => true, 'Family' => true], 'label' => 'Family'],
        ]);
    }
}
