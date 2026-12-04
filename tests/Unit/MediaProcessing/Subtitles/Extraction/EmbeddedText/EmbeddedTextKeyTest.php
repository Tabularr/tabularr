<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Covers {@see EmbeddedTextKey}: the fingerprint read from disk and the directory name round trip. */
final class EmbeddedTextKeyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testForFileReadsTheSizeAndMtime(): void
    {
        $path = $this->createTemporaryFile('etkey', 'video.mkv');
        file_put_contents($path, str_repeat('x', 1234));
        touch($path, 1700000000);

        $key = EmbeddedTextKey::forFile(42, $path);

        self::assertNotNull($key);
        self::assertSame(42, $key->mediaFileId);
        self::assertSame(1234, $key->size);
        self::assertSame(1700000000, $key->mtime);
    }

    public function testForFileSeesAChangeMadeAfterAnEarlierStat(): void
    {
        $path = $this->createTemporaryFile('etkey', 'video.mkv');
        file_put_contents($path, 'a');
        $before = EmbeddedTextKey::forFile(1, $path);

        file_put_contents($path, 'ab');
        $after = EmbeddedTextKey::forFile(1, $path);

        self::assertNotNull($before);
        self::assertNotNull($after);
        self::assertFalse($before->equals($after));
    }

    public function testForFileIsNullForAMissingFileOrAnInvalidId(): void
    {
        $path = $this->createTemporaryFile('etkey', 'video.mkv');

        self::assertNull(EmbeddedTextKey::forFile(1, $path . '.missing'));
        self::assertNull(EmbeddedTextKey::forFile(0, $path));
        self::assertNull(EmbeddedTextKey::forFile(1, ''));
    }

    public function testTheDirectoryNameRoundTrips(): void
    {
        $key = new EmbeddedTextKey(7, 44561234567, 1790000000);

        self::assertSame('7-44561234567-1790000000', $key->directoryName());
        $parsed = EmbeddedTextKey::fromDirectoryName($key->directoryName());
        self::assertNotNull($parsed);
        self::assertTrue($parsed->equals($key));
    }

    /** @return iterable<string, array{string}> */
    public static function foreignNames(): iterable
    {
        yield 'dot' => ['.'];
        yield 'parent' => ['..'];
        yield 'zero id' => ['0-1-2'];
        yield 'two parts' => ['1-2'];
        yield 'traversal' => ['1-2-3/../4'];
        yield 'lock file' => ['.lock'];
        yield 'letters' => ['a-1-2'];
    }

    #[DataProvider('foreignNames')]
    public function testFromDirectoryNameRefusesAnyOtherName(string $name): void
    {
        self::assertNull(EmbeddedTextKey::fromDirectoryName($name));
    }

    public function testEqualsComparesEveryPart(): void
    {
        $key = new EmbeddedTextKey(1, 2, 3);

        self::assertTrue($key->equals(new EmbeddedTextKey(1, 2, 3)));
        self::assertFalse($key->equals(new EmbeddedTextKey(9, 2, 3)));
        self::assertFalse($key->equals(new EmbeddedTextKey(1, 9, 3)));
        self::assertFalse($key->equals(new EmbeddedTextKey(1, 2, 9)));
    }
}
