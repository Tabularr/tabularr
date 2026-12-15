<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Artwork;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\Library\Artwork\CachedTitleArtwork;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\ProcessOutcome;
use Tests\Support\Artwork\ArtworkTest;

/**
 * An album's own cover art is read from its folder once and kept in the artwork cache. A folder on a
 * share that does not answer is never waited on: its cover is asked about again an hour later, and a
 * cover read before goes on being shown. ffmpeg's refusal of a file that holds no picture is no
 * fault, while a file ffmpeg cannot read and an ffmpeg that cannot run are warned about once.
 */
final class AlbumFolderCoverReadTest extends ArtworkTest
{
    private ArtworkCacheStore $store;
    private CachedTitleArtwork $artwork;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->root);
        $this->store = new ArtworkCacheStore($config, $this->logger);
        $this->artwork = new CachedTitleArtwork($this->logger, $this->resolver, $this->store);
        $this->seedTitle(MediaKind::Music);
    }

    /**
     * A first read whose folder does not answer opens nothing, shows no cover, and is asked about
     * again an hour later rather than after a miss's six hours.
     */
    public function testAFolderThatDoesNotAnswerIsAskedAgainAnHourLater(): void
    {
        $this->coverImage();
        $this->silenceTheAlbumFolder();

        self::assertNull($this->artwork->folderImage(1));

        $this->answerFromTheAlbumFolderAgain();
        self::assertNull($this->artwork->folderImage(1), 'The unanswered read is not asked again at every look.');
        $this->ageMiss(SettingsRegistry::MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS + 1);
        self::assertSame(base64_decode(self::JPEG), $this->artwork->folderImage(1)?->body);
    }

    /**
     * A cover read before goes on being shown when its folder does not answer at its next read, and
     * is not replaced by a miss that would show the empty frame for six hours. A share that fails
     * every call at once, as the Windows SMB client does after its first timeout, reads as a file
     * that is not there, and one whose server went silent gives no answer at all.
     */
    public function testACoverReadBeforeOutlivesAFolderThatDoesNotAnswer(): void
    {
        $path = $this->coverImage();
        self::assertNotNull($this->artwork->folderImage(1));
        $this->age(SettingsRegistry::MEDIA_ARTWORK_KEEP_SECONDS + 100);
        rename($path, $path . '.away');

        self::assertSame(base64_decode(self::JPEG), $this->artwork->folderImage(1)?->body);

        $this->age(SettingsRegistry::MEDIA_ARTWORK_KEEP_SECONDS + 100);
        $this->silenceTheAlbumFolder();
        self::assertSame(base64_decode(self::JPEG), $this->artwork->folderImage(1)?->body);
    }

    /**
     * The cover's key names the file and its stamp, so the same file is not read again a week later
     * as a media manager's image is asked about again, and a changed stamp reads the new cover.
     */
    public function testACoverIsNotReadAgainWhileItsFileIsUnchanged(): void
    {
        $path = $this->coverImage();
        self::assertNotNull($this->artwork->folderImage(1));
        $this->age(SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS + 100);
        file_put_contents($path, (string) base64_decode(self::PNG));

        self::assertSame(base64_decode(self::JPEG), $this->artwork->folderImage(1)?->body);

        self::assertTrue($this->db->exec("UPDATE media_files SET edge_hash = 'changed' WHERE id = 1"));
        self::assertSame(base64_decode(self::PNG), $this->artwork->folderImage(1)?->body);
    }

    /** A music file ffmpeg cannot read is one warning, however often its cover is asked about. */
    public function testAFileFfmpegCannotReadIsWarnedAboutOnce(): void
    {
        $this->seedAlbumFile(2, '01 - Damaged.flac', 1, 'damaged-' . bin2hex(random_bytes(4)));
        $this->embeddedCover = null;
        $this->ffmpegError = 'Invalid data found when processing input';

        self::assertNull($this->artwork->folderImage(1));
        $this->ageMiss(SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS + 1);
        self::assertNull($this->artwork->folderImage(1));

        self::assertCount(2, $this->ffmpegRuns);
        $warnings = $this->logger->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('Invalid data found when processing input', $warnings[0]);
    }

    /**
     * A damaged music file is warned about, although ffmpeg's last words for it are those of a file
     * with no picture, because its decoder's complaints come first. A file that holds no picture
     * has no such line.
     */
    public function testADamagedFileIsWarnedAboutThoughFfmpegFindsNoPictureInIt(): void
    {
        $this->seedAlbumFile(2, '01 - Damaged.mp3', 1, 'header-' . bin2hex(random_bytes(4)));
        $this->embeddedCover = null;
        $this->ffmpegError = "[mp3float @ 0x5591a39aae80] Header missing\n    Last message repeated 773 times\n"
            . "Stream map '' matches no streams.\nTo ignore this, add a trailing '?' to the map.";

        self::assertNull($this->artwork->folderImage(1));

        $warnings = $this->logger->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('Header missing', $warnings[0]);
        self::assertStringContainsString('01 - Damaged.mp3', $warnings[0], 'The warning names the file, which ffmpeg\'s last lines do not.');
    }

    /**
     * An ffmpeg that fails to start, as one taken away after Tabularr found it does, is not run
     * again for an hour, because the command runner warns about every start that fails, which
     * would be a warning for each album a page asks about.
     */
    public function testAnFfmpegThatFailsToStartIsNotRunAgainForAnHour(): void
    {
        $this->seedAlbumFile(2, '01 - One.flac', 1, 'nostart-' . bin2hex(random_bytes(4)));
        $this->ffmpegStarts = false;
        $this->embeddedCover = null;
        $this->ffmpegError = 'Failed to start ffmpeg. No program of that name is on PATH.';

        self::assertNull($this->artwork->folderImage(1));
        $this->ageMiss(SettingsRegistry::MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS + 1);
        self::assertNull($this->artwork->folderImage(1));
        self::assertCount(1, $this->ffmpegRuns, 'Within the hour ffmpeg is not started again.');

        $this->ffmpegStarts = true;
        $this->embeddedCover = (string) base64_decode(self::PNG);
        $this->readerClock->advance(SettingsRegistry::MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS + 1);
        $this->ageMiss(SettingsRegistry::MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS + 1);
        self::assertSame(base64_decode(self::PNG), $this->artwork->folderImage(1)?->body);
        self::assertCount(2, $this->ffmpegRuns);
    }

    /**
     * An ffmpeg that cannot be found is not run, so the command runner adds no warning for each
     * album a page asks about, and the reader warns once in the process. The cover is asked about
     * again an hour later, because the file may hold one once ffmpeg is installed.
     */
    public function testAMissingFfmpegIsNotRunAndIsAskedAgainAnHourLater(): void
    {
        $this->seedAlbumFile(2, '01 - One.flac', 1, 'gone-' . bin2hex(random_bytes(4)));
        $this->takeFfmpegAway();
        $asked = fn(): int => count(array_filter(
            [...$this->logger->messagesAt(LogLevel::Warning), ...$this->logger->messagesAt(LogLevel::Debug)],
            static fn(string $message): bool => str_contains($message, 'FFmpeg'),
        ));

        self::assertNull($this->artwork->folderImage(1));
        self::assertSame(1, $asked());
        self::assertNull($this->artwork->folderImage(1));
        self::assertSame(1, $asked(), 'Within the hour the cover is not asked about again.');
        $this->ageMiss(SettingsRegistry::MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS + 1);
        self::assertNull($this->artwork->folderImage(1));

        self::assertSame(2, $asked());
        self::assertSame([], $this->ffmpegRuns);
        self::assertLessThanOrEqual(1, count($this->logger->messagesAt(LogLevel::Warning)));
    }

    /**
     * An ffmpeg run the share holds past its time limit marks the share as not answering, so the next
     * covers on it are not waited on, and the cover is asked about again an hour later.
     */
    public function testAReadTheShareHoldsMarksItAndIsAskedAgainAnHourLater(): void
    {
        $this->seedAlbumFile(2, '01 - One.flac', 1);
        $this->embeddedCover = (string) base64_decode(self::PNG);
        $this->ffmpegTimesOut = true;

        self::assertNull($this->artwork->folderImage(1));
        self::assertFalse($this->rootGuard->shouldProbe($this->title . '/01 - One.flac'));
        self::assertSame([], $this->logger->messagesAt(LogLevel::Error));

        $this->ffmpegTimesOut = false;
        $this->answerFromTheAlbumFolderAgain();
        $this->ageMiss(SettingsRegistry::MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS + 1);
        self::assertSame(base64_decode(self::PNG), $this->artwork->folderImage(1)?->body);
    }

    /** Write Artwork Files writes no embedded cover from a folder that did not answer, and says so. */
    public function testWriteArtworkFilesSaysTheFolderDidNotAnswer(): void
    {
        $this->seedAlbumFile(2, '01 - One.flac', 1);
        $this->embeddedCover = (string) base64_decode(self::PNG);
        $this->silenceTheAlbumFolder();

        $file = $this->video('01 - One.flac', 2);
        $task = $this->task();
        self::assertTrue($task->prepareDiscovery()->isSuccess());
        new \ReflectionMethod($task, 'beforeBatch')->invoke($task, new BatchContext([$file]));
        $outcome = $task->processItem($file)->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);

        self::assertStringContainsString('The folder of 01 - One.flac did not answer, so the album cover was not read', (string) $outcome->report?->toLogLine());
        self::assertStringNotContainsString('a source', (string) $outcome->report?->toLogLine(), 'The folder\'s own line already says what was not read.');
        self::assertSame([], $this->ffmpegRuns);
        self::assertSame([], glob($this->title . '/cover.*'));
    }

    /**
     * The reason a cover was not read is the one that is true: a music file that is gone was not
     * found, which says nothing about whether its folder answered, and a picture over the size limit
     * is too large, which says nothing against the music file.
     */
    public function testTheReasonACoverWasNotReadIsTheTrueOne(): void
    {
        $path = $this->seedAlbumFile(2, '01 - One.flac', 1);
        $this->ffmpegOutputTooLarge = true;
        $diagnostics = new ArtworkFetchDiagnostics();
        self::assertNull($this->resolver->resolveFromFolder(1, $diagnostics));
        self::assertSame(['The cover embedded in 01 - One.flac was not read, because it is larger than 32 MB'], $diagnostics->unreadable);
        self::assertSame([], $diagnostics->errors);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));

        // A run ended for its size says nothing against ffmpeg, so the next cover is read.
        $this->ffmpegOutputTooLarge = false;
        $this->embeddedCover = (string) base64_decode(self::PNG);
        self::assertNotNull($this->resolver->resolveFromFolder(1));

        unlink($path);
        $diagnostics = new ArtworkFetchDiagnostics();
        self::assertNull($this->resolver->resolveFromFolder(1, $diagnostics));
        self::assertSame(['01 - One.flac was not found, so the album cover was not read'], $diagnostics->errors);
    }

    /** An album with a cover.jpg in its folder, as file 1. */
    private function coverImage(): string
    {
        $path = $this->seedAlbumFile(1, 'cover.jpg');
        file_put_contents($path, (string) base64_decode(self::JPEG));

        return $path;
    }

    /** Moves the cover's cached image the seconds into the past, as that much time passing would. */
    private function age(int $seconds): void
    {
        $path = $this->root . '/cache/artwork/' . CachedTitleArtwork::FOLDER_PREFIX . '1_poster.cache';
        self::assertFileExists($path);
        self::assertTrue(touch($path, time() - $seconds));
        clearstatcache();
    }

    /** Moves the cover's recorded miss the seconds into the past. */
    private function ageMiss(int $seconds): void
    {
        $path = $this->root . '/cache/artwork/' . CachedTitleArtwork::FOLDER_PREFIX . '1_poster.miss';
        self::assertFileExists($path);
        $mtime = filemtime($path);
        self::assertIsInt($mtime);
        self::assertTrue(touch($path, $mtime - $seconds));
        clearstatcache();
    }
}
