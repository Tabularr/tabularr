<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\MusicTags;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TempPathProvider;
use App\MediaProcessing\MusicTags\CoverImagePreparer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MusicTags\MusicFixtures;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * A JPEG or PNG within the size is embedded as it is, and FFmpeg scales a larger one to a JPEG, or
 * converts another format, with its scratch files deleted afterwards.
 */
final class CoverImagePreparerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var list<list<string>> */
    private array $commands = [];

    private string $scratch;

    public function testAJpegWithinTheSizeIsEmbeddedByteForByte(): void
    {
        $prepared = $this->preparer()->prepare(MusicFixtures::jpeg(), 1000);
        self::assertTrue($prepared->isSuccess());

        self::assertSame(MusicFixtures::jpeg(), $prepared->getValue()->bytes);
        self::assertSame('image/jpeg', $prepared->getValue()->mime);
        self::assertSame([], $this->commands);
    }

    public function testALargerCoverIsScaledToItsLongerSide(): void
    {
        $wide = self::jpegOf(2000, 1000);

        $prepared = $this->preparer()->prepare($wide, 1000);
        self::assertTrue($prepared->isSuccess());

        self::assertSame('SCALED', $prepared->getValue()->bytes);
        self::assertSame('image/jpeg', $prepared->getValue()->mime);
        $argv = implode(' ', $this->commands[0]);
        self::assertStringContainsString('scale=1000:500:flags=lanczos', $argv);
        self::assertStringContainsString('-c:v mjpeg -pix_fmt yuvj420p', $argv);
        self::assertSame([], glob($this->scratch . '/*') ?: [], 'The scratch files are deleted.');
    }

    public function testZeroKeepsALargeCoverAtItsOwnSize(): void
    {
        $prepared = $this->preparer()->prepare(self::jpegOf(3000, 3000), 0);
        self::assertTrue($prepared->isSuccess());

        self::assertSame([], $this->commands);
        self::assertSame('image/jpeg', $prepared->getValue()->mime);
    }

    public function testAWebpCoverIsConvertedAtItsOwnSize(): void
    {
        // A WebP header of 30 by 20 pixels, as getimagesize reads one.
        $webp = 'RIFF' . pack('V', 30) . 'WEBPVP8X' . pack('V', 10) . "\x00\x00\x00\x00" . "\x1D\x00\x00" . "\x13\x00\x00";

        $prepared = $this->preparer()->prepare($webp, 1000);
        self::assertTrue($prepared->isSuccess());

        self::assertSame('SCALED', $prepared->getValue()->bytes);
        self::assertStringContainsString('scale=30:20:flags=lanczos', implode(' ', $this->commands[0]));
    }

    public function testAnImageItCannotReadIsRefused(): void
    {
        $prepared = $this->preparer()->prepare('not an image', 1000);

        self::assertTrue($prepared->isFailure());
        self::assertSame('The cover is not an image Tabularr can read', $prepared->getMessage());
    }

    /** A JPEG header that getimagesize reads as the given size. */
    private static function jpegOf(int $width, int $height): string
    {
        return "\xFF\xD8\xFF\xC0\x00\x11\x08" . pack('n', $height) . pack('n', $width) . "\x03\x01\x22\x00\x02\x11\x01\x03\x11\x01" . "\xFF\xD9";
    }

    private function preparer(): CoverImagePreparer
    {
        $this->scratch = $this->createTemporaryDirectory('cover-scratch');
        $temp = self::createStub(TempPathProvider::class);
        $temp->method('getProcessTempDir')->willReturn($this->scratch);
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $argv = $command->argv();
            $this->commands[] = $argv;
            file_put_contents((string) end($argv), 'SCALED');

            return Result::success();
        });

        return new CoverImagePreparer($runner, ToolPaths::offPath(), $temp, new ResultHandler(new SpyLogger()));
    }
}
