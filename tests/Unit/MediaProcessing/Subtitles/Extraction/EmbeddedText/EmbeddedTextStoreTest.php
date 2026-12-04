<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Config\AppDataRoot;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Covers {@see EmbeddedTextStore}: the entry files, the lock and the listing pruning reads. */
final class EmbeddedTextStoreTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private string $root;
    private EmbeddedTextStore $store;
    private EmbeddedTextKey $key;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('etstore');
        $this->store = new EmbeddedTextStore($this->root);
        $this->key = new EmbeddedTextKey(12, 3000, 1700000000);
    }

    public function testARequestForAPathThatIsNotUtf8KeepsItsBytes(): void
    {
        self::assertSucceeded($this->store->writeRequest($this->key, "/media/\xFF.mkv"));

        self::assertSame("{\"video_path\":\"/media/\xFF.mkv\"}", file_get_contents($this->store->entryDirectory($this->key) . DIRECTORY_SEPARATOR . 'request.json'));
        self::assertSame("/media/\xFF.mkv", $this->store->readRequest($this->key, $problem)['video_path'] ?? null);
    }

    public function testTheDefaultRootIsUnderTheRuntimeDirectory(): void
    {
        self::assertSame(
            AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR . 'embedded-text',
            (new EmbeddedTextStore())->root(),
        );
    }

    public function testAWrittenManifestReadsBackAndLeavesNoTemporaryFile(): void
    {
        $manifest = EmbeddedTextManifest::fromExtraction($this->key, [
            new EmbeddedTextTrack(2, '5', 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 't2.srt', 'srt'),
        ], 1790000000);

        self::assertTrue($this->store->writeManifest($manifest)->isSuccess());

        self::assertEquals($manifest, $this->store->readManifest($this->key, $jsonProblem));
        self::assertSame(['manifest.json'], $this->entryFiles());
    }

    public function testATimingTrackNamesItsKeptStreamAndOneWithoutNamesNone(): void
    {
        $kept = new EmbeddedTextTrack(4, '5', 'S_HDMV/PGS', EmbeddedTextTrackKind::Timing, 't4.timing.json', 'sup', 't4.sup');
        $dropped = new EmbeddedTextTrack(4, '5', 'S_HDMV/PGS', EmbeddedTextTrackKind::Timing, 't4.timing.json', 'sup');

        self::assertSame($this->store->entryDirectory($this->key) . DIRECTORY_SEPARATOR . 't4.sup', $this->store->imagePath($this->key, $kept));
        self::assertNull($this->store->imagePath($this->key, $dropped));
    }

    public function testNoManifestReadsAsNull(): void
    {
        self::assertNull($this->store->readManifest($this->key, $jsonProblem));
    }

    public function testMarkUsedMovesTheLastUsedTime(): void
    {
        self::assertSucceeded($this->store->writeManifest(EmbeddedTextManifest::fromExtraction($this->key, [], 1)));
        touch($this->store->entryDirectory($this->key) . '/manifest.json', 1000);
        self::assertSame(1000, $this->store->lastUsed($this->key));

        $this->store->markUsed($this->key);

        self::assertGreaterThan(time() - 60, $this->store->lastUsed($this->key));
    }

    public function testTheRequestCarriesTheVideoPathAndItsTime(): void
    {
        self::assertNull($this->store->readRequest($this->key, $jsonProblem));

        self::assertTrue($this->store->writeRequest($this->key, 'C:/Media/Movie ünïcode!%.mkv')->isSuccess());
        touch($this->store->entryDirectory($this->key) . '/request.json', 1234);

        self::assertSame(['video_path' => 'C:/Media/Movie ünïcode!%.mkv', 'requested_at' => 1234], $this->store->readRequest($this->key, $jsonProblem));
    }

    public function testAFailureIsRecordedReadAndCleared(): void
    {
        self::assertSucceeded($this->store->recordFailure($this->key, 'The video cannot be read.'));

        $failure = $this->store->readFailure($this->key, $jsonProblem);
        self::assertNotNull($failure);
        self::assertSame('The video cannot be read.', $failure['reason']);

        $this->store->clearFailure($this->key);
        self::assertNull($this->store->readFailure($this->key, $jsonProblem));
    }

    public function testAHeldLockReadsAsARunningExtraction(): void
    {
        self::assertFalse($this->store->isExtractionRunning($this->key));

        $lock = $this->store->tryLock($this->key);
        self::assertNotNull($lock);
        self::assertTrue($this->store->isExtractionRunning($this->key));
        self::assertNull($this->store->tryLock($this->key), 'A second holder is refused.');

        $this->store->unlock($lock);
        self::assertFalse($this->store->isExtractionRunning($this->key));
    }

    public function testClearingExtractedFilesKeepsTheLockAndTheRequest(): void
    {
        self::assertSucceeded($this->store->writeRequest($this->key, '/v.mkv'));
        $lock = $this->store->tryLock($this->key);
        self::assertNotNull($lock);
        file_put_contents($this->store->entryDirectory($this->key) . '/t2.srt', 'x');
        self::assertSucceeded($this->store->recordFailure($this->key, 'old'));

        $this->store->clearExtractedFiles($this->key);
        $this->store->unlock($lock);

        self::assertSame(['.lock', 'request.json'], $this->entryFiles());
    }

    public function testKeysListOnlyEntryDirectories(): void
    {
        $this->store->ensureEntryDirectory($this->key);
        $this->store->ensureEntryDirectory(new EmbeddedTextKey(13, 1, 2));
        mkdir($this->root . '/not-an-entry');
        file_put_contents($this->root . '/5-6-7', 'a file, not a directory');

        $names = array_map(static fn(EmbeddedTextKey $key): string => $key->directoryName(), $this->store->keys());
        sort($names);

        self::assertSame(['12-3000-1700000000', '13-1-2'], $names);
    }

    public function testBytesAndDelete(): void
    {
        $this->store->ensureEntryDirectory($this->key);
        file_put_contents($this->store->entryDirectory($this->key) . '/t1.srt', str_repeat('a', 100));
        file_put_contents($this->store->entryDirectory($this->key) . '/t2.srt', str_repeat('b', 50));

        self::assertSame(150, $this->store->bytes($this->key));
        self::assertTrue($this->store->delete($this->key));
        self::assertDirectoryDoesNotExist($this->store->entryDirectory($this->key));
        self::assertTrue($this->store->delete($this->key), 'Deleting a missing entry succeeds.');
    }

    /** @return list<string> */
    private function entryFiles(): array
    {
        $names = array_values(array_diff((array) scandir($this->store->entryDirectory($this->key)), ['.', '..']));
        sort($names);

        /** @var list<string> */
        return $names;
    }
}
