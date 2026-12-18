<?php

declare(strict_types=1);

namespace Tests\Unit\Visual;

use App\Config\SettingsRegistry;
use App\Core\Process\ExternalTool;
use PHPUnit\Framework\TestCase;
use Tests\Visual\VisualFixtureSeed;

/**
 * The visual suite's config.json points every media tool path at a file that does not exist.
 *
 * A tool path left blank lets Tabularr find FFmpeg, FFprobe, MediaInfo, and MKVToolNix on PATH,
 * and the top bar's health check then starts each one it finds to read its version, on every
 * page the suite opens and on any machine that has the tools. A configured path that does not
 * exist is reported as missing, so neither the health check nor Settings → Media Tools starts a
 * tool, and every machine photographs the tools as not available. The folder the paths name
 * sits under the fixture's own data root and is never created, so no file can appear there by
 * accident. A command that skips the pre-flight still starts the bare name from PATH, which
 * ToolPathResolver::path() falls back to, and that is a finding of its own in the private
 * notes, REVIEW-SCAN-AND-IDENTITY-FIXES 1.
 */
final class VisualFixtureToolPathsTest extends TestCase
{
    private const string FIXTURE_ROOT = 'C:/visual-fixture-root';

    public function testEveryMediaToolPathNamesAFileThatDoesNotExist(): void
    {
        $config = VisualFixtureSeed::configDocument(self::FIXTURE_ROOT, self::FIXTURE_ROOT . '/media', 8841);
        $global = $config['global_config'];
        self::assertIsArray($global);

        foreach (self::toolPathKeys() as $key) {
            self::assertArrayHasKey($key, $global, $key . ' is set in the fixture, so the tool is not found on PATH.');
            $path = $global[$key];
            self::assertIsString($path);
            self::assertStringStartsWith(self::FIXTURE_ROOT . '/' . VisualFixtureSeed::MISSING_TOOLS_DIR . '/', $path, $key . ' points into the fixture\'s folder of missing tools.');
            self::assertFileDoesNotExist($path);
        }
        self::assertDirectoryDoesNotExist(self::FIXTURE_ROOT . '/' . VisualFixtureSeed::MISSING_TOOLS_DIR);
    }

    /** The prepare script writes the document this class builds, so the test reads what the suite runs with. */
    public function testThePrepareScriptWritesThatConfig(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/tests/Visual/prepare-fixture.php');

        self::assertStringContainsString('$configDocument = VisualFixtureSeed::configDocument($fixtureRoot, $fixtureMediaRoot, $fixturePort);', $script);
        self::assertSame(1, substr_count($script, '$configDocument = '), 'Nothing else builds the fixture\'s config.json.');
    }

    /**
     * Every media tool path the settings declare, read from both owners, so a tool added to one
     * of them is covered here too.
     *
     * @return list<string>
     */
    private static function toolPathKeys(): array
    {
        $keys = array_map(static fn(ExternalTool $tool): string => $tool->settingKey(), ExternalTool::cases());
        foreach (array_keys(SettingsRegistry::definitions()) as $key) {
            if (preg_match('/^tools\.\w+_path$/', $key) === 1) {
                $keys[] = $key;
            }
        }
        $keys = array_values(array_unique($keys));
        self::assertCount(10, $keys, 'FFmpeg, FFprobe, MediaInfo, mkvmerge, mkvextract, mkvpropedit, dovi_tool, Tesseract, and the two programs of the speech language model.');

        return $keys;
    }
}
