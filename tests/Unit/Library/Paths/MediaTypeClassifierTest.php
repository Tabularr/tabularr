<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Paths;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Library\Paths\MediaTypeClassifier;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class MediaTypeClassifierTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempRoot;
    private string $seriesDir;
    private string $moviesDir;
    private string $musicDir;

    protected function setUp(): void
    {
        $this->tempRoot = $this->createTemporaryDirectory('mediatypeclassifier') . '/mediatypeclassifier';
        $this->seriesDir = $this->tempRoot . '/Series';
        $this->moviesDir = $this->tempRoot . '/Movies';
        $this->musicDir = $this->tempRoot . '/Music';

        mkdir($this->seriesDir, 0777, true);
        mkdir($this->moviesDir, 0777, true);
        mkdir($this->musicDir, 0777, true);
    }

    public function testGetMediaKindDetectsMusic(): void
    {
        $mediaTypeClassifier = $this->createMediaTypeClassifier();

        $this->assertSame(MediaKind::Music, $mediaTypeClassifier->getMediaKind($this->musicDir . '/Artist/Album/01 - Track.flac'));
    }

    /** Movie, Series and Music answer their kind, and a library left at Unknown answers null. */
    public function testGetMediaKindAnswersNullOnlyForUnknown(): void
    {
        $mediaTypeClassifier = $this->createMediaTypeClassifier();

        $this->assertSame([MediaKind::Movie, MediaKind::Series, MediaKind::Music, null], [
            $mediaTypeClassifier->getMediaKind($this->moviesDir . '/Movie (2001)/movie.mkv'),
            $mediaTypeClassifier->getMediaKind($this->seriesDir . '/Show/Season 01/ep.mkv'),
            $mediaTypeClassifier->getMediaKind($this->musicDir . '/Artist/Album/01 - Track.flac'),
            $mediaTypeClassifier->getMediaKind($this->tempRoot . '/Unsorted/clip.mkv'),
        ]);
    }

    /**
     * @return LibraryRegistry&Stub
     */
    private function createLibraryRegistryMock(): LibraryRegistry
    {
        $registry = self::createStub(LibraryRegistry::class);
        $registry->method('getMediaKindForPath')->willReturnCallback(function (string $path): ?MediaKind {
            $normalized = str_replace('\\', '/', $path);
            if (str_starts_with($normalized, str_replace('\\', '/', $this->seriesDir) . '/')) {
                return MediaKind::Series;
            }
            if (str_starts_with($normalized, str_replace('\\', '/', $this->moviesDir) . '/')) {
                return MediaKind::Movie;
            }
            if (str_starts_with($normalized, str_replace('\\', '/', $this->musicDir) . '/')) {
                return MediaKind::Music;
            }

            return null;
        });

        return $registry;
    }

    private function createMediaTypeClassifier(): MediaTypeClassifier
    {
        return new MediaTypeClassifier($this->createLibraryRegistryMock());
    }
}
