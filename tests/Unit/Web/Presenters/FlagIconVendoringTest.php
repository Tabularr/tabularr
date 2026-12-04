<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\FlagIcon;
use PHPUnit\Framework\TestCase;

/**
 * Every flag the app can draw is on disk, and no flag is fetched from a CDN.
 *
 * The language column renders one `<img>` per row from a Regional Indicator Symbol pair, and
 * the URL used to be `cdn.jsdelivr.net/gh/twitter/twemoji@latest/…`. Three things were wrong
 * with that and only the first is about this policy: it put a third-party origin in
 * `img-src`, it told that origin roughly what was being browsed once per row, and `@latest`
 * meant the bytes could change under the app without anything here moving. An install with
 * no outbound network showed a broken image on every row.
 *
 * The population is closed, which is what makes vendoring the right answer here and the
 * wrong one for the file-type icons: {@see FlagIcon::glyphToCodepoints()} can only produce a
 * pair of codepoints in U+1F1E6..U+1F1FF, and Twemoji 14.0.3 has 258 such files. Every one
 * of them is under `web/assets/flags/`.
 */
final class FlagIconVendoringTest extends TestCase
{
    /** Twemoji 14.0.3 ships one SVG per assigned Regional Indicator Symbol pair. */
    private const int EXPECTED_FLAGS = 258;

    private static function flagDirectory(): string
    {
        return dirname(__DIR__, 4) . '/web/assets/flags';
    }

    public function testTheWholeFlagSetIsVendored(): void
    {
        $found = glob(self::flagDirectory() . '/*.svg');
        self::assertIsArray($found);

        self::assertCount(
            self::EXPECTED_FLAGS,
            $found,
            'The vendored flag set is not the 258 country flags of Twemoji 14.0.3.',
        );
    }

    /** Every file is a real SVG, which a failed download would not be. */
    public function testEveryVendoredFlagIsAnSvg(): void
    {
        $found = glob(self::flagDirectory() . '/*.svg');
        self::assertIsArray($found);

        $notSvg = [];
        foreach ($found as $file) {
            $head = (string) file_get_contents($file, false, null, 0, 200);
            if (!str_contains($head, '<svg')) {
                $notSvg[] = basename($file);
            }
        }

        self::assertSame([], $notSvg, 'These vendored flags are not SVG documents.');
    }

    /** Every name is a codepoint pair, so nothing else crept into the directory. */
    public function testEveryVendoredNameIsACodepointPair(): void
    {
        $found = glob(self::flagDirectory() . '/*.svg');
        self::assertIsArray($found);

        $wrong = array_values(array_filter(
            array_map('basename', $found),
            static fn(string $name): bool
                => preg_match('/^1f1[0-9a-f]{2}-1f1[0-9a-f]{2}\.svg$/', $name) !== 1,
        ));

        self::assertSame([], $wrong, 'These files are in the flag directory and are not country flags.');
    }

    /** The renderer names the vendored path, and the file it names exists. */
    public function testTheRenderedTagPointsAtAVendoredFile(): void
    {
        $html = FlagIcon::renderFlagImg('utf:🇺🇸', 'English');
        self::assertIsString($html);

        self::assertStringContainsString('src="/assets/flags/1f1fa-1f1f8.svg"', $html);
        self::assertStringNotContainsString('jsdelivr', $html);
        self::assertFileExists(self::flagDirectory() . '/1f1fa-1f1f8.svg');
    }

    /**
     * Every flag the renderer can produce resolves to a file.
     *
     * A missing one is a broken image in a table cell, which nothing else reports. The
     * whole 26 by 26 grid is walked rather than a sample, because the unassigned pairs are
     * exactly the ones a sample would skip.
     */
    public function testEveryPairTheRendererCanProduceEitherResolvesOrIsUnassigned(): void
    {
        $rendered = 0;
        $missing = [];

        for ($first = 0x1F1E6; $first <= 0x1F1FF; $first++) {
            for ($second = 0x1F1E6; $second <= 0x1F1FF; $second++) {
                $glyph = mb_chr($first, 'UTF-8') . mb_chr($second, 'UTF-8');
                $file = self::flagDirectory() . '/' . dechex($first) . '-' . dechex($second) . '.svg';
                if (!is_file($file)) {
                    continue;
                }

                $rendered++;
                $html = FlagIcon::renderFlagImg('utf:' . $glyph);
                if (!is_string($html) || !str_contains($html, '/assets/flags/' . basename($file))) {
                    $missing[] = basename($file);
                }
            }
        }

        self::assertSame(self::EXPECTED_FLAGS, $rendered, 'The walk did not reach every vendored flag.');
        self::assertSame([], $missing, 'These vendored flags are not what the renderer asks for.');
    }
}
