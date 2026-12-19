<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use Tests\Support\Library\EpisodeLibraryTest;

/**
 * A scan gives a subtitle a line that names the video whose name starts its own, as every rename, move, trash,
 * and restore task takes it along, and on a drive that ignores letter case that video's name may be
 * in other letters, so `GOEDAM - S01E02.en.srt` is the companion of `Goedam - S01E02.mkv` there. The
 * folder itself is asked, as {@see \App\Core\Files\FolderCase} asks it, so the records and the tasks
 * agree. A drive that tells case apart keeps the two names apart, which the lab checks on ext4.
 *
 * The scans run over the application's container and a migrated database, with the reconcile gate
 * alone, so nothing asks a connection or a provider.
 */
final class CompanionLetterCaseScanTest extends EpisodeLibraryTest
{
    /**
     * Sonarr has the video on episode 3 although its name numbers 2, so the subtitle goes by the
     * video's name rather than by its numbers, and NTFS finds the video by its name in any letters.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testASubtitleInOtherLettersJoinsTheVideoSonarrPlacedOnAnotherEpisode(): void
    {
        $this->write($this->season() . '/Goedam - S01E02.mkv', 'video');
        $this->scan();
        $this->place('Goedam - S01E02.mkv', 1, [3]);
        $video = $this->item('Goedam - S01E02.mkv');

        $this->write($this->season() . '/GOEDAM - S01E02.en.srt', 'english');
        $this->write($this->season() . '/goedam - s01e02.ko.srt', 'korean');
        $this->scan();

        self::assertSame($video, $this->videoOf('GOEDAM - S01E02.en.srt'));
        self::assertSame($video, $this->videoOf('goedam - s01e02.ko.srt'));
        self::assertSame(['GOEDAM - S01E02.en.srt' => ['S01E03'], 'Goedam - S01E02.mkv' => ['S01E03'], 'goedam - s01e02.ko.srt' => ['S01E03']], $this->places());
    }

    /** A name that numbers no episode, as a file named by its air date, finds its video by name alone. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testASubtitleInOtherLettersOfAVideoNamedByItsDateJoinsIt(): void
    {
        $this->write($this->season() . '/Goedam - 2020-08-14 - Destination.mkv', 'video');
        $this->scan();
        $this->place('Goedam - 2020-08-14 - Destination.mkv', 1, [4]);
        $video = $this->item('Goedam - 2020-08-14 - Destination.mkv');

        $this->write($this->season() . '/GOEDAM - 2020-08-14 - DESTINATION.en.srt', 'english');
        $this->scan();

        self::assertSame($video, $this->videoOf('GOEDAM - 2020-08-14 - DESTINATION.en.srt'));
    }

    /** The line of the video the side file's own line names. */
    private function videoOf(string $name): int
    {
        return $this->number("SELECT i.video_item_id FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.deleted_at IS NULL AND f.filename = '" . $name . "'");
    }
}
