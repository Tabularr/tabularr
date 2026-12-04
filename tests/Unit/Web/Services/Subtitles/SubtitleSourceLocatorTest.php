<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Subtitles;

use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitlePreview;

/** Covers {@see \App\Web\Services\Subtitles\SubtitleSourceLocator}: a key is found in its video's inventory or refused. */
final class SubtitleSourceLocatorTest extends TestCase
{
    use BuildsSubtitlePreview;

    protected function setUp(): void
    {
        $this->buildLibrary();
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testAnExternalFileBesideTheVideoIsFoundWithItsVideo(): void
    {
        $result = $this->locator()->locate($this->externalKey('.en.srt'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(SubtitleOrigin::External, $result->getValue()->source->origin);
        self::assertSame('.en.srt', $result->getValue()->source->nameSuffix);
        self::assertSame($this->videoId, $result->getValue()->video->videoId);
        self::assertSame('S01E04', $result->getValue()->video->episodeCode());
    }

    public function testAnEmbeddedTrackIsFoundByItsUniqueId(): void
    {
        $result = $this->locator()->locate($this->embeddedKey('333'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $result->getValue()->source->streamOrder);
    }

    /** @return iterable<string, array{string}> */
    public static function keysThatNameNothing(): iterable
    {
        yield 'empty' => [''];
        yield 'no kind' => ['12:/tv/a.srt'];
        yield 'another kind' => ['upload:12:/tv/a.srt'];
        yield 'no video id' => ['external::/tv/a.srt'];
        yield 'video id zero' => ['external:0:/tv/a.srt'];
        yield 'nothing after the id' => ['external:12:'];
    }

    #[DataProvider('keysThatNameNothing')]
    public function testAKeyThatIsNotASourceKeyIsRefused(string $key): void
    {
        self::assertTrue($this->locator()->locate($key)->isInvalidArgumentFailure());
    }

    public function testAPathOutsideTheVideosFolderIsNeverFound(): void
    {
        file_put_contents($this->library . '/secret.srt', self::SRT_TEXT);

        $escaping = 'external:' . $this->videoId . ':' . $this->season . '/../../secret.srt';
        $elsewhere = 'external:' . $this->videoId . ':' . $this->library . '/secret.srt';

        self::assertTrue($this->locator()->locate($escaping)->isFileNotFoundFailure());
        self::assertTrue($this->locator()->locate($elsewhere)->isFileNotFoundFailure());
    }

    public function testAKeyOfAnotherVideoOrATrackItDoesNotHaveIsNotFound(): void
    {
        self::assertTrue($this->locator()->locate('embedded:' . ($this->videoId + 50) . ':uid:333')->isFileNotFoundFailure());
        self::assertTrue($this->locator()->locate($this->embeddedKey('999'))->isFileNotFoundFailure());
    }
}
