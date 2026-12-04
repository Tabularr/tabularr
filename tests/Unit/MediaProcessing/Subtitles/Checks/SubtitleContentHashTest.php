<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Checks;

use App\MediaProcessing\Subtitles\Checks\SubtitleContentHash;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SubtitleContentHashTest extends TestCase
{
    use \Tests\Support\AssertsResults;
    use CreatesTemporaryDirectories;

    public function testAFileHashesItsWholeContent(): void
    {
        $path = $this->createTemporaryDirectory('content-hash') . '/Show.en.srt';
        file_put_contents($path, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");

        self::assertSame(SubtitleContentHash::ofBytes((string) file_get_contents($path)), self::assertSucceeded((new SubtitleContentHash())->ofFile($path)));
    }

    /** The pictures of a VobSub pair are the content a person watched, so they are in the hash of the index. */
    public function testAVobSubIndexHashesItsPicturesToo(): void
    {
        $folder = $this->createTemporaryDirectory('content-hash');
        file_put_contents($folder . '/Show.en.idx', 'index');
        file_put_contents($folder . '/Show.en.sub', 'pictures');

        self::assertSame(SubtitleContentHash::ofBytes('indexpictures'), self::assertSucceeded((new SubtitleContentHash())->ofFile($folder . '/Show.en.idx')));
    }

    public function testAnUnreadableFileIsAFailure(): void
    {
        self::assertTrue((new SubtitleContentHash())->ofFile($this->createTemporaryDirectory('content-hash') . '/gone.srt')->isFailure());
    }
}
