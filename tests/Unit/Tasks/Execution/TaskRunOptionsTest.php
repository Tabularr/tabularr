<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Execution\TaskRunOptions;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see TaskRunOptions}. The per-run holder for a job's merged options.
 *
 * Pinned: initialize() fully replaces prior state (so a reused worker cannot leak one job's
 * options into the next), get() distinguishes an absent key from a false value via its
 * per-read default, and getStringList() lowercases/trims/drops-blank and falls back to the
 * given default only when the cleaned list is empty.
 */
final class TaskRunOptionsTest extends TestCase
{
    public function testFallbackListsKeepEveryValueAndExplicitNullClearsAList(): void
    {
        $options = new TaskRunOptions();
        $fallback = ['en', 'fr'];
        self::assertSame($fallback, $options->getStringList('missing', $fallback));
        self::assertSame($fallback, $options->getList('missing', $fallback));
        $options->initialize(['list' => null, 'number' => 42]);
        self::assertSame([], $options->getList('list', $fallback));
        self::assertSame(['42'], $options->getList('number', $fallback));
    }

    public function testAllIsEmptyBeforeSeeding(): void
    {
        self::assertSame([], (new TaskRunOptions())->all());
    }

    public function testInitializeFullyReplacesPriorState(): void
    {
        $opts = new TaskRunOptions();
        $opts->initialize(['a' => 1, 'b' => 2]);
        $opts->initialize(['c' => 3]);

        // The second run's options are all that remain. No leak from the first.
        self::assertSame(['c' => 3], $opts->all());
    }

    public function testGetReturnsSeededValue(): void
    {
        $opts = new TaskRunOptions();
        $opts->initialize(['depth' => 4]);

        self::assertSame(4, $opts->get('depth'));
    }

    public function testGetFallsBackToDefaultOnlyForAbsentKeys(): void
    {
        $opts = new TaskRunOptions();
        $opts->initialize(['flag' => false]);

        // A present false must survive. Absent and false are different.
        self::assertFalse($opts->get('flag', true));
        // A genuinely absent key takes the default.
        self::assertTrue($opts->get('missing', true));
    }

    public function testGetStringListLowercasesTrimsAndDropsBlanks(): void
    {
        $opts = new TaskRunOptions();
        $opts->initialize(['langs' => ['EN', '  FR ', '', 'de']]);

        self::assertSame(['en', 'fr', 'de'], $opts->getStringList('langs', ['xx']));
    }

    public function testGetStringListStringifiesScalarsAndDropsNonScalars(): void
    {
        $opts = new TaskRunOptions();
        $opts->initialize(['exts' => [42, ['nested'], 'MKV']]);

        // 42 to "42", the array is dropped, MKV lowercased.
        self::assertSame(['42', 'mkv'], $opts->getStringList('exts', ['fallback']));
    }

    public function testGetStringListFallsBackWhenCleanedListIsEmpty(): void
    {
        $opts = new TaskRunOptions();
        // Whitespace-only entries clean to nothing to the narrowing falls back to the default.
        $opts->initialize(['langs' => ['   ', '']]);

        self::assertSame(['eng'], $opts->getStringList('langs', ['eng']));
    }

    public function testGetStringListFallsBackWhenKeyIsAbsentOrNotAList(): void
    {
        $opts = new TaskRunOptions();
        $opts->initialize(['langs' => 'en']); // a scalar, not a list

        self::assertSame(['def'], $opts->getStringList('langs', ['def']));
        self::assertSame(['def'], $opts->getStringList('missing', ['def']));
    }

    // getList

    public function testGetListKeepsAnExplicitlyClearedList(): void
    {
        $opts = new TaskRunOptions();
        $opts->initialize(['levels' => []]);

        self::assertSame([], $opts->getList('levels', ['4.1']), 'cleared means cleared, not the default');
    }

    public function testGetListFallsBackOnlyWhenTheKeyIsAbsent(): void
    {
        self::assertSame(['4.1'], (new TaskRunOptions())->getList('levels', ['4.1']));
    }

    public function testGetListSplitsACommaStringAndDropsBlanks(): void
    {
        $opts = new TaskRunOptions();
        $opts->initialize(['titles' => ' TBA , ,TBD ']);

        self::assertSame(['tba', 'tbd'], $opts->getList('titles', []));
    }

    public function testGetListCanKeepTheCase(): void
    {
        $opts = new TaskRunOptions();
        $opts->initialize(['layouts' => ['L R C Cb Lb Rb', 42]]);

        self::assertSame(['L R C Cb Lb Rb', '42'], $opts->getList('layouts', [], false));
    }
}
