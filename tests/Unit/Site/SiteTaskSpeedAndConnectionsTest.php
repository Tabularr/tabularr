<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;

/**
 * Holds two lines of the website to what Tabularr does: the home page's tasks section says why
 * most tasks are fast, and the Download page's Connections row names every app that connects
 * on its own, Bazarr among them, with only versions that the app's guide says were tested.
 */
final class SiteTaskSpeedAndConnectionsTest extends TestCase
{
    private const string SITE = __DIR__ . '/../../../site';

    /** The apps the Connections row names, each with the guide that lists its tested versions. */
    private const array TESTED_IN = [
        'Sonarr' => 'guides/connections/sonarr-radarr-and-lidarr.md',
        'Radarr' => 'guides/connections/sonarr-radarr-and-lidarr.md',
        'Lidarr' => 'guides/connections/sonarr-radarr-and-lidarr.md',
        'Bazarr' => 'guides/connections/bazarr.md',
    ];

    public function testTheHomePageSaysMostTasksAreFastBecauseTheyWorkFromTheDatabase(): void
    {
        $home = (string) file_get_contents(self::SITE . '/templates/home.php');

        self::assertSame(1, preg_match('~<div class="kicker caps">Tasks</div>.*?<p>(.*?)</p>~s', $home, $match), 'The home page has no tasks section.');
        self::assertStringContainsString('Most tasks are fast, because they work from what Tabularr already holds in its database', $match[1] ?? '');
    }

    public function testTheRunTaskPageSaysWhyMostTasksAreFast(): void
    {
        $page = (string) file_get_contents(self::SITE . '/content/manual/tasks/run-task.md');

        self::assertStringContainsString('Most tasks are fast, because they work from what Tabularr already holds in its database', $page);
    }

    public function testTheConnectionsRowNamesBazarrAsAConnectionLikeTheOthers(): void
    {
        $row = self::connectionsRow();

        self::assertStringContainsString('Sonarr, Radarr, Lidarr, Bazarr, Plex, Jellyfin, and Emby each connect on their own', $row);
        self::assertStringNotContainsString('calls a trigger', $row);
    }

    public function testEveryVersionTheConnectionsRowNamesWasTested(): void
    {
        $row = self::connectionsRow();
        $tested = 0;
        foreach (self::TESTED_IN as $app => $guide) {
            self::assertSame(1, preg_match('/' . $app . ' (\d[\d.]*(?:(?:,? and |, )\d[\d.]*)*)/', $row, $match), "The row names no tested version of {$app}.");
            $text = (string) file_get_contents(self::SITE . '/content/' . $guide);
            foreach (preg_split('/,? and |, /', $match[1] ?? '') ?: [] as $version) {
                $version = rtrim($version, '.');
                self::assertMatchesRegularExpression(
                    '/\b' . preg_quote($version, '/') . '(?:\.\d+)*\b/',
                    self::testedLines($text, $app),
                    "The row says {$app} {$version} was tested, and {$guide} lists no such version.",
                );
                $tested++;
            }
        }
        self::assertGreaterThanOrEqual(7, $tested, 'The check read too few versions to have read the row.');
    }

    /** The Download page's Connections row as text. */
    private static function connectionsRow(): string
    {
        $download = (string) file_get_contents(self::SITE . '/templates/download.php');
        self::assertSame(1, preg_match('~<tr><td>Connections</td><td>(.*?)</td></tr>~s', $download, $match), 'The Download page has no Connections row.');

        return trim((string) preg_replace('/\s+/', ' ', strip_tags($match[1] ?? '')));
    }

    /** The lines of a guide that say which versions of an app were tested. */
    private static function testedLines(string $guide, string $app): string
    {
        $lines = array_filter(
            preg_split('/\R/', $guide) ?: [],
            static fn(string $line): bool => str_contains($line, $app) && stripos($line, 'tested') !== false
                || str_starts_with($line, '| ' . $app . ' |'),
        );

        return implode("\n", $lines);
    }
}
