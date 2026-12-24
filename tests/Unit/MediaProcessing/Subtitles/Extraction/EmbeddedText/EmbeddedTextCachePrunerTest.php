<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCachePruner;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Ocr\CueImageMap;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Covers {@see EmbeddedTextCachePruner} over a real store with entries of known age and size. */
final class EmbeddedTextCachePrunerTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private const int DAY = 86400;

    private EmbeddedTextStore $store;

    protected function setUp(): void
    {
        $this->store = new EmbeddedTextStore($this->createTemporaryDirectory('etprune'));
    }

    public function testAnEntryUnreadPastTheAgeLimitIsDeleted(): void
    {
        $keep = $this->entry(1, 10, 0);
        $old = $this->entry(2, 10, 8 * self::DAY);
        $recent = $this->entry(3, 10, 1 * self::DAY);

        $removed = $this->prune($this->pruner(1000, 7 * self::DAY), $keep);

        self::assertSame(1, $removed);
        self::assertSame(['1', '3'], $this->remainingIds());
        self::assertDirectoryDoesNotExist($this->store->entryDirectory($old));
        self::assertDirectoryExists($this->store->entryDirectory($recent));
    }

    public function testAnOlderEntryOfTheSameVideoIsDeleted(): void
    {
        $keep = $this->entry(1, 10, 0, size: 500);
        $this->entry(1, 10, 60, size: 400);

        $this->prune($this->pruner(1000, 7 * self::DAY), $keep);

        self::assertCount(1, $this->store->keys());
        self::assertTrue($this->store->keys()[0]->equals($keep));
    }

    public function testTheTextAndTheImagesOfTheSameVideoStayBesideEachOther(): void
    {
        $text = $this->entry(1, 10, 60);
        $images = new EmbeddedTextKey(1, $text->size, $text->mtime, 2);
        $older = new EmbeddedTextKey(1, 400, $text->mtime, 2);
        foreach ([$images, $older] as $key) {
            self::assertSucceeded($this->store->writeImages($key, new CueImageMap('images.sup', 40, 0, [])));
        }

        self::assertSame(1, $this->prune($this->pruner(1000, 7 * self::DAY), $images));

        self::assertDirectoryExists($this->store->entryDirectory($text));
        self::assertDirectoryExists($this->store->entryDirectory($images));
        self::assertDirectoryDoesNotExist($this->store->entryDirectory($older));
    }

    public function testTheLeastRecentlyReadEntriesGoFirstUntilTheTotalFits(): void
    {
        $keep = $this->entry(1, 100, 0);
        $this->entry(2, 100, 3 * self::DAY);
        $this->entry(3, 100, 2 * self::DAY);
        $this->entry(4, 100, 1 * self::DAY);

        $this->prune($this->pruner(250, 7 * self::DAY), $keep);

        self::assertSame(['1', '4'], $this->remainingIds());
    }

    public function testTheEntryJustExtractedIsKeptEvenWhenItAloneIsOverTheLimit(): void
    {
        $keep = $this->entry(1, 900, 0);
        $this->entry(2, 100, 60);

        $this->prune($this->pruner(500, 7 * self::DAY), $keep);

        self::assertSame(['1'], $this->remainingIds());
    }

    public function testAnEntryWithARunningExtractionIsNeverDeleted(): void
    {
        $keep = $this->entry(1, 10, 0);
        $running = $this->entry(2, 10, 30 * self::DAY);
        $lock = $this->store->tryLock($running);
        self::assertNotNull($lock);

        $this->prune($this->pruner(1, 7 * self::DAY), $keep);
        $this->store->unlock($lock);

        self::assertSame(['1', '2'], $this->remainingIds());
    }

    /** Runs the pruner and returns how many entries it deleted. */
    private function prune(EmbeddedTextCachePruner $pruner, EmbeddedTextKey $keep): int
    {
        $result = $pruner->prune($keep);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return (int) $result->getValue();
    }

    private function pruner(int $maxBytes, int $maxAgeSeconds): EmbeddedTextCachePruner
    {
        return new EmbeddedTextCachePruner($this->store, $maxBytes, $maxAgeSeconds);
    }

    /** An entry holding `$bytes` of track data, last read `$age` seconds ago. */
    private function entry(int $mediaFileId, int $bytes, int $age, int $size = 1000): EmbeddedTextKey
    {
        $key = new EmbeddedTextKey($mediaFileId, $size, 1700000000);
        self::assertSucceeded($this->store->writeManifest(EmbeddedTextManifest::fromExtraction($key, [], 1)));
        $manifestBytes = $this->store->bytes($key);
        file_put_contents($this->store->entryDirectory($key) . '/t2.srt', str_repeat('x', max(0, $bytes - $manifestBytes)));
        touch($this->store->entryDirectory($key) . '/manifest.json', time() - $age);

        return $key;
    }

    /** @return list<string> the media file ids still cached, sorted */
    private function remainingIds(): array
    {
        $ids = array_map(static fn(EmbeddedTextKey $key): string => (string) $key->mediaFileId, $this->store->keys());
        sort($ids);

        return $ids;
    }
}
