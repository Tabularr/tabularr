<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Conversion;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Conversion\DvdSubtitleInputs;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Dvd\DvdFolder;
use App\MediaProcessing\Subtitles\Dvd\DvdSubtitles;
use App\MediaProcessing\Subtitles\Dvd\DvdSubtitleStream;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedSubtitleReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;

/** The files a conversion hands to mkvmerge for the subtitles of a DVD's VOB file, and that none is left behind. */
final class DvdSubtitleInputsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testEachTrackOfAVobIsAFileThatDeleteRemoves(): void
    {
        $inputs = $this->inputs(new DvdSubtitles([new DvdSubtitleStream(0x20, 'en', [], 576), new DvdSubtitleStream(0x21, 'fr', [], 576)]), true);

        $made = $inputs->of(new TaskRunFile('/library/VTS_01_1.VOB'))->getValue();

        self::assertSame('', $made['gap']);
        $files = $made['files'];
        self::assertNotNull($files);
        self::assertCount(2, $files);
        foreach ($files as $file) {
            self::assertFileExists($file);
        }
        $inputs->delete($files);
        foreach ($files as $file) {
            self::assertFileDoesNotExist($file);
        }
    }

    /** A VOB that its IFO file describes and that holds no subtitle is told apart from one no IFO file describes. */
    public function testAVobWithNoSubtitleAndOneWithNoIfoFileDiffer(): void
    {
        self::assertSame(['files' => [], 'gap' => ''], $this->inputs(new DvdSubtitles([]), true)->of(new TaskRunFile('/library/VTS_01_1.VOB'))->getValue());
        self::assertSame(['files' => null, 'gap' => 'No IFO.'], $this->inputs(new DvdSubtitles([], 'No IFO.'), true)->of(new TaskRunFile('/library/VTS_01_1.VOB'))->getValue());
        self::assertSame(['files' => null, 'gap' => ''], $this->inputs(new DvdSubtitles([], 'No IFO.'), true)->of(new TaskRunFile('/library/Movie.avi'))->getValue());
    }

    public function testATrackThatCannotBeWrittenFailsAndLeavesNoFile(): void
    {
        $result = $this->inputs(new DvdSubtitles([new DvdSubtitleStream(0x20, 'en', [], 576)]), false)->of(new TaskRunFile('/library/VTS_01_1.VOB'));

        self::assertTrue($result->isFailure());
        self::assertSame('Could not read the subtitles of the DVD', $result->getMessage());
    }

    private function inputs(DvdSubtitles $dvd, bool $written): DvdSubtitleInputs
    {
        $folder = self::createStub(DvdFolder::class);
        $folder->method('subtitlesOf')->willReturn($dvd);
        $reader = self::createStub(EmbeddedSubtitleReader::class);
        $reader->method('extractDvdTracks')->willReturnCallback(
            /** @param list<array{stream: DvdSubtitleStream, file: string}> $tracks */
            static function (string $vob, array $tracks) use ($written): Result {
                foreach ($tracks as $track) {
                    file_put_contents($track['file'], 'index');
                }

                return $written ? Result::success() : Result::fileSystemFailure('No space left on device');
            },
        );

        return new DvdSubtitleInputs($folder, $reader, TempPathProviderFactory::under($this->createTemporaryDirectory('dvd-inputs')), self::createStub(OutputTempPathProvider::class), self::createStub(ResultHandler::class));
    }
}
