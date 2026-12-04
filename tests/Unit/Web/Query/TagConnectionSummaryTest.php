<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Library\TitleTags\Sync\TagSyncMode;
use App\Web\Query\TagConnectionSummary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks connection summaries for each sync mode and error outcome.
 */
final class TagConnectionSummaryTest extends TestCase
{
    #[DataProvider('stateProvider')]
    public function testASyncErrorAppearsWhileTheConnectionSyncsATag(TagSyncMode $mode, ?string $error, string $expected, int $links = 4): void
    {
        $summary = new TagConnectionSummary(2, 'Sonarr', 'sonarr', $mode, null, $error, 3, $links, null, null);

        self::assertSame($expected, $summary->state());
        self::assertSame($expected, TagConnectionSummary::stateOf($mode, $error, $links), 'The dialog and the card read one rule.');
        self::assertSame('tag', $summary->tagNoun());
    }

    /** @return iterable<string, array{0: TagSyncMode, 1: ?string, 2: string, 3?: int}> */
    public static function stateProvider(): iterable
    {
        yield 'off without error' => [TagSyncMode::Off, null, 'off'];
        yield 'off with empty error' => [TagSyncMode::Off, '', 'off'];
        yield 'off with an error of its linked tags' => [TagSyncMode::Off, 'Connection refused.', 'error'];
        yield 'off with an error and no link' => [TagSyncMode::Off, 'Connection refused.', 'off', 0];
        yield 'review with an error and no link' => [TagSyncMode::Review, 'Connection refused.', 'error', 0];
        yield 'review without error' => [TagSyncMode::Review, null, 'review'];
        yield 'review with empty error' => [TagSyncMode::Review, '', 'review'];
        yield 'review with error' => [TagSyncMode::Review, 'Connection refused.', 'error'];
        yield 'automatic without error' => [TagSyncMode::Automatic, null, 'automatic'];
        yield 'automatic with empty error' => [TagSyncMode::Automatic, '', 'automatic'];
        yield 'automatic with error' => [TagSyncMode::Automatic, 'Connection refused.', 'error'];
    }

    public function testPlexCardsUseLabelTerminology(): void
    {
        $summary = new TagConnectionSummary(4, 'Plex', 'plex', TagSyncMode::Off, null, null, 3, 4, null, null);

        self::assertSame('label', $summary->tagNoun());
    }
}
