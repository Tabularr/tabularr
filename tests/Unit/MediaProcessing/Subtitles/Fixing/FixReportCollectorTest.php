<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\FixReportCollector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see FixReportCollector}. The per-run accumulator for cross-file report entries.
 *
 * Pinned: each add*() appends to its own buffer and leaks into no sibling, and sections() maps
 * each buffer to its frozen title in the report's order and drops whitespace-only bodies.
 */
final class FixReportCollectorTest extends TestCase
{
    /**
     * Each add*() method paired with the sections() title it feeds.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function bufferProvider(): array
    {
        return [
            'movedLinesUp'           => ['addMovedLinesUp', 'Moved Lines Up'],
            'tooManyCharsBreak'      => ['addTooManyCharsBreak', 'Too Many Characters In Break'],
            'tooFastCharPerSec'      => ['addTooFastCharPerSec', 'Too Fast'],
            'tooManyCharsForceSplit' => ['addTooManyCharsForceSplit', 'Too Many Characters'],
            'minRatioBreak'          => ['addMinRatioBreak', 'Too Unbalanced'],
            'overlapping'            => ['addOverlapping', 'Overlapping'],
            'durationTooLong'        => ['addDurationTooLong', 'Duration Too Long'],
            'unfixable'              => ['addUnfixable', 'Unfixable'],
        ];
    }

    /** The written buffer reads back exactly, and every other buffer is still empty. */
    #[DataProvider('bufferProvider')]
    public function testAddIsReadBackUnderItsOwnTitleAndNoOther(string $adder, string $title): void
    {
        $collector = new FixReportCollector();
        $collector->{$adder}('X');

        self::assertSame([$title => 'X'], $collector->sections());
    }

    #[DataProvider('bufferProvider')]
    public function testAddAppendsRatherThanReplaces(string $adder, string $title): void
    {
        $collector = new FixReportCollector();
        $collector->{$adder}('a');
        $collector->{$adder}('b');

        self::assertSame([$title => 'ab'], $collector->sections());
    }

    public function testSectionsDropsWhitespaceOnlyBodies(): void
    {
        $collector = new FixReportCollector();
        $collector->addOverlapping("  \n\t ");

        // A body that trims to empty is not a finding.
        self::assertSame([], $collector->sections());
    }

    public function testAFreshCollectorHasNoSections(): void
    {
        self::assertSame([], (new FixReportCollector())->sections());
    }

    public function testSectionsKeepsTheReportsDeclaredOrder(): void
    {
        // Written in a scrambled order; sections() must still emit the report's fixed order.
        $collector = new FixReportCollector();
        $collector->addMovedLinesUp('m');
        $collector->addDurationTooLong('d');
        $collector->addUnfixable('u');
        $collector->addOverlapping('o');

        self::assertSame(
            ['Duration Too Long', 'Overlapping', 'Moved Lines Up', 'Unfixable'],
            array_keys($collector->sections()),
        );
    }
}
