<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Joining;

use App\MediaProcessing\Joining\StretchLeadingPictures;
use PHPUnit\Framework\TestCase;
use Tests\Support\MatroskaBytes as Mkv;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Where two stretches of a trim on keyframes met, the second one showed broken pictures first, those its keyframe shows before itself. */
final class StretchLeadingPicturesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path;

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('stretch-pictures') . '/stretch.mkv';
    }

    /** Each of them becomes empty space of the same length, and every other byte of the stretch stays, in a cluster after the first too. */
    public function testThePicturesBeforeTheFirstKeyframeBecomeEmptySpace(): void
    {
        $file = fn(bool $taken): string => $this->stretch(
            self::cluster(0, self::block(2, 165, 'sound') . self::block(1, 160, 'KEYFRAME') . self::picture(80, 'second', $taken) . self::picture(0, 'first', $taken, grouped: true)),
            self::cluster(100, self::block(2, 87, 'sound 2') . self::picture(20, 'fourth', $taken) . self::block(1, 100, 'after') . self::block(1, 80, 'shown before the last')),
            self::cluster(2000, self::block(1, 160, 'NEXT KEYFRAME') . self::block(1, 80, 'its own leading picture')),
        );
        file_put_contents($this->path, $file(false));

        $taken = (new StretchLeadingPictures())->takeOut($this->path);

        self::assertTrue($taken->isSuccess(), $taken->getMessage());
        self::assertSame(3, $taken->getValue());
        self::assertSame(bin2hex($file(true)), bin2hex((string) file_get_contents($this->path)));
        self::assertSame(0, (new StretchLeadingPictures())->takeOut($this->path)->getValue());
    }

    public function testAFileThatDoesNotReadIsLeftAsItIs(): void
    {
        foreach (['no Matroska file', substr($this->stretch(self::cluster(0, self::block(1, 160, 'KEYFRAME') . self::block(1, 80, 'second'))), 0, -3)] as $bytes) {
            file_put_contents($this->path, $bytes);
            $taken = (new StretchLeadingPictures())->takeOut($this->path);
            self::assertTrue($taken->isFailure());
            self::assertStringStartsWith('Could not take out the pictures a stretch shows before its first keyframe', $taken->getMessage());
            self::assertSame($bytes, file_get_contents($this->path));
        }
        self::assertTrue((new StretchLeadingPictures())->takeOut($this->path . '-gone')->isFailure());
    }

    private function stretch(string ...$clusters): string
    {
        return Mkv::file(Mkv::element(Mkv::INFO, ''), Mkv::element(Mkv::TRACKS, Mkv::track(2, 2) . Mkv::track(1, 1)), ...$clusters);
    }

    private static function cluster(int $time, string $blocks): string
    {
        return Mkv::element(Mkv::CLUSTER, Mkv::element("\xE7", pack('N', $time)) . $blocks);
    }

    private static function block(int $track, int $time, string $data): string
    {
        return Mkv::element("\xA3", pack('Cn', 0x80 | $track, $time) . "\0" . $data);
    }

    /** A leading picture, or the empty space of its length once it was taken out, whose size is written in eight bytes and whose old bytes stand after it. */
    private static function picture(int $time, string $data, bool $taken, bool $grouped = false): string
    {
        $picture = $grouped ? Mkv::element("\xA0", Mkv::element("\xA1", pack('Cn', 0x81, $time) . "\0" . $data) . Mkv::element("\xFB", 'x')) : self::block(1, $time, $data);

        return $taken ? "\xEC\x01" . substr(pack('J', strlen($picture) - 9), 1) . substr($picture, 9) : $picture;
    }
}
