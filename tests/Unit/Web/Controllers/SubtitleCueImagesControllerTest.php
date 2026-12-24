<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextCachePruner;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\ImageTrackCopier;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\ImageTracks;
use App\MediaProcessing\Subtitles\Ocr\CueImages;
use App\MediaProcessing\Subtitles\Ocr\DvbSubReader;
use App\MediaProcessing\Subtitles\Ocr\PgsReader;
use App\MediaProcessing\Subtitles\Ocr\VobSubReader;
use App\Web\Controllers\SubtitleCueImagesController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitlePreview;
use Tests\Support\Subtitles\PictureTrackBytes;

/**
 * Mirrors: src/Web/Controllers/SubtitleCueImagesController.php
 *
 * The images of the cues asked for come as PNGs, for a video the library holds alone, and a cue, a track, or
 * a video that does not exist gets a plain answer.
 */
final class SubtitleCueImagesControllerTest extends TestCase
{
    use BuildsSubtitlePreview;

    protected function setUp(): void
    {
        $this->buildLibrary();
        // The video's second subtitle track is its PGS one, whose copy the step had made when it opened.
        $key = EmbeddedTextKey::forFile($this->videoId, (string) realpath($this->video), 1);
        self::assertNotNull($key);
        self::assertTrue($this->embeddedStore->ensureEntryDirectory($key));
        $file = $this->embeddedStore->entryDirectory($key) . '/images.sup';
        file_put_contents($file, PictureTrackBytes::pgs([[1000, 2000, PictureTrackBytes::lines([4])], [3000, 4000, PictureTrackBytes::lines([5, 2], [1 => 3])]]));
        self::assertTrue($this->embeddedStore->writeImages($key, self::images()->map($file)->getValue())->isSuccess());
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testTheImagesOfTheCuesAskedForComeAsPngs(): void
    {
        $response = $this->ask(['cues' => '1,0,1']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaders()['Cache-Control'] ?? null);
        $data = Json::decodeValue($response->getBody(), $problem);
        self::assertIsArray($data);
        self::assertIsArray($data['data']);
        self::assertIsArray($data['data']['images']);
        self::assertSame([0, 1], array_keys($data['data']['images']));
        self::assertSame([false, true], array_column($data['data']['images'], 'own'));
        $first = $data['data']['images'][0];
        self::assertIsArray($first);
        self::assertSame([22, 14], [$first['width'], $first['height']]);
        self::assertIsString($first['png']);
        self::assertStringStartsWith("\x89PNG", (string) base64_decode($first['png'], true));
    }

    /** @return array<string, array{0: array<string, string>, 1: int, 2: string}> */
    public static function refusals(): array
    {
        return [
            'a cue the track does not have' => [['cues' => '7'], 404, 'The subtitle track has no cue 8.'],
            'a track the video does not have' => [['track' => '9'], 404, 'The video has no such image-based subtitle track.'],
            'a track that holds text' => [['track' => '0'], 404, 'The video has no such image-based subtitle track.'],
            'a track whose copy was cleared away' => [['track' => '2'], 409, 'The images of the track have to be read again.'],
            'a file no library holds' => [['media_file_id' => '99999'], 404, 'File not found'],
            'no cue' => [['cues' => ''], 400, 'A media_file_id, a track, and up to 60 cues are required'],
            'a cue that is no number' => [['cues' => '1,../2'], 400, 'A media_file_id, a track, and up to 60 cues are required'],
            'more cues than a request may ask for' => [['cues' => implode(',', range(0, 60))], 400, 'A media_file_id, a track, and up to 60 cues are required'],
        ];
    }

    /** @param array<string, string> $query */
    #[DataProvider('refusals')]
    public function testWhatDoesNotExistGetsAPlainAnswer(array $query, int $status, string $message): void
    {
        $response = $this->ask($query);

        self::assertSame($status, $response->getStatusCode());
        self::assertStringContainsString('"message":"' . $message . '"', $response->getBody());
    }

    public function testAVideoThatChangedHasItsTrackReadAgain(): void
    {
        file_put_contents($this->video, 'another version of the video');

        self::assertSame(409, $this->ask([])->getStatusCode());
    }

    /** @param array<string, string> $query */
    private function ask(array $query): Response
    {
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);
        $launcher = self::createStub(EmbeddedTextExtractionLauncher::class);
        $launcher->method('launch')->willReturn(Result::success());
        $tracks = new ImageTracks($this->embeddedStore, $launcher, new EmbeddedTextCachePruner($this->embeddedStore), self::createStub(ImageTrackCopier::class), self::images(), $handler, $logger);

        return new SubtitleCueImagesController($this->playableFileLocator(), $tracks, $this->inventoryService(), $handler, $logger)
            ->images(new Request('GET', '/ui/subtitles/cue-images', $query + ['media_file_id' => (string) $this->videoId, 'track' => '1', 'cues' => '0'], []));
    }

    private static function images(): CueImages
    {
        return new CueImages(new PgsReader(), new VobSubReader(), new DvbSubReader());
    }
}
