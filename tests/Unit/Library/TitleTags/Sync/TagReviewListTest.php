<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Library\TitleTags\Sync\TagReviewList;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncPlanRow;
use App\Library\TitleTags\Sync\TagSyncSettings;
use App\Library\TitleTags\Sync\TagSyncSkipReason;
use PHPUnit\Framework\TestCase;

/** The list keeps its rows and its failed connections apart. */
final class TagReviewListTest extends TestCase
{
    public function testRowsAndFailuresAreKeptApart(): void
    {
        $sonarr = TagSyncConnection::fromRow(['id' => 1, 'name' => 'Sonarr A', 'type' => 'sonarr'], TagSyncSettings::defaults(1));
        $plex = TagSyncConnection::fromRow(['id' => 4, 'name' => 'Plex Main', 'type' => 'plex'], TagSyncSettings::defaults(4));
        $row = TagSyncPlanRow::skip('7', 'kids', 1, TagSyncSkipReason::Skipped);

        $list = new TagReviewList([['connection' => $sonarr, 'row' => $row]], [['connection' => $plex, 'message' => 'Plex did not answer.']]);

        self::assertSame($row, $list->items[0]['row']);
        self::assertSame('Plex Main', $list->failures[0]['connection']->name);
        self::assertSame('Plex did not answer.', $list->failures[0]['message']);
    }
}
