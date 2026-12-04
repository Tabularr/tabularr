<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use PHPUnit\Framework\TestCase;

/**
 * The owed refreshes callout on Settings → Libraries.
 *
 * A heavy group's Run names its preset for the confirmation the header scan menu asks, and a
 * light group's Run starts at once. Each refresh carries its own Dismiss.
 *
 * Mirrors: src/Web/Views/partials/settings/libraries/owed-refreshes.php.
 */
final class OwedRefreshesPartialTest extends TestCase
{
    public function testAHeavyGroupCarriesTheConfirmationAndALightGroupDoesNot(): void
    {
        $html = $this->render([
            self::group('scan-and-update', 'Scan & Update', heavy: true, ids: [1, 2], all: true, rows: [
                ['key' => 'tvmaze_ids', 'title' => 'TVmaze IDs', 'benefit' => 'Matches series across Sonarr, Jellyfin and Emby by TVmaze id.', 'libraries' => ['TV', 'Anime']],
            ]),
            self::group('reread-names', 'Re-read Names', heavy: false, ids: [2], all: false, rows: [
                ['key' => 'episode_names', 'title' => 'Episode names', 'benefit' => 'Links episodes.', 'libraries' => ['TV']],
            ]),
        ]);

        $heavy = $this->runButton($html, 'scan-and-update');
        $light = $this->runButton($html, 'reread-names');
        self::assertStringContainsString('data-confirm-preset="scan-and-update"', $heavy);
        self::assertStringContainsString('data-all-libraries="1"', $heavy);
        self::assertStringContainsString('data-library-ids="1,2"', $heavy);
        self::assertStringNotContainsString('data-confirm-preset', $light);
        self::assertStringContainsString('data-library-ids="2"', $light);
        self::assertStringContainsString('data-all-libraries="0"', $light);
    }

    public function testEachRefreshShowsWhatItIsForAndCanBeDismissed(): void
    {
        $html = $this->render([
            self::group('scan-and-update', 'Scan & Update', heavy: true, ids: [1], all: true, rows: [
                ['key' => 'tvmaze_ids', 'title' => 'TVmaze IDs', 'benefit' => 'Matches series across Sonarr, Jellyfin and Emby by TVmaze id.', 'libraries' => ['TV', 'Anime']],
            ]),
        ]);

        self::assertStringContainsString('TVmaze IDs', $html);
        self::assertStringContainsString('Matches series across Sonarr, Jellyfin and Emby by TVmaze id.', $html);
        self::assertStringContainsString('Libraries: TV, Anime', $html);
        self::assertStringContainsString('hx-post="/notices/dismiss"', $html);
        self::assertStringContainsString('&quot;key&quot;:&quot;refresh.tvmaze_ids&quot;', $html);
        self::assertStringContainsString('hx-target="#owed-refreshes"', $html);
    }

    public function testARefreshWithAStepToTakeFirstShowsItAndOneWithoutShowsNone(): void
    {
        $html = $this->render([
            self::group('force-populate-servarr', 'Get Latest from Media Managers', heavy: true, ids: [1], all: false, rows: [
                ['key' => 'sonarr_5_series_details', 'title' => 'Sonarr 5 translated titles', 'benefit' => 'Finds a series.', 'prerequisite' => 'Run Update All in Sonarr first.', 'libraries' => ['TV']],
                ['key' => 'sonarr_series_names', 'title' => 'Series names', 'benefit' => 'Finds a series.', 'prerequisite' => null, 'libraries' => ['TV']],
            ]),
        ]);

        self::assertSame(1, substr_count($html, 'library-owed-refreshes-row-prerequisite'));
        self::assertStringContainsString('<span class="library-owed-refreshes-row-prerequisite">Run&nbsp;Update All in Sonarr first.</span>', $html);
        self::assertStringContainsString('Refreshes are suggested after an upgrade', $html);
    }

    public function testNothingOwedRendersAnEmptyHiddenNode(): void
    {
        $html = $this->render([]);

        self::assertSame('<div id="owed-refreshes" hidden></div>', trim($html));
    }

    /**
     * @param list<int> $ids
     * @param list<array{key: string, title: string, benefit: string, prerequisite?: string|null, libraries: list<string>}> $rows
     * @return array<string, mixed>
     */
    private static function group(string $preset, string $label, bool $heavy, array $ids, bool $all, array $rows): array
    {
        return ['preset' => $preset, 'label' => $label, 'heavy' => $heavy, 'library_ids' => $ids, 'all_libraries' => $all, 'rows' => $rows];
    }

    private function runButton(string $html, string $preset): string
    {
        $found = preg_match('/<button[^>]*data-preset="' . preg_quote($preset, '/') . '"[^>]*>/s', $html, $match);
        self::assertSame(1, $found, 'No Run button for ' . $preset);

        return $match[0];
    }

    /** @param list<array<string, mixed>> $groups */
    private function render(array $groups): string
    {
        $file = dirname(__DIR__, 5) . '/src/Web/Views/partials/settings/libraries/owed-refreshes.php';
        $render = static function (string $__file, array $__scope): string {
            extract($__scope, EXTR_SKIP);
            ob_start();
            try {
                include $__file;
                $html = ob_get_contents();

                return is_string($html) ? $html : '';
            } finally {
                ob_end_clean();
            }
        };

        return $render($file, ['owed_refresh_groups' => $groups]);
    }
}
