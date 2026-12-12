<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\MetadataProvider\EpisodeRename\EpisodeRenameFile;
use App\MetadataProvider\EpisodeRename\EpisodeRenameState;
use App\MetadataProvider\EpisodeRename\SeriesRenamePlan;
use App\MetadataProvider\EpisodeRename\SeriesRenameStop;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\EpisodeRenameStopWords;
use PHPUnit\Framework\TestCase;

/**
 * The Files on Disk panel says in a whole sentence why Rename Files to Episode Order would leave a
 * series as it is, with the cause its run gives and no count, because the season table counts the
 * files.
 */
final class EpisodeRenameStopWordsTest extends TestCase
{
    public function testEachStopIsASentenceWithTheCauseTheRunGives(): void
    {
        $file = static fn(string $path, EpisodeRenameState $state): EpisodeRenameFile => new EpisodeRenameFile(1, $path, 1, [17], [1], $state, 1, [9]);
        $plan = self::plan(...);

        self::assertSame('', EpisodeRenameStopWords::of($plan(null)));
        self::assertSame(
            'Two files would both be S01E09 in this order.',
            EpisodeRenameStopWords::of($plan(SeriesRenameStop::files(EpisodeRenameState::Conflict), ['/a.mkv' => $file('/a.mkv', EpisodeRenameState::Conflict), '/b.mkv' => $file('/b.mkv', EpisodeRenameState::Conflict)])),
        );
        self::assertSame('This order has no episode for a file of this series.', EpisodeRenameStopWords::of($plan(SeriesRenameStop::files(EpisodeRenameState::NotHeld))));
        self::assertSame('Tabularr is not sure which episode a file of this series holds.', EpisodeRenameStopWords::of($plan(SeriesRenameStop::files(EpisodeRenameState::Review))));
        self::assertSame('Tabularr is not sure which episode a file of this series holds. ' . EpisodeOrderReviewRow::WHERE_TO_CHOOSE, EpisodeRenameStopWords::of($plan(SeriesRenameStop::files(EpisodeRenameState::Review)), EpisodeOrderReviewRow::WHERE_TO_CHOOSE), 'Where a server counts files as not known, the sentence names that count.');
        self::assertSame('Sonarr manages this series and would rename the files back to its own episode numbers.', EpisodeRenameStopWords::of($plan(SeriesRenameStop::namedBy('Sonarr'))));
        self::assertSame('The series has no such order.', EpisodeRenameStopWords::of($plan(SeriesRenameStop::withoutOrder('The series has no such order'))));
        foreach (EpisodeRenameState::cases() as $state) {
            $words = EpisodeRenameStopWords::of($plan(SeriesRenameStop::files($state)));
            self::assertMatchesRegularExpression('~^[A-Z][^0-9]*\.$~', $words, $state->name . ' says its cause in a sentence with no count.');
        }
    }

    /** @param array<string, EpisodeRenameFile> $files */
    private static function plan(?SeriesRenameStop $stop, array $files = []): SeriesRenamePlan
    {
        return new SeriesRenamePlan(1, 'Jellystone!', '/tv/Jellystone!', 'Aired', $stop, $files);
    }
}
