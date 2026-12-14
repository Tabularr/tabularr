<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\PreviewableMedia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PreviewableMedia answers one question, "draw a preview control for this file?", and it is right
 * only while the browser's preview opens the same files. The two lists once lived on opposite
 * sides of the wire and drifted, so PHP claimed 21 video containers the modal did not open, and a
 * `.vob` drew a play control that led to the "no preview available" panel.
 *
 * The browser now holds no list of its own. The layout writes {@see PreviewableMedia::forBrowser()}
 * into the page, and the preview dispatches on it, so the contract tests below check that the page
 * carries the server's lists, that the JavaScript keeps no copy, and that the JavaScript tests
 * run on the server's lists.
 */
final class PreviewableMediaTest extends TestCase
{
    /** The preview's dispatch, which reads the page's lists. */
    private const string PREVIEW_MODALS_JS = 'web/assets/js/app/preview-modals.js';

    /** The page carries the lists, which the layout writes from {@see PreviewableMedia::forBrowser()}. */
    public function testThePageCarriesTheServersLists(): void
    {
        $layout = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Views/layout.php');

        self::assertStringContainsString('window.mediaUiBootstrap.previewFormats = <?= ViewEscape::jsonScript(PreviewableMedia::forBrowser()); ?>;', $layout);
        self::assertSame(
            ['image' => $this->phpExtensions()['IMAGE'], 'video' => $this->phpExtensions()['VIDEO'], 'audio' => $this->phpExtensions()['AUDIO'], 'text' => $this->phpExtensions()['TEXT']],
            PreviewableMedia::forBrowser(),
        );
    }

    /**
     * The preview's JavaScript lists no extension of its own, because a list there drifts from the
     * server's as it once did. It reads the page's lists through `appState.previewFormats`.
     */
    public function testThePreviewKeepsNoListOfItsOwn(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/' . self::PREVIEW_MODALS_JS);

        self::assertStringContainsString('appState.previewFormats', $source);
        self::assertSame(0, preg_match('/new Set\(\[[^\]]*"(?:mkv|mp3|srt|jpg)"/', $source), 'preview-modals.js lists extensions of its own.');
    }

    /** The JavaScript tests run on the lists the server writes, which their fixture holds. */
    public function testTheJavascriptTestsRunOnTheServersLists(): void
    {
        $fixture = (string) file_get_contents(dirname(__DIR__, 4) . '/tests/Fixtures/preview-formats.json');

        self::assertSame(PreviewableMedia::forBrowser(), json_decode($fixture, true));
    }

    /** The floor for the PHP side, so an empty list fails rather than passes every check. */
    public function testThePhpConstantsWereActuallyRead(): void
    {
        $php = $this->phpExtensions();

        self::assertSame(['VIDEO', 'AUDIO', 'TEXT', 'IMAGE'], array_keys($php));
        foreach ($php as $family => $extensions) {
            self::assertNotEmpty($extensions, $family . ' came back empty.');
        }
    }

    /**
     * The containers removed when this drift was fixed stay removed. They are the ones
     * that look most obviously like they belong, which is how they got here.
     */
    #[DataProvider('containersTheModalCannotOpen')]
    public function testAContainerTheBrowserCannotDecodeIsNotOfferedAsPlayable(string $extension): void
    {
        self::assertFalse(
            PreviewableMedia::isPlayable($extension),
            sprintf('.%s cannot be decoded by the browser; ffmpeg stream-copies video, so HLS does not help.', $extension),
        );
    }

    /** @return array<string, array{string}> */
    public static function containersTheModalCannotOpen(): array
    {
        $cases = [];
        foreach (['vob', 'rm', 'rmvb', 'divx', 'xvid', 'mpg', 'mpeg', 'flv', 'wmv', 'asf', 'ts', 'm2ts', 'dv'] as $ext) {
            $cases[$ext] = [$ext];
        }

        return $cases;
    }

    //
    // Behavior
    //

    /**
     * Call sites hand over whatever the database holds. `MediaHistoryPresenter` passes
     * `file_extension` straight through, and that column is not normalized on write.
     */
    #[DataProvider('spellingsOfTheSameExtension')]
    public function testAnExtensionIsRecognizedWhateverItsSpelling(string $spelling): void
    {
        self::assertTrue(PreviewableMedia::isPlayable($spelling), $spelling . ' should normalize to mkv.');
        self::assertTrue(PreviewableMedia::isPreviewable($spelling));
    }

    /** @return array<string, array{string}> */
    public static function spellingsOfTheSameExtension(): array
    {
        return [
            'bare'            => ['mkv'],
            'uppercase'       => ['MKV'],
            'mixed case'      => ['MkV'],
            'leading dot'     => ['.mkv'],
            'dot + uppercase' => ['.MKV'],
            'padded'          => ['  mkv  '],
            'padded dot'      => ['  .MKV  '],
        ];
    }

    public function testAnUnknownExtensionIsNeitherPlayableNorPreviewable(): void
    {
        foreach (['exe', 'iso', 'zip', 'part', 'idx', ''] as $extension) {
            self::assertFalse(PreviewableMedia::isPlayable($extension), $extension . ' is not playable.');
            self::assertFalse(PreviewableMedia::isPreviewable($extension), $extension . ' is not previewable.');
        }
    }

    /**
     * The empty string is the realistic bad input. An extensionless file, or a row whose
     * `file_extension` was never populated. It must not match by accident.
     */
    public function testAnEmptyExtensionGetsNoControl(): void
    {
        self::assertFalse(PreviewableMedia::isPreviewable(''));
        self::assertFalse(PreviewableMedia::isPreviewable('.'));
    }

    /** Playable is a subset of previewable; a play control that renders nothing is a bug. */
    public function testEverythingPlayableIsAlsoPreviewable(): void
    {
        $php = $this->phpExtensions();

        foreach (array_merge($php['VIDEO'], $php['AUDIO']) as $extension) {
            self::assertTrue(PreviewableMedia::isPlayable($extension), $extension);
            self::assertTrue(
                PreviewableMedia::isPreviewable($extension),
                sprintf('.%s is playable but not previewable, so the control is suppressed.', $extension),
            );
        }
    }

    /** Text and images are readable, never playable. They must not draw a play glyph. */
    public function testTextAndImagesArePreviewableButNotPlayable(): void
    {
        $php = $this->phpExtensions();

        foreach (array_merge($php['TEXT'], $php['IMAGE']) as $extension) {
            self::assertTrue(PreviewableMedia::isPreviewable($extension), $extension);
            self::assertFalse(PreviewableMedia::isPlayable($extension), $extension . ' is not a playable medium.');
        }
    }

    /**
     * VobSub `.sub` is a binary bitmap stream, not text. Previewing it renders mojibake,
     * which is why it was dropped. Pinned so it does not return alongside `.srt`.
     */
    public function testTheBinarySubtitleContainerIsNotTreatedAsText(): void
    {
        self::assertFalse(PreviewableMedia::isPreviewable('sub'));
        self::assertTrue(PreviewableMedia::isPreviewable('ssa'), '.ssa is plain text and does preview.');
    }

    //
    // Helpers
    //

    /**
     * PHP's own lists, by family, as the page carries them. Read from the class rather than
     * restated here, because a copy in the test would drift from the class.
     *
     * @return array<string, list<string>>
     */
    private function phpExtensions(): array
    {
        $lists = PreviewableMedia::forBrowser();

        return ['VIDEO' => $lists['video'], 'AUDIO' => $lists['audio'], 'TEXT' => $lists['text'], 'IMAGE' => $lists['image']];
    }
}
