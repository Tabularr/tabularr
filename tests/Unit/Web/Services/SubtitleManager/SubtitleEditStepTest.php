<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use App\Realtime\Mercure\MercureSettings;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRouter;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Web\Services\SubtitleManager\SubtitleEditStep;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitleCleanStep;
use Tests\Support\Subtitles\BuildsSubtitlePreview;
use Tests\Support\Subtitles\SubtitleCleanerFactory;

/**
 * The Edit panel opens a track inside a library video from the embedded text cache, says the video
 * is being read until the track is there, and tells the editor what the video can show.
 */
#[CoversClass(SubtitleEditStep::class)]
final class SubtitleEditStepTest extends TestCase
{
    use BuildsSubtitleCleanStep;
    use BuildsSubtitlePreview;

    protected function setUp(): void
    {
        $this->buildLibrary();
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testATrackNobodyReadYetSaysTheVideoIsBeingReadAndOpensOnceItIs(): void
    {
        $key = $this->embeddedKey('333');

        $pending = $this->panel($key);

        self::assertSame('pending', $pending['state']);
        self::assertSame([], $pending['cues']);
        self::assertStringContainsString('/subtitles/embedded/', rawurldecode($pending['mercureUrl']), 'The page hears when the video was read.');

        $this->extracted([new EmbeddedTextTrack(2, '333', 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 't2.srt', 'srt')], ['t2.srt' => self::SRT_TEXT]);
        $ready = $this->panel($key);

        self::assertSame('ready', $ready['state']);
        self::assertNotSame([], $ready['cues']);
        self::assertSame(['srt', false], [$ready['format'], $ready['oneCueAtATime']]);
        self::assertStringContainsString('Track 2, SRT', $ready['name']);
    }

    /** A subtitle whose cues a person took away stays open, and says that no cue is left, so the person can bring one back. */
    public function testASubtitleWithNoCueLeftStaysInTheStep(): void
    {
        $key = $this->externalKey('.en.srt');
        $video = $this->locator()->locate($key)->getValue()->video;
        $answer = $this->answerOf($key, new SubtitleInventory([$video], [], [], false), ['cues' => []], [['key' => $key, 'reason' => SubtitleApplyRouter::REASON_NO_CUE_LEFT]]);

        self::assertSame('ready', $answer['panel']['state']);
        self::assertSame([['text' => 'No Cue Left', 'kind' => 'warn']], $answer['results'][$key]['chips']);
        self::assertFalse($answer['results'][$key]['changed']);
    }

    /** A page that holds the cues of the file gets none of them again, so a redraw of a long file is quick, until the file changes. */
    public function testTheCuesThePageHoldsAreLeftOutWhileTheFileIsTheSame(): void
    {
        $key = $this->externalKey('.en.srt');
        $inventory = new SubtitleInventory([$this->locator()->locate($key)->getValue()->video], [], [], false);
        $first = $this->answerOf($key, $inventory);
        $fingerprint = $first['results'][$key]['fingerprint'];

        $held = $this->answerOf($key, $inventory, ['fingerprint' => $fingerprint], [], [$key => $fingerprint['text'] ?? '']);
        self::assertNotNull($fingerprint);
        $changed = $this->answerOf($key, $inventory, ['fingerprint' => $fingerprint], [], [$key => str_repeat('0', 32)]);
        $another = $this->answerOf($key, $inventory, ['fingerprint' => $fingerprint], [], ['external:7:/media/other.srt' => $fingerprint['text'] ?? '']);

        self::assertFalse($first['panel']['cuesHeld']);
        self::assertSame(['ready', true, []], [$held['panel']['state'], $held['panel']['cuesHeld'], $held['panel']['cues']]);
        self::assertSame($fingerprint, $held['results'][$key]['fingerprint']);
        self::assertSame([false, $first['panel']['cues']], [$changed['panel']['cuesHeld'], $changed['panel']['cues']]);
        self::assertSame([false, $first['panel']['cues']], [$another['panel']['cuesHeld'], $another['panel']['cues']]);
    }

    /** The warnings of an MP4 are drawn only for a subtitle that goes into one. */
    public function testOnlyATrackInsideAnMp4ShowsOneCueAtATime(): void
    {
        self::assertFalse($this->panel($this->externalKey('.en.srt'))['oneCueAtATime']);
        mkdir($this->season . '/.tmp');
        $shown = [];
        foreach (['mkv', 'mp4', 'm4v', 'mov'] as $container) {
            $copy = $this->season . '/.tmp/Harbor Lights - S01E04 - The Tide Table.' . $container;
            file_put_contents($copy, 'copy');
            $shown[$container] = $this->waitingPanel($copy)['oneCueAtATime'];
        }

        self::assertSame(['mkv' => false, 'mp4' => true, 'm4v' => true, 'mov' => true], $shown);
    }

    /** @return array{focus: string, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, videoId: int, format: string, oneCueAtATime: bool, language: string, mercureUrl: string, cuesHeld: bool, cues: list<array{key: string, start: int, end: int, text: string}>} */
    private function panel(string $key): array
    {
        $located = $this->locator()->locate($key);
        self::assertTrue($located->isSuccess(), $located->getMessage());

        return $this->panelOf($key, new SubtitleInventory([$located->getValue()->video], [], [], false));
    }

    /** @return array{focus: string, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, videoId: int, format: string, oneCueAtATime: bool, language: string, mercureUrl: string, cuesHeld: bool, cues: list<array{key: string, start: int, end: int, text: string}>} */
    private function waitingPanel(string $copy): array
    {
        $video = $this->locator()->locate($this->externalKey('.en.srt'))->getValue()->video;
        $source = (new SubtitleInventoryFactory())->waitingTrack(new WaitingVideoTrack(41, $video->videoId, $video->path, $copy, 0, '', 'eng', 'en', 'srt', false, false, new SourceFingerprint(4, 1)));

        return $this->panelOf($source->key(), new SubtitleInventory([new VideoSubtitles($video->videoId, $video->path, $video->titleName, $video->season, $video->episodes, $video->entryTitle, $video->runtimeSeconds, $video->fingerprint, [$source])], [], [], false));
    }

    /** @return array{focus: string, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, videoId: int, format: string, oneCueAtATime: bool, language: string, mercureUrl: string, cuesHeld: bool, cues: list<array{key: string, start: int, end: int, text: string}>} */
    private function panelOf(string $key, SubtitleInventory $inventory): array
    {
        return $this->answerOf($key, $inventory)['panel'];
    }

    /**
     * @param array<string, mixed> $choices what the page sends beside the subtitle's key
     * @param list<array{key: string, reason: string}> $refused
     * @param array<string, string> $held
     * @return array{panel: array{focus: string, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, videoId: int, format: string, oneCueAtATime: bool, language: string, mercureUrl: string, cuesHeld: bool, cues: list<array{key: string, start: int, end: int, text: string}>}, results: array<string, array{chips: list<array{text: string, kind: string}>, changed: bool, fingerprint: array{size: int, mtime: int}|null}>, focus: string}
     */
    private function answerOf(string $key, SubtitleInventory $inventory, array $choices = [], array $refused = [], array $held = []): array
    {
        $trackText = self::createStub(SubtitleTrackText::class);
        $trackText->method('read')->willReturn(Result::successWithString(self::SRT_TEXT));
        $logger = self::createStub(LoggerInterface::class);
        $step = new SubtitleEditStep(
            $this->stepTextReader($this->reader(), $this->library, $trackText),
            SubtitleCleanerFactory::cueEditor(),
            new ResultHandler($logger),
            $logger,
            new MercureSettings('http://hub.test/.well-known/mercure', null, null, true, 'http://hub.test/.well-known/mercure'),
            new LanguageUtils(),
        );
        $request = SubtitleApplyRequest::fromArray(['action' => 'edit', 'sources' => [['key' => $key, ...$choices]], 'options' => []]);
        self::assertTrue($request->isSuccess(), $request->getMessage());

        return $step->panel($request->getValue(), new SubtitleApplyRouting([], $refused), $inventory, [], $key, $held);
    }
}
