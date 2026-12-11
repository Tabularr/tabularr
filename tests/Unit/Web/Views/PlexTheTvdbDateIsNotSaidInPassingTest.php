<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Tabularr names the day Plex stops getting new data from TheTVDB only where a person needs it to
 * choose an episode order, and never says it in passing, because it is not something to advertise.
 * The places that need it are the guide about it, the manual page of the Set Episode Order task, and
 * `EpisodeOrderLine`, which holds the day for the tooltip of the season table's In Plex column and for
 * the Set Episode Order dialog's notes, so both show it in the date format of Settings.
 */
final class PlexTheTvdbDateIsNotSaidInPassingTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    /** The folders whose text a person reads. */
    private const array FOLDERS = ['src/Web', 'web/assets/js', 'site/content'];

    /** The files that need the day, each with the reason. */
    private const array NEEDED = [
        'site/content/guides/connections/plex-after-thetvdb.md' => 'The guide about the change.',
        'site/content/manual/system-tasks/set-episode-order-in-media-servers.md' => 'What the task does to a series after that day.',
        'src/Web/Presenters/EpisodeOrderLine.php' => 'The tooltip of the season table\'s In Plex column, and the notes a person reads in the Set Episode Order dialog before choosing an order in Plex.',
    ];

    #[Test]
    public function onlyThePlacesThatNeedTheDayNameIt(): void
    {
        $naming = [];
        foreach (self::FOLDERS as $folder) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT . '/' . $folder, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof SplFileInfo || !in_array($file->getExtension(), ['php', 'js', 'md'], true)) {
                    continue;
                }
                $text = (string) file_get_contents($file->getPathname());
                if (preg_match('/December 3(, 2026)?\b|2026-12-03/', $text) === 1) {
                    $naming[] = str_replace('\\', '/', substr($file->getPathname(), strlen(self::ROOT) + 1));
                }
            }
        }
        sort($naming);
        $needed = array_keys(self::NEEDED);
        sort($needed);

        self::assertSame($needed, $naming, 'A text names the day Plex stops getting new data from TheTVDB in passing. Say it only where a person needs it to choose an order.');
    }

    #[Test]
    public function theEpisodeOrdersViewDescribesItselfWithoutTheDay(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/src/Web/Views/partials/review-matches-content.php');
        self::assertStringNotContainsString('Plex stops using TheTVDB', $view);
        self::assertStringContainsString("\$orders, \$wrong => ['Each season table marks where the second order chosen above differs from the first.', 'Specials are not counted in how many episodes are at the same episode number.']", $view);
    }
}
