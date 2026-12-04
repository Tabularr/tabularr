<?php

declare(strict_types=1);

namespace Tests\Unit\Brand;

use PHPUnit\Framework\TestCase;

/**
 * Holds the logo kit, the app's icons and the brand guidelines PDF to the sources that draw them.
 *
 * `brand/logo/build.py` writes `built-from.txt` with each source's SHA-256 when a build finishes.
 * A source changed after the last build no longer matches its line, so a change to the logo, an
 * icon or a guide page fails here until the build has run again and rewritten every output.
 */
final class LogoBuildTest extends TestCase
{
    private const string LOGO = __DIR__ . '/../../../brand/logo';

    /** The sources `build.py` names in `SOURCES`, in its order. */
    private const array SOURCES = ['build.py', 'guide.py', 'icons.py', 'fonts/rubik/Rubik[wght].ttf'];

    public function testTheLastBuildRanOnTheSourcesAsTheyAreNow(): void
    {
        $expected = '';
        foreach (self::SOURCES as $name) {
            $data = (string) file_get_contents(self::LOGO . '/' . $name);
            if (!str_ends_with($name, '.ttf')) {
                $data = str_replace("\r\n", "\n", $data);
            }
            $expected .= hash('sha256', $data) . '  ' . $name . "\n";
        }

        self::assertFileExists(self::LOGO . '/built-from.txt', 'The logo has never been built. Run python brand/logo/build.py.');
        self::assertSame(
            $expected,
            str_replace("\r\n", "\n", (string) file_get_contents(self::LOGO . '/built-from.txt')),
            'A logo source changed after the last build, so the kit, the icons or the guidelines PDF are stale. Run python brand/logo/build.py and commit what it writes.',
        );
    }

    public function testTheBuildStampsTheSourcesThisTestReads(): void
    {
        $build = (string) file_get_contents(self::LOGO . '/build.py');

        self::assertMatchesRegularExpression('/^SOURCES = \["build\.py", "guide\.py", "icons\.py", "fonts\/rubik\/Rubik\[wght\]\.ttf"\]$/m', $build);
    }
}
