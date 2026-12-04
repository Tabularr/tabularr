<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\FileNameDiff;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Unicode names and boundary tails preserve the complete rename and its run kinds. */
final class FileNameDiffMutationTest extends TestCase
{
    /** Unicode tails use character counts at the visibility limit. */
    #[DataProvider('tailLengths')]
    public function testTheTailLimitCountsCharacters(int $length, bool $kept): void
    {
        $tail = ' - ' . str_repeat('é', $length - 3);
        $segments = [['kind' => 'same', 'text' => '日本語' . $tail]];
        self::assertSame(
            $kept ? ['head' => [['kind' => 'same', 'text' => '日本語']], 'tail' => [['kind' => 'same', 'text' => $tail]]]
                : ['head' => $segments, 'tail' => []],
            FileNameDiff::split($segments),
        );
    }

    /** @return iterable<string, array{int, bool}> */
    public static function tailLengths(): iterable
    {
        yield 'below cap' => [89, true];
        yield 'at cap' => [90, true];
        yield 'above cap' => [91, false];
    }

    /** Tail boundaries preserve offsets across preceding Unicode runs. */
    public function testTheBoundarySplitsAUnicodeRunAfterEarlierRuns(): void
    {
        self::assertSame([
            'head' => [['kind' => 'same', 'text' => '日本'], ['kind' => 'same', 'text' => '語']],
            'tail' => [['kind' => 'same', 'text' => ' - 終幕.mkv']],
        ], FileNameDiff::split([
            ['kind' => 'same', 'text' => '日本'], ['kind' => 'same', 'text' => '語 - 終幕.mkv'],
        ]));
    }

    /** Ungrouped changes preserve the unchanged head and changed tail. */
    public function testChangesWithoutAGroupKeepTheirOwnTailAndKinds(): void
    {
        self::assertSame([
            'head' => [['kind' => 'same', 'text' => '日本.']],
            'tail' => [['kind' => 'removed', 'text' => '旧'], ['kind' => 'added', 'text' => '新'], ['kind' => 'same', 'text' => '.mkv']],
        ], FileNameDiff::split(FileNameDiff::segments('日本.旧.mkv', '日本.新.mkv')));
    }

    /** Empty names preserve the remaining change runs. */
    public function testAnEmptyOldNameAndADeletionRetainTheirRuns(): void
    {
        self::assertSame([], FileNameDiff::segments(''));
        self::assertSame([['kind' => 'added', 'text' => '新.mkv']], FileNameDiff::segments('', '新.mkv'));
        self::assertSame([
            ['kind' => 'same', 'text' => 'Show'], ['kind' => 'removed', 'text' => '.en'], ['kind' => 'same', 'text' => '.srt'],
        ], FileNameDiff::segments('Show.en.srt', 'Show.srt'));
    }

    /** Rename runs reconstruct both inputs without losing characters. */
    public function testEveryRenameReconstructsBothOriginalNames(): void
    {
        foreach ([['aa.bb.cc', 'bb.aa.cc'], ['é.旧.名.mkv', '新.é.名.mkv'], ['a..b', 'a.b'],
            ['Movie - [A][B] - Old.mkv', 'Movie - [B][C] - New.mkv'], ['.a.', '.b.'],
            ['Show - [A] Tail.mkv', 'Show - [A] New.mkv']] as [$old, $new]) {
            $segments = FileNameDiff::segments($old, $new);
            $restoredOld = '';
            $restoredNew = '';
            foreach ($segments as $segment) {
                if ($segment['kind'] !== FileNameDiff::ADDED) {
                    $restoredOld .= $segment['text'];
                }
                if ($segment['kind'] !== FileNameDiff::REMOVED) {
                    $restoredNew .= $segment['text'];
                }
            }
            self::assertSame($old, $restoredOld);
            self::assertSame($new, $restoredNew);
        }
    }
}
