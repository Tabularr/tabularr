<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\MusicTags;

use App\MediaProcessing\MusicTags\EmbeddedPicture;
use App\MediaProcessing\MusicTags\MusicTagContents;
use App\MediaProcessing\MusicTags\MusicTagEdit;
use App\MediaProcessing\MusicTags\MusicTagFiles;
use App\MediaProcessing\MusicTags\MusicTagFormat;
use PHPUnit\Framework\TestCase;
use Tests\Support\MusicTags\MusicFixtures;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Writes a fixture to disk, runs the music tag writer over it, and hands back the copy's bytes. */
abstract class MusicTagFilesTestCase extends TestCase
{
    use CreatesTemporaryDirectories;

    protected string $folder;

    #[\Override]
    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('music-tags');
    }

    /** The file written under `$name`. */
    protected function file(string $name, string $bytes): string
    {
        $path = $this->folder . '/' . $name;
        file_put_contents($path, $bytes);

        return $path;
    }

    /** The format of a written file, which must be one. */
    protected function formatOf(string $path): MusicTagFormat
    {
        $format = (new MusicTagFiles())->formatOf($path);
        self::assertTrue($format->isSuccess());
        $value = $format->getValue();
        self::assertInstanceOf(MusicTagFormat::class, $value);

        return $value;
    }

    protected function read(string $path): MusicTagContents
    {
        $read = (new MusicTagFiles())->read($path, $this->formatOf($path));
        self::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
    }

    /** The bytes of the copy the writer made of `$path` with the edit. */
    protected function write(string $path, MusicTagEdit $edit): string
    {
        $target = $path . '.out';
        $written = (new MusicTagFiles())->write($path, $target, $this->formatOf($path), $edit);
        self::assertTrue($written->isSuccess(), $written->getMessage());

        return (string) file_get_contents($target);
    }

    /** The ReplayGain edit the tests write, with a cover when one is given. */
    protected static function gains(?string $cover = null): MusicTagEdit
    {
        return new MusicTagEdit(
            ['REPLAYGAIN_TRACK_GAIN' => '-6.20 dB', 'REPLAYGAIN_TRACK_PEAK' => '0.988556'],
            [],
            $cover === null ? null : new EmbeddedPicture(EmbeddedPicture::TYPE_FRONT_COVER, 'image/jpeg', $cover),
        );
    }

    /** @return non-empty-string */
    protected static function cover(): string
    {
        return MusicFixtures::jpeg();
    }
}
