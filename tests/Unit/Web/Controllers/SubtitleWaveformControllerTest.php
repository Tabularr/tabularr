<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LinkedFileRule;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\MediaFile;
use App\Library\Restore\TrashSourceResolver;
use App\MediaProcessing\Subtitles\Waveform\Waveform;
use App\MediaProcessing\Subtitles\Waveform\Waveforms;
use App\Web\Controllers\SubtitleWaveformController;
use App\Web\Http\Request;
use App\Web\Http\RequestTimeLimit;
use App\Web\Services\Files\PlayableFileLocator;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\InMemoryMountPointRecord;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;

/**
 * Mirrors: src/Web/Controllers/SubtitleWaveformController.php
 *
 * The waveform answers as bytes of a video the library holds, says how many it has for each
 * second, is never kept by the browser, and refuses a request with no video and a video whose
 * sound could not be read.
 */
final class SubtitleWaveformControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $library;
    private string $video;

    protected function setUp(): void
    {
        $this->library = $this->createTemporaryDirectory('waveform-controller');
        $this->video = $this->library . '/Episode.mkv';
        file_put_contents($this->video, 'video');
    }

    public function testTheWaveformOfAVideoAnswersAsBytes(): void
    {
        $waveforms = $this->createMock(Waveforms::class);
        $waveforms->expects(self::once())->method('of')->with(9, self::anything())->willReturn(Result::successWithObject(new Waveform("\x00\x80\xFF", 0)));

        $response = $this->controller($waveforms)->waveform(self::request(['media_file_id' => '9']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame("\x00\x80\xFF", $response->getBody());
        $headers = $response->getHeaders();
        self::assertSame('application/octet-stream', $headers['Content-Type'] ?? null);
        self::assertSame('no-store', $headers['Cache-Control'] ?? null);
        self::assertSame('100', $headers['X-Waveform-Rate'] ?? null);
    }

    public function testARequestWithNoVideoIsRefused(): void
    {
        $waveforms = $this->createMock(Waveforms::class);
        $waveforms->expects(self::never())->method('of');

        self::assertSame(400, $this->controller($waveforms)->waveform(self::request([]))->getStatusCode());
    }

    public function testAVideoTheLibraryDoesNotHoldIsNotRead(): void
    {
        $waveforms = $this->createMock(Waveforms::class);
        $waveforms->expects(self::never())->method('of');

        self::assertSame(404, $this->controller($waveforms)->waveform(self::request(['media_file_id' => '10']))->getStatusCode());
    }

    public function testASoundThatCouldNotBeReadSaysSo(): void
    {
        $waveforms = $this->createStub(Waveforms::class);
        $waveforms->method('of')->willReturn(Result::invalidArgumentFailure('The video has no audio track to draw.'));

        $response = $this->controller($waveforms)->waveform(self::request(['media_file_id' => '9']));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Tabularr could not read the sound of this video.', $response->getBody());
    }

    private function controller(Waveforms $waveforms): SubtitleWaveformController
    {
        $logger = $this->createStub(LoggerInterface::class);
        $files = $this->createStub(MediaFileRepository::class);
        $files->method('findFileById')->willReturnCallback(FileLookup::answering(fn(int $id): ?MediaFile => $id !== 9 ? null : new MediaFile(
            id: $id,
            mediaItemId: 1,
            libraryId: 1,
            filePath: $this->video,
            filename: basename($this->video),
            fileExtension: 'mkv',
            fileSize: 5,
            edgeHash: null,
            fileMtime: 0,
            deletedAt: null,
            deletedReason: null,
            createdAt: '',
        )));
        $libraries = $this->createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray([$this->library]));
        $locator = new PlayableFileLocator(
            $files,
            new LinkedFileRule($libraries, new ResultHandler($logger)),
            new TrashSourceResolver($logger, TrashLocationsFactory::forConfig($this->createStub(Config::class))),
            $logger,
            ProbeGuardFactory::probesEverything(),
            InMemoryMountPointRecord::noSharesAnywhere(),
            new ResultHandler($logger),
        );

        return new SubtitleWaveformController($locator, $waveforms, new RequestTimeLimit(), $logger);
    }

    /** @param array<string, string> $query */
    private static function request(array $query): Request
    {
        return new Request('GET', '/ui/subtitles/waveform', $query, [], [], []);
    }
}
