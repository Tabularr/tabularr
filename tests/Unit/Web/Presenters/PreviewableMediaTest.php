<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\PreviewableMedia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * PreviewableMedia answers one question. "draw a preview control for this file?". And
 * it is only ever right if the browser modal agrees. The two lists live on opposite
 * sides of the wire with nothing but a docblock asking anyone to keep them in step, and
 * they had drifted badly: PHP claimed 21 video containers the modal does not open, so a
 * `.vob` or `.mpg` in the history panel drew a play control that led straight to the
 * "no preview available" fallback. The exact panel this class exists to avoid.
 *
 * The drift is silent by construction. Nothing throws, no test failed, and the only
 * symptom is a control that disappoints whoever clicks it, which no one reports as a bug.
 *
 * So the contract tests below are the point of this file, and they are deliberately
 * ASYMMETRIC. They do not demand the two sides be equal. They demand that PHP never
 * promise what the modal will not deliver. The modal knowing an extension PHP ignores is
 * harmless (it is reached by other routes, and simply renders); PHP claiming one the
 * modal drops is the failure mode with a user on the other end.
 */
final class PreviewableMediaTest extends TestCase
{
    /**
     * The JS modal cannot be executed from PHPUnit, so its dispatch table is read out of
     * the source. Every one of these sets must be found and non-empty. See
     * {@see testTheJavascriptSetsWereActuallyRead}, without which a renamed constant
     * would turn every contract assertion below into a comparison against nothing.
     */
    private const string PREVIEW_MODALS_JS = 'web/assets/js/app/preview-modals.js';

    /** Sanity floors. Well under today's counts, so they bite on collapse, not on edits. */
    private const array MINIMUM_JS_EXTENSIONS = ['VIDEO' => 5, 'AUDIO' => 15, 'TEXT' => 7, 'IMAGE' => 7];

    //
    // The cross-language contract
    //

    /**
     * Every extension PHP calls previewable must be one `openPreviewModal()` dispatches
     * to a real renderer. Anything else reaches `renderNoPreviewFallback()`.
     */
    public function testEveryPreviewableExtensionIsOneTheModalActuallyRenders(): void
    {
        $rendered = $this->jsExtensions();
        $universe = array_merge(...array_values($rendered));

        $broken = [];
        foreach ($this->phpExtensions() as $family => $extensions) {
            foreach ($extensions as $extension) {
                if (!in_array($extension, $universe, true)) {
                    $broken[] = sprintf('.%s (PHP %s)', $extension, $family);
                }
            }
        }

        self::assertSame([], $broken, implode("\n", array_merge(
            ['These extensions get a preview control that opens the "no preview available" panel.'],
            $broken,
            ['', 'Either add them to the matching PREVIEW_*_EXTS set in ' . self::PREVIEW_MODALS_JS,
                'or drop them here. Do not just widen this list — the modal decides first.'],
        )));
    }

    /**
     * Playable is the stronger claim: it draws a play glyph and the word "Play", so the
     * modal has to reach a PLAYER, not merely render something. An extension the modal
     * treats as text would still satisfy the check above while showing a wall of bytes
     * to someone who clicked a play button.
     */
    public function testEveryPlayableExtensionReachesAPlayerAndNotAReader(): void
    {
        $rendered = $this->jsExtensions();
        $players = array_merge($rendered['VIDEO'], $rendered['AUDIO']);

        $php = $this->phpExtensions();
        $claimed = array_merge($php['VIDEO'], $php['AUDIO']);

        foreach ($claimed as $extension) {
            self::assertContains(
                $extension,
                $players,
                sprintf('.%s draws a play control, but the modal does not open a player for it.', $extension),
            );
        }
    }

    /**
     * The floor. Both sides are read by regex out of source files; a renamed constant or
     * a reformatted array would otherwise yield empty sets, and every assertion above
     * would pass while comparing nothing to nothing.
     */
    public function testTheJavascriptSetsWereActuallyRead(): void
    {
        $rendered = $this->jsExtensions();

        foreach (self::MINIMUM_JS_EXTENSIONS as $family => $minimum) {
            self::assertGreaterThanOrEqual(
                $minimum,
                count($rendered[$family]),
                sprintf(
                    'Only %d extensions parsed out of PREVIEW_%s_EXTS; the scan has collapsed '
                    . 'and the contract tests are comparing against an empty set.',
                    count($rendered[$family]),
                    $family,
                ),
            );
        }
    }

    /** The same floor for the PHP side, which is read by reflection. */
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
     * PHP's own lists, by family. Read through reflection rather than restated here:
     * a copy in the test would drift from the class exactly the way the class drifted
     * from the JavaScript.
     *
     * @return array<string, list<string>>
     */
    private function phpExtensions(): array
    {
        $constants = (new ReflectionClass(PreviewableMedia::class))->getConstants();

        $found = [];
        foreach (['VIDEO', 'AUDIO', 'TEXT', 'IMAGE'] as $family) {
            $value = $constants[$family] ?? null;
            self::assertIsArray($value, $family . ' is no longer an array constant.');

            $extensions = [];
            foreach ($value as $extension) {
                self::assertIsString($extension, $family . ' holds a non-string extension.');
                $extensions[] = $extension;
            }
            $found[$family] = $extensions;
        }

        return $found;
    }

    /**
     * The modal's dispatch table, by family.
     *
     * @return array<string, list<string>>
     */
    private function jsExtensions(): array
    {
        $path = dirname(__DIR__, 4) . '/' . self::PREVIEW_MODALS_JS;
        $source = file_get_contents($path);
        self::assertIsString($source, 'Could not read ' . self::PREVIEW_MODALS_JS);

        $found = [];
        foreach (['VIDEO', 'AUDIO', 'TEXT', 'IMAGE'] as $family) {
            $pattern = '/const PREVIEW_' . $family . '_EXTS\s*=\s*new Set\(\[(.*?)\]\)/s';
            $found[$family] = preg_match($pattern, $source, $match) === 1
                ? $this->quotedStrings($match[1])
                : [];
        }

        return $found;
    }

    /** @return list<string> */
    private function quotedStrings(string $literal): array
    {
        preg_match_all('/"([^"]*)"/', $literal, $matches);

        return $matches[1];
    }
}
