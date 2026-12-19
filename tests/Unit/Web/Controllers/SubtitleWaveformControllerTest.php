<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LinkedFileRule;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Models\MediaFile;
use App\Library\Restore\TrashSourceResolver;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileRefusal;
use App\MediaProcessing\Subtitles\Waveform\Waveform;
use App\MediaProcessing\Subtitles\Waveform\WaveformLookup;
use App\MediaProcessing\Subtitles\Waveform\WaveformReadOutcome;
use App\MediaProcessing\Subtitles\Waveform\Waveforms;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;
use App\Realtime\Mercure\MercurePublisher;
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
 * The waveform answers as bytes of a video the library holds, of the audio track the subtitle's
 * language chooses, says how many it has for each second, and is never kept by the browser. A
 * waveform read here tells every other page on the video's topic, a page that joins a read hears
 * how far it got, a page stops waiting through the release, and a request with no video, a video
 * with no audio track, and a sound that could not be read are refused.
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

    public function testAKeptWaveformAnswersAsBytes(): void
    {
        $waveforms = $this->createMock(Waveforms::class);
        $waveforms->expects(self::once())->method('lookup')->with(9, self::anything(), null)->willReturn(self::found(new Waveform("\x00\x80\xFF", 0)));
        $waveforms->expects(self::never())->method('readFor');

        $response = $this->controller($waveforms)->waveform(self::request(['media_file_id' => '9']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame("\x00\x80\xFF", $response->getBody());
        $headers = $response->getHeaders();
        self::assertSame('application/octet-stream', $headers['Content-Type'] ?? null);
        self::assertSame('no-store', $headers['Cache-Control'] ?? null);
        self::assertSame('100', $headers['X-Waveform-Rate'] ?? null);
    }

    public function testTheSubtitlesLanguageChoosesTheTrack(): void
    {
        $waveforms = $this->createMock(Waveforms::class);
        $waveforms->expects(self::once())->method('lookup')->with(9, self::anything(), 'JA')->willReturn(self::found(new Waveform("\x01", 1)));

        self::assertSame(200, $this->controller($waveforms)->waveform(self::request(['media_file_id' => '9', 'language' => 'jpn']))->getStatusCode());
    }

    public function testAWaveformReadHereAnswersAsBytesAndTellsTheOtherPages(): void
    {
        $waveforms = $this->createMock(Waveforms::class);
        $waveforms->method('lookup')->willReturn(self::found(null));
        $waveforms->expects(self::once())->method('readFor')->with(9, self::anything(), self::anything(), 'page-a')
            ->willReturnCallback(static function (int $id, string $path, WaveformLookup $lookup, string $page, \Closure $onProgress): Result {
                $onProgress(0, 22);

                return Result::successWithObject(WaveformReadOutcome::read(new Waveform("\x07", 1)));
            });
        $published = [];

        $response = $this->controller($waveforms, $published)->waveform(self::request(['media_file_id' => '9', 'page' => 'page-a', 'read' => '1']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame("\x07", $response->getBody());
        self::assertSame([
            ['/subtitles/waveform/9', MercureEvents::WAVEFORM_READ_PROGRESS, 0],
            ['/subtitles/waveform/9', MercureEvents::WAVEFORM_READ_ENDED, true],
        ], $published);
    }

    public function testAFirstAskWaitsForTheWaveformAndNamesItsTrackWithoutReading(): void
    {
        $waveforms = $this->createMock(Waveforms::class);
        $waveforms->method('lookup')->willReturn(self::found(null));
        $waveforms->expects(self::once())->method('wait')->with(9, 1, 'page-a');
        $waveforms->expects(self::never())->method('readFor');
        $waveforms->method('progressOf')->willReturn(['read_minutes' => 0, 'total_minutes' => null]);

        $response = $this->controller($waveforms)->waveform(self::request(['media_file_id' => '9', 'page' => 'page-a']));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame(['audio_stream' => 1, 'read_minutes' => 0, 'total_minutes' => null], self::data($response->getBody()));
    }

    public function testAPageThatJoinsAReadHearsHowFarItGot(): void
    {
        $waveforms = $this->createMock(Waveforms::class);
        $waveforms->method('lookup')->willReturn(self::found(null));
        $waveforms->method('readFor')->willReturn(Result::successWithObject(WaveformReadOutcome::joined()));
        $waveforms->expects(self::once())->method('progressOf')->with(9, 1)->willReturn(['read_minutes' => 12, 'total_minutes' => 185]);

        $response = $this->controller($waveforms)->waveform(self::request(['media_file_id' => '9', 'page' => 'page-b', 'read' => '1']));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame(['audio_stream' => 1, 'read_minutes' => 12, 'total_minutes' => 185], self::data($response->getBody()));
    }

    public function testAReadNoPageWaitsForAnyLongerAnswersNothing(): void
    {
        $waveforms = $this->createStub(Waveforms::class);
        $waveforms->method('lookup')->willReturn(self::found(null));
        $waveforms->method('readFor')->willReturn(Result::successWithObject(WaveformReadOutcome::stopped()));
        $published = [];

        self::assertSame(204, $this->controller($waveforms, $published)->waveform(self::request(['media_file_id' => '9', 'page' => 'page-a', 'read' => '1']))->getStatusCode());
        self::assertSame([], $published);
    }

    public function testAPageStopsWaitingForTheVideo(): void
    {
        $waveforms = $this->createMock(Waveforms::class);
        $waveforms->expects(self::once())->method('release')->with(9, 'page-a');

        $response = $this->controller($waveforms)->release(new Request('POST', '/ui/subtitles/waveform/release', [], [], ['media_file_id' => '9', 'page' => 'page-a']));

        self::assertSame(204, $response->getStatusCode());
    }

    public function testARequestWithNoVideoIsRefused(): void
    {
        $waveforms = $this->createMock(Waveforms::class);
        $waveforms->expects(self::never())->method('lookup');

        self::assertSame(400, $this->controller($waveforms)->waveform(self::request([]))->getStatusCode());
    }

    public function testAVideoTheLibraryDoesNotHoldIsNotRead(): void
    {
        $waveforms = $this->createMock(Waveforms::class);
        $waveforms->expects(self::never())->method('lookup');

        self::assertSame(404, $this->controller($waveforms)->waveform(self::request(['media_file_id' => '10']))->getStatusCode());
    }

    public function testAVideoWithNoAudioTrackSaysSo(): void
    {
        $waveforms = $this->createStub(Waveforms::class);
        $waveforms->method('lookup')->willReturn(Result::invalidArgumentFailure('The video has no audio track to draw.')->withFailureReason(SpeechProfileRefusal::NoAudio));

        $response = $this->controller($waveforms)->waveform(self::request(['media_file_id' => '9']));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('The video has no audio track, so it has no sound to draw.', $response->getBody());
    }

    public function testASoundThatCouldNotBeReadSaysSoToEveryPage(): void
    {
        $waveforms = $this->createStub(Waveforms::class);
        $waveforms->method('lookup')->willReturn(self::found(null));
        $waveforms->method('readFor')->willReturn(Result::commandFailure('FFmpeg could not read the audio.'));
        $published = [];

        $response = $this->controller($waveforms, $published)->waveform(self::request(['media_file_id' => '9', 'read' => '1']));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Tabularr could not read the sound of this video.', $response->getBody());
        self::assertSame([['/subtitles/waveform/9', MercureEvents::WAVEFORM_READ_ENDED, false]], $published);
    }

    private static function data(string $body): mixed
    {
        $decoded = json_decode($body, true);

        return is_array($decoded) ? ($decoded['data'] ?? null) : null;
    }

    /** @return Result<WaveformLookup> */
    private static function found(?Waveform $kept): Result
    {
        return Result::successWithObject(new WaveformLookup(new SpeechAudioTrack(1, 'aac', 2, 'stereo', 'EN', ''), 5, 0, $kept));
    }

    /** @param list<array{string, string, int|bool}> $published */
    private function controller(Waveforms $waveforms, array &$published = []): SubtitleWaveformController
    {
        $publisher = $this->createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(static function (string $topic, MercureEvent $event) use (&$published): Result {
            $payload = $event->toArray();
            $published[] = [$topic, $event->eventType(), $payload['read'] ?? $payload['read_minutes'] ?? 0];

            return Result::success();
        });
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

        return new SubtitleWaveformController($locator, $waveforms, new RequestTimeLimit(), new LanguageUtils(), $publisher, new ResultHandler($logger), $logger);
    }

    /** @param array<string, string> $query */
    private static function request(array $query): Request
    {
        return new Request('GET', '/ui/subtitles/waveform', $query, [], [], []);
    }
}
