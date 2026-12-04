<?php

declare(strict_types=1);

namespace Tests\Unit\ImageCache;

use App\Config\SettingsRegistry;
use App\ImageCache\CoverImage;
use App\ImageCache\OversizedPoster;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A poster is written smaller only where the process has room to decode it, because a source can
 * send a few kilobytes of PNG that decode to hundreds of megabytes, and running out ends the request
 * that stores the poster, at every look.
 */
final class OversizedPosterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $folder = '';

    protected function setUp(): void
    {
        if (!function_exists('imagecreatefromstring')) {
            self::markTestSkipped('GD is not loaded.');
        }
        $this->folder = $this->createTemporaryDirectory('oversized-poster');
    }

    public function testAPictureTooLargeForTheMemoryLeftComesBackAsItCame(): void
    {
        $file = $this->folder . '/large.png';
        file_put_contents($file, self::transparentPng(3000, 3000));

        [$exit, $output, $errors] = $this->shrinkIn('96M', $file);

        self::assertSame(0, $exit, 'The shrink ran out of memory: ' . $errors);
        self::assertSame('image/png ' . filesize($file), $output);
    }

    public function testAPictureThatFitsIsWrittenAtThePosterWidthOnWhite(): void
    {
        $image = OversizedPoster::shrink(new CoverImage(self::transparentPng(1000, 1500, true), 'image/png'));

        self::assertSame('image/jpeg', $image->contentType);
        $written = imagecreatefromstring($image->body);
        self::assertNotFalse($written);
        self::assertSame(SettingsRegistry::ARTWORK_POSTER_WIDTH_PX, imagesx($written));
        self::assertSame(750, imagesy($written));
        $corner = imagecolorsforindex($written, (int) imagecolorat($written, 3, 3));
        $center = imagecolorsforindex($written, (int) imagecolorat($written, 250, 375));
        self::assertGreaterThan(245, min($corner['red'], $corner['green'], $corner['blue']), 'The transparent part is white.');
        self::assertGreaterThan(230, $center['red']);
        self::assertLessThan(25, $center['green']);
    }

    public function testAPosterOfTheProviderSizeIsWrittenSmaller(): void
    {
        $picture = imagecreatetruecolor(680, 1000);
        self::assertNotFalse($picture);
        for ($y = 0; $y < 1000; $y += 10) {
            imagefilledrectangle($picture, 0, $y, 679, $y + 9, (int) imagecolorallocate($picture, $y % 256, 80, 160));
        }
        ob_start();
        imagejpeg($picture, null, 95);
        $jpeg = (string) ob_get_clean();

        $image = OversizedPoster::shrink(new CoverImage($jpeg, 'image/jpeg'));

        self::assertSame('image/jpeg', $image->contentType);
        self::assertLessThan(strlen($jpeg), strlen($image->body));
        self::assertSame([SettingsRegistry::ARTWORK_POSTER_WIDTH_PX, 735], array_slice((array) getimagesizefromstring($image->body), 0, 2));
    }

    /**
     * Runs the shrink of a file in a PHP of its own with that memory limit.
     *
     * @return array{int|null, string, string}
     */
    private function shrinkIn(string $memoryLimit, string $file): array
    {
        $code = 'require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';'
            . '$in = new \\App\\ImageCache\\CoverImage((string) file_get_contents(' . var_export($file, true) . '), "image/png");'
            . '$out = \\App\\ImageCache\\OversizedPoster::shrink($in);'
            . 'echo $out->contentType, " ", strlen($out->body);';
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=' . $memoryLimit, '-r', $code]);
        $process->run();

        return [$process->getExitCode(), $process->getOutput(), $process->getErrorOutput()];
    }

    /**
     * A PNG with an alpha channel, transparent but for a red middle, and with a band of noise at its
     * foot where `$noisy`, so a JPEG of it is smaller.
     */
    private static function transparentPng(int $width, int $height, bool $noisy = false): string
    {
        $picture = imagecreatetruecolor(max(1, $width), max(1, $height));
        self::assertNotFalse($picture);
        imagealphablending($picture, false);
        imagesavealpha($picture, true);
        imagefill($picture, 0, 0, (int) imagecolorallocatealpha($picture, 0, 0, 0, 127));
        imagefilledrectangle($picture, intdiv($width, 4), intdiv($height, 4), intdiv($width * 3, 4), intdiv($height * 3, 4), (int) imagecolorallocate($picture, 255, 0, 0));
        mt_srand(7);
        for ($y = $noisy ? $height - 300 : $height; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                imagesetpixel($picture, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        ob_start();
        imagepng($picture, null, 9);

        return (string) ob_get_clean();
    }
}
