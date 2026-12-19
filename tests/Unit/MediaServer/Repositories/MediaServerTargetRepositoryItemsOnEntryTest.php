<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Repositories;

use PHPUnit\Framework\TestCase;
use Tests\Support\MediaServerSatelliteDatabase;

/**
 * A media server's leaf that names no episode of its file takes the file's only episode when no
 * other set of episodes holds that episode. Each copy of an episode has a line of versions, an
 * item, of its own, so the copies of one set count once.
 */
final class MediaServerTargetRepositoryItemsOnEntryTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private const string NOW = '2026-07-10 00:00:00';

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $this->seedTitleChain(1, '/media/Show', '/media/Show/S01E01.mkv');
        $this->db()->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 2, '" . self::NOW . "', '" . self::NOW . "')");
        $this->db()->exec("UPDATE media_items SET kind = 'media' WHERE id = 1");
        $this->link(1, 1, 1);
    }

    public function testTwoCopiesOfOneEpisodeAreOneSetOnIt(): void
    {
        $this->link($this->item(), 1, 1);

        self::assertSame(1, $this->targets()->countItemsOnEntry(1));
    }

    /** Two files on one track number can be two songs, so a track's entry counts each item. */
    public function testTwoItemsOnATrackCountTwice(): void
    {
        $this->link($this->item(), 1, 1);

        self::assertSame(2, $this->targets()->countItemsOnEntry(1, false));
    }

    public function testAFileOfTwoEpisodesIsAnotherSetOnTheFirst(): void
    {
        $pair = $this->item();
        $this->link($pair, 1, 1);
        $this->link($pair, 2, 2);

        self::assertSame(2, $this->targets()->countItemsOnEntry(1));
    }

    private function item(): int
    {
        $this->db()->exec("INSERT INTO media_items (media_title_id, part_number, kind, created_at, updated_at) VALUES (1, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");

        return $this->db()->lastInsertRowID();
    }

    private function link(int $item, int $entry, int $position): void
    {
        $this->db()->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$entry}, {$item}, 1, {$position}, '" . self::NOW . "')");
    }
}
