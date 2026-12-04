<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Setup\SetupStep;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * What a person reads about a library that waits for its first scan: Setup's First Scan step
 * says on a first run that Later leaves the new libraries unscanned until Start First Scan is
 * pressed, and the first scan notice says that a scheduled scan leaves the library out.
 */
final class FirstScanWaitTextsViewTest extends TestCase
{
    private const string LATER = 'If you choose Later, Tabularr scans nothing in these libraries, on a schedule or after a change, until you press the Start First Scan button on the Media page or on the Libraries page in Settings.';

    public function testAFirstRunSaysWhatLaterMeans(): void
    {
        self::assertStringContainsString(self::LATER, strip_tags($this->render('partials/setup/first-scan.php', ['step' => SetupStep::FirstScan, 'firstRun' => true, 'showIllustrations' => false, 'detailedMediaInfo' => \App\MediaInfo\DetailedMediaInfoMode::Automatic])));
    }

    public function testASetupOpenedAgainOffersNoLaterAndSaysNothingAboutIt(): void
    {
        self::assertStringNotContainsString('If you choose Later', $this->render('partials/setup/first-scan.php', ['step' => SetupStep::FirstScan, 'firstRun' => false, 'showIllustrations' => false, 'detailedMediaInfo' => \App\MediaInfo\DetailedMediaInfoMode::Automatic]));
    }

    /** @return iterable<string, array{list<array{id: int, name: string}>, string}> */
    public static function notices(): iterable
    {
        yield 'one library' => [
            [['id' => 1, 'name' => 'Movies']],
            'Tabularr has not scanned the Movies library yet, so the Media page shows none of its files. Until the first scan has started, a scheduled scan leaves this library out, and a change in its folders, or a change that Sonarr, Radarr, Lidarr, or Bazarr reports, starts no scan.',
        ];
        yield 'two libraries' => [
            [['id' => 1, 'name' => 'Movies'], ['id' => 2, 'name' => 'Music']],
            'Tabularr has not scanned the Movies and Music libraries yet, so the Media page shows none of their files. Until the first scan has started, a scheduled scan leaves these libraries out, and a change in their folders, or a change that Sonarr, Radarr, Lidarr, or Bazarr reports, starts no scan.',
        ];
    }

    /** @param list<array{id: int, name: string}> $libraries */
    #[DataProvider('notices')]
    public function testTheNoticeSaysThatAScheduledScanLeavesTheLibraryOut(array $libraries, string $sentence): void
    {
        // The renderer binds a sentence's first short word to the next with a no-break space.
        $html = str_replace('&nbsp;', ' ', $this->render('partials/first-scan-notice.php', ['first_scan_libraries' => $libraries]));
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));

        self::assertStringContainsString($sentence, $text);
    }

    /** @return iterable<string, array{list<array{id: int, name: string}>, string}> */
    public static function unfinishedNotices(): iterable
    {
        yield 'one library' => [
            [['id' => 1, 'name' => 'Movies']],
            'The first scan of this library did not finish The first scan of the Movies library stopped before it had read every folder, so the Media page does not show all of its files yet, and the files it shows may still lack their tracks and their Sonarr, Radarr, Lidarr, or media server details. Start the first scan again to read the rest.',
        ];
        yield 'two libraries' => [
            [['id' => 1, 'name' => 'Movies'], ['id' => 2, 'name' => 'Music']],
            'The first scans of these libraries did not finish The first scan of the Movies and Music libraries stopped before it had read every folder, so the Media page does not show all of their files yet, and the files it shows may still lack their tracks and their Sonarr, Radarr, Lidarr, or media server details. Start the first scan again to read the rest.',
        ];
    }

    /**
     * A library whose first scan a failed or canceled scan cut off is named as one whose first
     * scan did not finish, and the notice says what is missing and what to do.
     *
     * @param list<array{id: int, name: string}> $libraries
     */
    #[DataProvider('unfinishedNotices')]
    public function testTheNoticeSaysThatTheFirstScanDidNotFinish(array $libraries, string $sentence): void
    {
        $html = str_replace('&nbsp;', ' ', $this->render('partials/first-scan-notice.php', ['first_scan_libraries' => [], 'first_scan_unfinished' => $libraries]));
        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));

        self::assertStringContainsString($sentence, $text);
        self::assertStringEndsWith('Start First Scan Again', $text);
    }

    /** @param array<string, mixed> $data */
    private function render(string $template, array $data): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render($template, $data);
    }
}
