<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\LongList;
use App\Web\Presenters\ViewEscape;
use PHPUnit\Framework\TestCase;

/** A long list is written as packed text, and `app/subtitle-step-rows` reads the same rows out of it. */
final class LongListTest extends TestCase
{
    public function testThePageReadsEveryRowAsTheViewWroteIt(): void
    {
        $rows = array_map(static fn(int $at): string => self::row($at, 'Cue ' . $at), range(0, 2999));

        $list = self::written($rows);

        self::assertStringStartsWith('<script type="text/plain" data-long-list="' . LongList::DIFF_ROWS . '" data-text=".words" data-wide="3 12">', $list);
        self::assertStringEndsWith('</script>', $list);
        self::assertSame(array_map(trim(...), $rows), self::read($list));
    }

    /** The rows arrive in pieces of any size, and a piece may end inside a tag. */
    public function testARowCutInTwoIsWhole(): void
    {
        $rows = array_map(static fn(int $at): string => self::row($at, str_repeat('word ', $at % 900)), range(0, 1200));

        self::assertSame(array_map(trim(...), $rows), self::read(self::written($rows, 7)));
    }

    public function testTheTagsThatRowsRepeatAreWrittenOnce(): void
    {
        $rows = array_map(static fn(int $at): string => self::row($at, 'Cue'), range(0, 2999));

        $list = self::written($rows);

        self::assertSame(1, substr_count($list, 'a-tag-of-every-row'));
        self::assertLessThan(strlen(implode('', $rows)) / 2, strlen($list));
    }

    /** A cue's own text can hold what ends a row, what stands before a tag's number, and the end of the script. */
    public function testTheTextOfACueIsNeverReadAsTheListsOwn(): void
    {
        $text = '</row> &~0; </script> <div> "quoted"';
        $rows = array_map(static fn(int $at): string => self::row($at, $text . $at), range(0, 999));

        $list = self::written($rows);

        self::assertSame(array_map(trim(...), $rows), self::read($list));
        self::assertSame(1, substr_count($list, '</script>'));
    }

    public function testAListOfNoRowsIsAnEmptyScript(): void
    {
        self::assertSame([], self::read(self::written([])));
    }

    public function testTheSizeOfARowIsTheLengthOfEachLineOfEachSide(): void
    {
        self::assertSame(' data-size="5 3|4"', LongList::size(['Hello', 'Né!'], ['Bye.']));
        self::assertSame(' data-size="|4"', LongList::size([], ['Bye.']));
    }

    public function testTheWidestRowsHoldTheLongestValueOfEachColumn(): void
    {
        self::assertSame([2, 1], LongList::widest([['1', 'a'], ['2', 'abc'], ['10', 'ab'], ['11', 'abc']]));
        self::assertSame([1], LongList::widest([['1', 'a'], ['10', 'abc']]));
        self::assertSame(['three'], LongList::longestLine(['one', 'three', 'two']));
        self::assertSame([''], LongList::longestLine([]));
    }

    private static function row(int $at, string $text): string
    {
        return '
            <div class="row" data-pos="' . $at . '">
                <span class="a-tag-of-every-row" title="It is long enough to be worth a number of its own">
                    <button type="button" class="btn" data-identity="' . $at . '">' . ViewEscape::escape($text) . '</button>
                </span>
            </div>';
    }

    /**
     * @param list<string> $rows
     * @param int<1, max>  $piece
     */
    private static function written(array $rows, int $piece = 1_000_000): string
    {
        $whole = implode('', array_map(static fn(string $row): string => $row . LongList::END, $rows));
        ob_start();
        LongList::begin(LongList::DIFF_ROWS, '.words', [3, 12]);
        foreach ($whole === '' ? [] : str_split($whole, $piece) as $part) {
            print $part;
        }
        LongList::end();

        return (string) ob_get_clean();
    }

    /**
     * The rows as the page reads them.
     *
     * @return list<string>
     */
    private static function read(string $list): array
    {
        self::assertSame(1, preg_match('/\A<script[^>]*>(.*)<\/script>\z/s', $list, $found));
        $tags = $rows = [];
        foreach (array_slice(explode(LongList::END, $found[1] ?? ''), 0, -1) as $html) {
            if (str_starts_with($html, LongList::TAG)) {
                array_push($tags, ...explode(LongList::TAG, substr($html, strlen(LongList::TAG))));
                continue;
            }
            $rows[] = trim((string) preg_replace_callback('/&~(\w+);/', static fn(array $match): string => $tags[(int) base_convert($match[1], 36, 10)], $html));
        }

        return $rows;
    }
}
