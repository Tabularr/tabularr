<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Config\SettingsRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Holds the Linux install guides to what an upgrade leaves behind: the error lines that the web
 * server and the Mercure hub write at every stop with a page open, which are expected, with the
 * grace a package gives an open page, and on Debian and Ubuntu the three commands that repair apt
 * after a power cut emptied its list of Tabularr's versions.
 */
final class UpgradeTroubleshootingGuideTest extends TestCase
{
    private const string GUIDES = __DIR__ . '/../../../site/content/guides/getting-started';

    /** The guide pages of the Linux packages, whose service writes to the system journal. */
    private const array LINUX_GUIDES = [
        'debian-and-ubuntu.md',
        'fedora-rocky-and-rhel.md',
        'opensuse.md',
        'arch-linux.md',
    ];

    public function testEveryLinuxGuideNamesTheErrorLinesOfAStopAsExpected(): void
    {
        foreach (self::LINUX_GUIDES as $file) {
            $section = $this->section($this->read($file), '## After an upgrade');

            self::assertNotSame('', $section, "{$file} has no After an upgrade section.");
            self::assertStringContainsString('"msg":"server shutdown","error":"server graceful shutdown ' . SettingsRegistry::SERVER_SHUTDOWN_GRACE_SECONDS . 's timeout"', $section, $file);
            self::assertStringContainsString('"msg":"waiting for previous server shutdowns","error":"server graceful shutdown ' . SettingsRegistry::SERVER_SHUTDOWN_GRACE_SECONDS . 's timeout"', $section, $file);
            self::assertStringContainsString('gives the video or the download ' . SettingsRegistry::SERVER_SHUTDOWN_GRACE_SECONDS . ' seconds before it stops', $section, $file);
            self::assertStringContainsString('Nothing failed.', $section, $file);
        }
    }

    public function testTheDebianGuideRepairsAptAfterAPowerCut(): void
    {
        $section = $this->section($this->read('debian-and-ubuntu.md'), '## After an upgrade');

        self::assertStringContainsString("E: The package tabularr needs to be reinstalled, but I can't find an archive for it.", $section);
        self::assertMatchesRegularExpression(
            '/\$ sudo rm \/var\/lib\/apt\/lists\/\*tabularr\*\n\$ sudo apt update\n\$ sudo dpkg --configure -a\n/',
            $section,
            'The three commands come in the order that repaired apt on a lab guest after a power cut.',
        );
    }

    /** The text from `$heading` to the next heading of its level, or '' when the page has none. */
    private function section(string $text, string $heading): string
    {
        $start = strpos($text, "\n" . $heading . "\n");
        if ($start === false) {
            return '';
        }
        $end = strpos($text, "\n## ", $start + 1);

        return substr($text, $start, $end === false ? null : $end - $start);
    }

    private function read(string $file): string
    {
        $text = file_get_contents(self::GUIDES . '/' . $file);
        self::assertIsString($text, "{$file} has moved.");

        return $text;
    }
}
