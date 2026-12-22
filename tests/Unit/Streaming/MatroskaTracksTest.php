<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\MatroskaTracks;
use PHPUnit\Framework\TestCase;
use Tests\Support\MatroskaBytes as Mkv;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** What a Matroska file says of its tracks is read from its header alone. */
final class MatroskaTracksTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $file;

    protected function setUp(): void
    {
        $this->file = $this->createTemporaryDirectory('matroska-tracks') . '/file.mkv';
    }

    public function testEachTracksFieldsAreReadInTheOrderTheFileListsThem(): void
    {
        file_put_contents($this->file, Mkv::file(
            Mkv::element(Mkv::INFO, ''),
            Mkv::element(Mkv::TRACKS, Mkv::track(1, 1) . Mkv::track(2, 2, ["\x22\xB5\x9D" => 'es-419', "\xB9" => "\0"])),
            Mkv::cluster(0, 'sound'),
        ));

        $tracks = MatroskaTracks::read($this->file)->getValue();

        self::assertCount(2, $tracks);
        self::assertArrayNotHasKey(MatroskaTracks::ID_LANGUAGE_BCP47, $tracks[0]);
        self::assertSame(['es-419', "\0"], [$tracks[1][MatroskaTracks::ID_LANGUAGE_BCP47], $tracks[1][MatroskaTracks::ID_ENABLED]]);
    }

    /** mkvpropedit writes the tracks at the end of a file whose header has no room for them, and the SeekHead says where. */
    public function testTracksAfterTheClustersAreFoundWhereTheSeekHeadSays(): void
    {
        $cluster = Mkv::cluster(0, 'sound');
        $seekHead = static fn(int $position): string => Mkv::element(Mkv::SEEK_HEAD, Mkv::element("\x4D\xBB", Mkv::element("\x53\xAB", Mkv::TRACKS) . Mkv::element("\x53\xAC", pack('N', $position))));
        $position = strlen($seekHead(0)) + strlen($cluster);
        $tracks = Mkv::element(Mkv::TRACKS, Mkv::track(1, 2, ["\x53\x6E" => 'Late']));

        file_put_contents($this->file, Mkv::file($seekHead($position), $cluster, $tracks));
        self::assertSame('Late', MatroskaTracks::read($this->file)->getValue()[0][MatroskaTracks::ID_NAME] ?? null);

        // A SeekHead that names the cluster in place of the tracks is followed once and no further.
        file_put_contents($this->file, Mkv::file($seekHead($position - strlen($cluster)), $cluster));
        self::assertTrue(MatroskaTracks::read($this->file)->isFailure());
    }

    public function testAFileWithoutTracksIsAFailure(): void
    {
        foreach (['', 'no Matroska file', Mkv::file(Mkv::cluster(0, 'sound'))] as $bytes) {
            file_put_contents($this->file, $bytes);
            self::assertStringContainsString('its header lists none', MatroskaTracks::read($this->file)->getMessage());
        }
        self::assertTrue(MatroskaTracks::read($this->file . '.gone')->isFailure());
    }
}
