<?php

declare(strict_types=1);

namespace Tests\Integration\Nfo;

use App\Nfo\Writing\NfoPlanKind;
use Tests\Support\NfoWriterDatabaseTest;

/**
 * A video named in absolute numbers, `Firefly (2002) - 076 - The Boxer.mkv` with no season folder, on Sonarr's
 * S00E01 of absolute number 76. Plex reads that name as season 1 episode 76 and reads no NFO file whose
 * numbers are others, so the file says S01E76 and the scan joins it back to S00E01.
 */
final class NfoAbsoluteEpisodesTest extends NfoWriterDatabaseTest
{
    public function testTheFileOfAVideoNamedInAbsoluteNumbersSaysTheNumbersOfItsName(): void
    {
        $this->sonarr();
        $this->insert('media_volumes', ['id' => 10, 'media_title_id' => 1, 'number' => 0]);
        $this->insert('media_entries', ['id' => 30, 'media_volume_id' => 10, 'media_title_id' => 1, 'number' => 1, 'absolute_number' => 76]);
        $this->insert('mediamanager_entries', ['media_entry_id' => 30, 'connection_id' => 1, 'service' => 'sonarr', 'title' => 'The Boxer', 'release_date' => '2001-04-04']);
        $this->insert('media_items', ['id' => 60, 'media_title_id' => 1, 'kind' => 'media']);
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (30, 60, 1, 1, 'n')");
        $video = $this->mediaFile(60, $this->show . '/Firefly (2002) - 076 - The Boxer.mkv');
        $this->merged();

        $plan = $this->planVideo($video);
        self::assertSame(NfoPlanKind::Create, $plan->kind);
        $this->write($plan);
        $written = (string) file_get_contents(substr($video, 0, -4) . '.nfo');

        self::assertStringContainsString('<title>The Boxer</title>', $written);
        self::assertStringContainsString('<season>1</season>', $written);
        self::assertStringContainsString('<episode>76</episode>', $written);
        self::assertSame(
            [['media_entry_id' => 30, 'numbers_fit' => 1]],
            $this->rows('SELECT media_entry_id, numbers_fit FROM nfo_entries'),
            'The block joins the episode the video holds.',
        );
    }

    /** An episode past 999 is named in four digits, and its file says the numbers of that name too. */
    public function testTheFileOfAnEpisodePast999SaysTheNumbersOfItsName(): void
    {
        $this->sonarr();
        $this->insert('media_volumes', ['id' => 10, 'media_title_id' => 1, 'number' => 21]);
        $this->insert('media_entries', ['id' => 30, 'media_volume_id' => 10, 'media_title_id' => 1, 'number' => 4, 'absolute_number' => 1001]);
        $this->insert('mediamanager_entries', ['media_entry_id' => 30, 'connection_id' => 1, 'service' => 'sonarr', 'title' => 'The Return', 'release_date' => '2021-04-04']);
        $this->insert('media_items', ['id' => 60, 'media_title_id' => 1, 'kind' => 'media']);
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (30, 60, 1, 1, 'n')");
        $video = $this->mediaFile(60, $this->show . '/Firefly (2002) - 1001 - The Return.mkv');
        $this->merged();

        $this->write($this->planVideo($video));
        $written = (string) file_get_contents(substr($video, 0, -4) . '.nfo');

        self::assertStringContainsString('<season>1</season>', $written);
        self::assertStringContainsString('<episode>1001</episode>', $written);
        self::assertSame([['media_entry_id' => 30, 'numbers_fit' => 1]], $this->rows('SELECT media_entry_id, numbers_fit FROM nfo_entries'));
    }
}
