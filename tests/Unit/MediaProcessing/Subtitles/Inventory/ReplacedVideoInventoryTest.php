<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\Core\Database\SqliteRunnerFactory;
use App\MediaInfo\History\MediaInfoSnapshotRepository;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Subtitles\BuildsSubtitleTree;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** An open page finds the subtitles of a video by their old keys after a run replaced the video. */
final class ReplacedVideoInventoryTest extends TestCase
{
    use BuildsSubtitleTree;
    use CreatesTemporaryDirectories;

    protected function setUp(): void
    {
        $this->seedSubtitleSeason($this->createTemporaryDirectory('replaced-video'));
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    /** A run renamed one track, removed one, added one, and put them in another order with new UIDs. */
    public function testEveryTrackIsFoundWhereTheRunPutIt(): void
    {
        $old = $this->video('old.mkv', [['10', 'English', 'en', 700], ['11', 'Commentary', 'en', 900], ['12', 'French', 'fr', 650]]);
        $new = $this->replace($old, 'new.mkv', [['20', 'Deutsch', 'de', 800], ['21', 'Français', 'fr', 650], ['22', 'English', 'en', 640]]);

        $inventory = $this->inventoryOf($old);

        self::assertSame([$new], array_column($inventory->videos, 'videoId'));
        self::assertSame("embedded:{$new}:uid:22", $inventory->find("embedded:{$old}:uid:10")?->key(), 'A cleaning took lines out of the English track.');
        self::assertSame("embedded:{$new}:uid:21", $inventory->find("embedded:{$old}:uid:12")?->key(), 'The French track has another title.');
        self::assertNull($inventory->find("embedded:{$old}:uid:11"), 'The commentary is gone.');
        self::assertSame("embedded:{$new}:uid:20", $inventory->find("embedded:{$new}:uid:20")?->key());
        self::assertSame([$old => $new], $inventory->replacedBy);
    }

    /** The first run renamed the track and the second changed its lines, so the first video and the last share neither. */
    public function testATrackIsFollowedThroughTwoReplacements(): void
    {
        $first = $this->video('first.mkv', [['10', 'English', 'en', 700], ['11', 'Signs', 'en', 40]]);
        $second = $this->replace($first, 'second.mkv', [['20', 'Full', 'en', 700], ['21', 'Signs', 'en', 40]]);
        $third = $this->replace($second, 'third.mkv', [['30', 'Signs', 'en', 40], ['31', 'Full', 'en', 590]]);

        $inventory = $this->inventoryOf($first);

        self::assertSame("embedded:{$third}:uid:31", $inventory->find("embedded:{$first}:uid:10")?->key());
        self::assertSame("embedded:{$third}:uid:30", $inventory->find("embedded:{$first}:uid:11")?->key());
        self::assertSame("embedded:{$third}:uid:31", $this->inventoryOf($second)->find("embedded:{$second}:uid:20")?->key());
    }

    /** An MP4 gives its tracks no UID, so a key names a track by its place. */
    public function testATrackWithoutAUidIsFoundAfterAConversionToAnotherExtension(): void
    {
        $old = $this->video('old.mkv', [['10', 'English', 'en', 700]]);
        $new = $this->replace($old, 'new.mp4', [[null, '', 'en', null]]);
        $back = $this->replace($new, 'back.mkv', [['30', 'English', 'en', 700]]);

        self::assertSame("embedded:{$back}:uid:30", $this->inventoryOf($new)->find("embedded:{$new}:order:2")?->key());
        self::assertSame("embedded:{$back}:uid:30", $this->inventoryOf($old)->find("embedded:{$old}:uid:10")?->key());
    }

    public function testAFileBesideTheVideoIsFoundByItsPath(): void
    {
        $first = $this->episodes[1];
        $path = $this->season . '/Harbor Lights - S01E01 - Pilot Light.en.srt';
        $new = $this->replace($first, 'Harbor Lights - S01E01 - Pilot Light.mkv', []);

        $inventory = $this->inventoryOf($first);

        self::assertSame("external:{$new}:{$path}", $inventory->find("external:{$first}:{$path}")?->key());
        self::assertNull($inventory->find("external:{$first}:{$path}.gone"));
    }

    /** With MediaInfo History off nothing recorded the old tracks, and a muxer that kept a UID kept the track. */
    public function testWithoutARecordOfTheOldTracksATrackIsFoundByItsUidAlone(): void
    {
        $old = $this->video('old.mkv', [['10', 'English', 'en', 700], ['11', 'French', 'fr', 650]]);
        $new = $this->replace($old, 'new.mkv', [['11', 'French', 'fr', 650], ['20', 'English', 'en', 700]], keepTracks: false);

        $inventory = $this->inventoryOf($old);

        self::assertSame("embedded:{$new}:uid:11", $inventory->find("embedded:{$old}:uid:11")?->key());
        self::assertNull($inventory->find("embedded:{$old}:uid:10"));
    }

    private function inventoryOf(int $video): SubtitleInventory
    {
        $found = $this->inventoryService()->forVideos([$video]);
        self::assertTrue($found->isSuccess(), $found->getMessage());

        return $found->getValue();
    }

    /** @param list<array{?string, string, string, ?int}> $tracks UID, title, language, and lines */
    private function video(string $name, array $tracks): int
    {
        $db = $this->openLibraryDatabase()->getDb();
        touch($this->season . '/' . $name);
        $id = $this->seedFile($db, $this->season . '/' . $name, (int) $db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $this->episodes[2]), 1000 + $this->episodes[2]);
        $this->insert($db, 'mediainfo_general_tracks', ['media_file_id' => $id, 'source_mtime' => 1_700_000_000, 'source_size' => 1000 + $this->episodes[2], 'duration' => 1500.0]);
        foreach ($tracks as $place => [$uid, $title, $language, $lines]) {
            $this->seedTextTrack($db, $id, ['stream_order' => $place + 2, 'track_id' => $place + 3, 'unique_id' => $uid, 'format' => $uid === null ? 'Timed Text' : 'UTF-8', 'element_count' => $lines, 'title' => $title, 'language' => $language, 'language_normalized' => strtoupper($language)]);
        }

        return $id;
    }

    /** @param list<array{?string, string, string, ?int}> $tracks */
    private function replace(int $old, string $name, array $tracks, bool $keepTracks = true): int
    {
        $database = $this->openLibraryDatabase();
        $db = $database->getDb();
        if ($keepTracks) {
            self::assertTrue(new MediaInfoSnapshotRepository($database, new SqliteRunnerFactory(), new SpyLogger())->capture($old, '2026-12-01 10:00:00')->isSuccess());
        }
        $db->exec('DELETE FROM mediainfo_text_tracks WHERE media_file_id = ' . $old);
        $db->exec("UPDATE media_files SET deleted_at = '2026-12-01 10:00:00', deleted_reason = 'processed' WHERE id = " . $old);
        $new = $this->video($name, $tracks);
        $this->insert($db, 'media_file_events', ['media_file_id' => $old, 'new_media_file_id' => $new, 'task_key' => 'x', 'kind' => 'evaluated', 'created_at' => '2026-12-01 10:00:00']);

        return $new;
    }
}
