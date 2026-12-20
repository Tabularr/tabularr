<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\PathNormalizer;
use App\Tasks\Batch\Processors\StoppedRunRecord;
use App\Web\Presenters\FinishedAfterStop;
use PHPUnit\Framework\TestCase;

/** The card of a stopped run that names the files Tabularr finished by itself. */
final class FinishedAfterStopTest extends TestCase
{
    public function testEachFileSaysWhatItIsCalledNow(): void
    {
        $card = FinishedAfterStop::of([StoppedRunRecord::LIST_KEY => [
            ['old_path' => '/s/E01.mkv', 'new_path' => '/s/E02.mkv'],
            ['old_path' => '/s/E03.mkv', 'new_path' => '/s/E03.mkv'],
            ['old_path' => '/s/E04.mkv'],
        ]]);

        self::assertSame([
            ['line' => 'E01.mkv is E02.mkv now', 'title' => PathNormalizer::forDisplay('/s/E02.mkv')],
            ['line' => 'E03.mkv has its old file name', 'title' => PathNormalizer::forDisplay('/s/E03.mkv')],
        ], $card->files);
        self::assertSame(0, $card->more);
    }

    public function testALongListIsCounted(): void
    {
        $files = array_map(static fn(int $number): array => ['old_path' => '/s/' . $number, 'new_path' => '/s/new ' . $number], range(1, 12));

        $card = FinishedAfterStop::of([StoppedRunRecord::LIST_KEY => $files]);

        self::assertSame([10, 2], [count($card->files), $card->more]);
    }

    public function testARunWithNothingToFinishNamesNoFile(): void
    {
        self::assertSame([], FinishedAfterStop::of([])->files);
    }
}
