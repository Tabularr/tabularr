<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Streaming\MatroskaLayout;
use PHPUnit\Framework\TestCase;
use Tests\Support\MatroskaBytes as Mkv;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The parts of a Matroska file an edit of its header can change are found from the file's own elements. */
final class MatroskaLayoutTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $file;

    protected function setUp(): void
    {
        $this->file = $this->createTemporaryDirectory('matroska-layout') . '/file.mkv';
    }

    /** Everything but the content of the clusters is found, the part a SeekHead names at the end included. */
    public function testTheHeaderAndWhatASeekHeadNamesAtTheEndAreFound(): void
    {
        $tracks = Mkv::element(Mkv::TRACKS, Mkv::track(1, 1) . Mkv::track(2, 2));
        $clusters = Mkv::cluster(0, str_repeat('a', 500)) . Mkv::cluster(40, str_repeat('b', 500));
        $seekHead = self::seekHead(Mkv::TAGS, strlen(self::seekHead(Mkv::TAGS, 0) . $tracks . $clusters));
        $bytes = $this->write($seekHead, $tracks, $clusters, Mkv::element(Mkv::TAGS, 'tags'), Mkv::element(Mkv::VOID, 'empty'));

        $layout = MatroskaLayout::read($this->file);

        self::assertNotNull($layout);
        self::assertTrue($layout->whole);
        self::assertSame([2, strlen($bytes)], [$layout->tracks, $layout->fileBytes]);
        $cluster = strpos($bytes, Mkv::CLUSTER);
        self::assertSame([
            ['start' => 0, 'end' => (int) $cluster + 16],
            ['start' => (int) strpos($bytes, Mkv::TAGS, (int) $cluster), 'end' => strlen($bytes)],
        ], $layout->spans);
    }

    /** A file without a SeekHead is read to its end, past a cluster of unknown size too. */
    public function testAFileWithoutASeekHeadIsReadToItsEnd(): void
    {
        $open = Mkv::CLUSTER . "\x01\xFF\xFF\xFF\xFF\xFF\xFF\xFF" . Mkv::element("\xE7", "\0") . Mkv::element("\xA3", str_repeat('a', 300));
        $bytes = $this->write(Mkv::element(Mkv::TRACKS, Mkv::track(1, 1)), $open, $open, Mkv::element(Mkv::CUES, 'cues'));

        $layout = MatroskaLayout::read($this->file);

        self::assertNotNull($layout);
        self::assertTrue($layout->whole);
        self::assertCount(3, $layout->spans);
        self::assertSame(['start' => (int) strpos($bytes, Mkv::CUES), 'end' => strlen($bytes)], $layout->spans[2]);
    }

    /** A SeekHead that names another SeekHead at the end leads to the tracks there. */
    public function testASeekHeadNamedByASeekHeadIsFollowed(): void
    {
        $cluster = Mkv::cluster(0, 'sound');
        $front = strlen(self::seekHead(Mkv::SEEK_HEAD, 0) . $cluster);
        $second = self::seekHead(Mkv::TRACKS, $front + strlen(self::seekHead(Mkv::TRACKS, 0)));
        $this->write(self::seekHead(Mkv::SEEK_HEAD, $front), $cluster, $second, Mkv::element(Mkv::TRACKS, Mkv::track(1, 1)));

        self::assertSame(1, MatroskaLayout::read($this->file)?->tracks);
    }

    /** Clusters after an element that a SeekHead names are more than is kept, and the layout says so. */
    public function testClustersAfterANamedElementAreNotCalledWhole(): void
    {
        $cluster = Mkv::cluster(0, 'sound');
        $this->write(self::seekHead(Mkv::TAGS, strlen(self::seekHead(Mkv::TAGS, 0) . $cluster)), $cluster, Mkv::element(Mkv::TAGS, 'tags'), $cluster, $cluster);

        self::assertFalse(MatroskaLayout::read($this->file)?->whole);
    }

    public function testAFileThatIsNoMatroskaHasNoLayout(): void
    {
        file_put_contents($this->file, 'no Matroska file');

        self::assertNull(MatroskaLayout::read($this->file));
        self::assertNull(MatroskaLayout::read($this->file . '.gone'));
    }

    private function write(string ...$elements): string
    {
        $bytes = Mkv::file(...$elements);
        file_put_contents($this->file, $bytes);

        return $bytes;
    }

    private static function seekHead(string $id, int $position): string
    {
        return Mkv::element(Mkv::SEEK_HEAD, Mkv::element("\x4D\xBB", Mkv::element("\x53\xAB", $id) . Mkv::element("\x53\xAC", pack('N', $position))));
    }
}
