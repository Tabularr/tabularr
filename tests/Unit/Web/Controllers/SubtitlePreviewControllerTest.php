<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppDataRoot;
use App\Core\Files\UploadStaging;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleStaging;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use App\Realtime\Mercure\MercureSettings;
use App\Web\Controllers\SubtitlePreviewController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\SubtitlePreviewPresenter;
use App\Web\Services\Subtitles\ReceivedSubtitlePreviewFactory;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitlePreview;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Covers {@see SubtitlePreviewController} through the real templates: the column for each
 * state, the raw view, and the file a source serves to the player and as a download.
 */
final class SubtitlePreviewControllerTest extends TestCase
{
    use BuildsSubtitlePreview;

    protected function setUp(): void
    {
        $this->buildLibrary();
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testAnExternalFileRendersItsCuesPlayerAndActions(): void
    {
        $response = $this->controller()->preview($this->get(['source' => $this->externalKey('.en.srt')]));
        $html = $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('data-on-mount="subtitle-preview.mount"', $html);
        self::assertStringContainsString('data-video-id="' . $this->videoId . '"', $html);
        self::assertStringContainsString('data-player-kind="text"', $html);
        self::assertStringContainsString('<tr data-start="1000" data-end="2500">', $html);
        self::assertStringContainsString('<td class="sp-text is-italic"><span class="sp-cue-line">The tide table says</span></td>', $html);
        self::assertStringContainsString('00:00:01,000', $html);
        self::assertStringContainsString('1.5s', $html);
        self::assertStringContainsString('&amp;download=1', $html);
        self::assertStringContainsString('0:00:01 to 0:00:04 of 0:00:10', $html);
        self::assertStringNotContainsString('data-mercure-url', $html);
        self::assertStringNotContainsString('is-collapsed', $html);
    }

    public function testTheSplitLayoutHasNoHeadingOrRailAndSetsItsActionsOverTheCues(): void
    {
        $html = $this->controller()->preview($this->get(['source' => $this->externalKey('.en.srt'), 'layout' => 'split', 'collapsed' => '1']))->getBody();

        self::assertStringContainsString('class="subtitle-preview subtitle-preview--split"', $html);
        self::assertStringContainsString('&amp;layout=split"', $html);
        self::assertStringContainsString('aria-label="Raw file"', $html);
        self::assertStringContainsString('<tr data-start="1000" data-end="2500">', $html);
        self::assertStringNotContainsString('sp-rail', $html);
        self::assertStringNotContainsString('subtitle-preview.collapse', $html);
        self::assertStringNotContainsString('sp-head', $html);
        self::assertStringNotContainsString('sp-file', $html);
        self::assertMatchesRegularExpression('~<div class="sp-tools">.*data-action-change="subtitle-preview.follow".*<span class="sp-actions">.*data-action="preview.open".*</div>~s', $html);
    }

    public function testTheSplitLayoutKeepsItsActionsWhenTheCuesCannotBeShown(): void
    {
        $html = $this->controller()->preview($this->get(['source' => $this->externalKey('.idx'), 'layout' => 'split']))->getBody();

        self::assertStringContainsString('<div class="sp-tools">', $html);
        self::assertStringContainsString('data-tooltip="This subtitle has no file to download"', $html);
        self::assertStringNotContainsString('subtitle-preview.search', $html);
    }

    public function testAPendingTrackWaitsOnItsVideosTopicAndOffersCheckAgain(): void
    {
        $html = $this->controller()->preview($this->get(['source' => $this->embeddedKey('333')]))->getBody();

        self::assertStringContainsString('data-state="pending"', $html);
        self::assertStringContainsString('data-mercure-url="/.well-known/mercure?match=%2Fsubtitles%2Fembedded%2F' . $this->videoId . '"', $html);
        self::assertStringContainsString('data-action="subtitle-preview.refresh"', $html);
        self::assertStringNotContainsString('<table', $html);
    }

    public function testAnUnreadableSourceShowsItsReasonAndNoTools(): void
    {
        $html = $this->controller()->preview($this->get(['source' => $this->externalKey('.idx')]))->getBody();

        self::assertStringContainsString('The preview cannot read VobSub subtitles, which are pictures.', $html);
        self::assertStringNotContainsString('sp-tools', $html);
        self::assertStringContainsString('data-tooltip="This subtitle has no file to download"', $html);
    }

    public function testASourceThatIsGoneRendersTheColumnWithAMessage(): void
    {
        $response = $this->controller()->preview($this->get(['source' => $this->externalKey('.de.srt'), 'collapsed' => '1']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('This subtitle is no longer in its video', $response->getBody());
        self::assertStringContainsString('subtitle-preview is-collapsed', $response->getBody());
    }

    public function testTheRawViewShowsTheFileAsEscapedText(): void
    {
        $html = $this->controller()->raw($this->get(['source' => $this->externalKey('.en.srt')]))->getBody();

        self::assertStringContainsString('<pre class="sp-raw-text">1' . "\n" . '00:00:01,000 --&gt; 00:00:02,500' . "\n" . '&lt;i&gt;The tide table says&lt;/i&gt;', $html);
        self::assertStringNotContainsString('sp-raw-note', $html);
    }

    public function testShortenedCrLfFileReportsThatTheRawPreviewStopsBeforeTheEnd(): void
    {
        $limit = \App\Config\SettingsRegistry::SUBTITLE_PREVIEW_RAW_LIMIT_BYTES;
        $path = $this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt';
        file_put_contents($path, str_repeat("a\r\n", intdiv($limit, 3) + 10) . 'TAIL_SENTINEL');
        $html = $this->controller()->raw($this->get(['source' => $this->externalKey('.en.srt')]))->getBody();

        self::assertStringNotContainsString('TAIL_SENTINEL', $html);
        self::assertTrue(str_contains($html, 'sp-raw-note'));
        self::assertFalse(str_contains($html, "\r"));
    }

    public function testRawPreviewKeepsTheLimitAndTruncatesAtTheLastCompleteLine(): void
    {
        $limit = \App\Config\SettingsRegistry::SUBTITLE_PREVIEW_RAW_LIMIT_BYTES;
        $path = $this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt';
        $key = $this->externalKey('.en.srt');
        file_put_contents($path, str_repeat('a', $limit));
        $html = $this->controller()->raw($this->get(['source' => $key]))->getBody();
        self::assertStringNotContainsString('sp-raw-note', $html);
        self::assertStringContainsString('<pre class="sp-raw-text">' . str_repeat('a', $limit) . '</pre>', $html);

        file_put_contents($path, "complete line\n" . str_repeat('b', $limit));
        $html = $this->controller()->raw($this->get(['source' => $key]))->getBody();
        self::assertStringContainsString('sp-raw-note', $html);
        self::assertStringContainsString('<pre class="sp-raw-text">complete line</pre>', $html);

        file_put_contents($path, str_repeat('c', $limit + 1));
        $html = $this->controller()->raw($this->get(['source' => $key]))->getBody();
        self::assertStringContainsString('sp-raw-note', $html);
        self::assertStringContainsString('<pre class="sp-raw-text">' . str_repeat('c', $limit) . '</pre>', $html);
    }

    public function testTheRawViewOfAPictureStreamSaysItCannotBeRead(): void
    {
        $html = $this->controller()->raw($this->get(['source' => $this->externalKey('.en.sup')]))->getBody();

        self::assertStringContainsString('The subtitle cannot be read.', $html);
    }

    public function testThePlayerGetsATextSourceAsUtf8(): void
    {
        $response = $this->controller()->sourceFile($this->get(['source' => $this->externalKey('.fr.srt')]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/plain; charset=UTF-8', $response->getHeaders()['Content-Type']);
        self::assertSame("1\n00:00:01,000 --> 00:00:02,000\nLa marée\n", $response->getBody());
    }

    public function testAFileLargerThanThePlayerReadsIsRefused(): void
    {
        $key = $this->externalKey('.fr.srt');
        file_put_contents($this->season . '/Harbor Lights - S01E04 - The Tide Table.fr.srt', str_repeat("x\n", 8_388_609));

        self::assertSame(413, $this->controller()->sourceFile($this->get(['source' => $key]))->getStatusCode());
    }

    public function testADownloadIsTheFileAsItIsOnDisk(): void
    {
        $response = $this->controller()->sourceFile($this->get(['source' => $this->externalKey('.fr.srt'), 'download' => '1']));

        self::assertSame(
            'attachment; filename="Harbor Lights - S01E04 - The Tide Table.fr.srt"; filename*=UTF-8\'\'Harbor%20Lights%20-%20S01E04%20-%20The%20Tide%20Table.fr.srt',
            $response->getHeaders()['Content-Disposition'],
        );
        self::assertSame("\xEF\xBB\xBF1\n00:00:01,000 --> 00:00:02,000\nLa mar\xE9e\n", $this->streamed($response));
    }

    public function testAnEmbeddedTrackDownloadsUnderTheVideosNameWithItsStreamAndLanguage(): void
    {
        $this->extracted([new EmbeddedTextTrack(2, '333', 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 't2.srt', 'srt')], ['t2.srt' => self::SRT_TEXT]);

        $response = $this->controller()->sourceFile($this->get(['source' => $this->embeddedKey('333'), 'download' => '1']));

        self::assertStringStartsWith('attachment; filename="Harbor Lights - S01E04 - The Tide Table.2.en.srt"', $response->getHeaders()['Content-Disposition']);
        self::assertSame(self::SRT_TEXT, $this->streamed($response));
    }

    public function testAPgsStreamIsServedAsItsBytes(): void
    {
        $response = $this->controller()->sourceFile($this->get(['source' => $this->externalKey('.en.sup')]));

        self::assertSame('application/octet-stream', $response->getHeaders()['Content-Type']);
        self::assertSame(self::PGS_STREAM, $this->streamed($response));
    }

    public function testASourceWithNoFileIsNotFound(): void
    {
        self::assertSame(404, $this->controller()->sourceFile($this->get(['source' => $this->externalKey('.idx')]))->getStatusCode());
        self::assertSame(404, $this->controller()->sourceFile($this->get(['source' => 'external:1:/etc/passwd']))->getStatusCode());
    }

    /**
     * An external subtitle that is a link to a file outside every library is refused by every
     * route that reads it, the download included, as a video file that is one is.
     */
    public function testASubtitleThatLinksOutsideEveryLibraryIsRefusedByEveryRoute(): void
    {
        $outside = dirname($this->library) . '/config.json';
        file_put_contents($outside, '{"secret":"outside the library"}');
        $this->linkSubtitle($outside, '.de.srt');
        $key = $this->externalKey('.de.srt');

        $download = $this->controller()->sourceFile($this->get(['source' => $key, 'download' => '1']));
        $player = $this->controller()->sourceFile($this->get(['source' => $key]));
        $raw = $this->controller()->raw($this->get(['source' => $key]))->getBody();

        self::assertSame(403, $download->getStatusCode());
        self::assertStringNotContainsString('outside the library', $this->streamed($download));
        self::assertSame(403, $player->getStatusCode());
        self::assertStringNotContainsString('outside the library', $player->getBody());
        self::assertStringNotContainsString('outside the library', $raw);
        self::assertStringContainsString('The subtitle cannot be read.', $raw);
    }

    /** A link to a subtitle inside the library is served as the file it names. */
    public function testASubtitleThatLinksInsideTheLibraryIsServed(): void
    {
        $this->linkSubtitle($this->season . '/Harbor Lights - S01E04 - The Tide Table.en.srt', '.de.srt');

        $download = $this->controller()->sourceFile($this->get(['source' => $this->externalKey('.de.srt'), 'download' => '1']));

        self::assertSame(200, $download->getStatusCode());
        self::assertSame(self::SRT_TEXT, $this->streamed($download));
    }

    public function testAReceivedFilePreviewsItsCuesAndIsServedOnlyToItsSession(): void
    {
        $previousSessionId = session_id() ?: '';
        $sessionId = 'subtitle-preview-received-test';
        session_id($sessionId);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->createTemporaryDirectory('received-preview'));
        AppDataRoot::resetForTests();
        $logger = self::createStub(LoggerInterface::class);
        $staging = new ReceivedSubtitleStaging(new UploadStaging($logger, \Tests\Support\FileTransferFactory::sameDevice()), $logger);
        $text = "1\n00:00:01,000 --> 00:00:02,500\nReceived words\n";
        $created = $staging->create($sessionId, 'new.en.srt', strlen($text), null);
        self::assertTrue($created->isSuccess());
        $file = $created->getValue();
        $input = fopen('php://memory', 'w+b');
        self::assertIsResource($input);
        fwrite($input, $text);
        rewind($input);

        try {
            self::assertTrue($staging->append($sessionId, $file->id, 0, $input, hash('crc32b', $text), strlen($text))->isSuccess());
            $key = 'received:' . $file->id;
            $controller = $this->controller();
            $html = $controller->preview($this->get(['source' => $key, 'video_id' => (string) $this->videoId]))->getBody();
            self::assertStringContainsString('new<wbr>.en<wbr>.srt (Received)', $html);
            self::assertStringContainsString('Received words', $html);
            self::assertStringContainsString('data-player-kind="text"', $html);
            self::assertSame($text, $controller->sourceFile($this->get(['source' => $key]))->getBody());

            session_id('another-subtitle-preview-session');
            self::assertSame(404, $controller->sourceFile($this->get(['source' => $key]))->getStatusCode());
        } finally {
            fclose($input);
            $staging->discard($file);
            session_id($previousSessionId);
            AppDataRoot::resetForTests();
            putenv(AppDataRoot::ENV_VAR);
        }
    }

    private function controller(): SubtitlePreviewController
    {
        $logger = self::createStub(LoggerInterface::class);

        return new SubtitlePreviewController(
            $this->locator(),
            $this->reader(),
            new SubtitlePreviewPresenter(new ByteFormatter()),
            new SubtitleTextNormalizer($logger),
            new ReceivedSubtitleStaging(new UploadStaging($logger, \Tests\Support\FileTransferFactory::sameDevice()), $logger),
            $this->inventoryService(),
            CueListLoaderFactory::real(),
            new ReceivedSubtitlePreviewFactory(),
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            new MercureSettings(hubUrl: 'http://127.0.0.1:3000/.well-known/mercure', jwt: null, publisherKey: null, enabled: true),
            new ResultHandler($logger),
            $logger,
        );
    }

    /** @param array<string, string> $query */
    private function get(array $query): Request
    {
        return new Request('GET', '/partials/subtitles/preview', $query, [], [], []);
    }

    /** A served file flushes each chunk out of the innermost buffer, so two are opened. */
    private function streamed(Response $response): string
    {
        ob_start();
        ob_start();
        $response->send();
        ob_end_flush();

        return (string) ob_get_clean();
    }
}
