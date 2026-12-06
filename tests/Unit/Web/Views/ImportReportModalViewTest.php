<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Backup\SettingsBundle\ImportOutcome;
use App\Core\Utils\SettingsPath;
use App\Web\Presenters\ViewEscape;
use PHPUnit\Framework\TestCase;

/**
 * Settings to Database. The post-import report.
 *
 * The dialog exists because of one real incident: an import carried twenty-one library paths
 * from another machine, none of which exist here, and the only place that was ever said was
 * the task-worker log. As a wall of `[Config] Library path does not exist`, hours later,
 * with nothing tying it back to the import. The banner that did say so was destroyed by the
 * page reload the import itself asked for.
 */
final class ImportReportModalViewTest extends TestCase
{
    private const string PARTIAL = __DIR__ . '/../../../../src/Web/Views/partials/import-report-modal.php';

    /** Every path, never a sample: each one is a directory somebody has to go and fix. */
    public function testEveryUnreachableLibraryPathIsNamed(): void
    {
        $paths = [];
        for ($index = 1; $index <= 21; $index++) {
            $paths[] = '/srv/library/Series/SHOW-' . $index;
        }

        $html = $this->render($this->outcome(missingPaths: $paths));

        foreach ($paths as $path) {
            self::assertStringContainsString('<code>' . ViewEscape::shownPath($path) . '</code>', $html);
        }
        self::assertStringContainsString('21 imported paths do not exist on this machine', $html);
        self::assertStringContainsString('Settings' . SettingsPath::FIRST_ARROW . '<a class="reference-link" href="/settings/libraries" aria-label="' . SettingsPath::Libraries->value . '">Libraries</a>', $html);
        // Long lists scroll inside the dialog rather than pushing Done off the bottom.
        self::assertStringContainsString('report-notes--scrollable', $html);
    }

    public function testKeylessConnectionsAreNamedAsWaitingRatherThanBroken(): void
    {
        $html = $this->render($this->outcome(keysNeeded: ['Sonarr Main', 'Radarr Main']));

        self::assertStringContainsString('Connections Needing a Key', $html);
        self::assertStringContainsString('Sonarr Main', $html);
        self::assertStringContainsString('Radarr Main', $html);
    }

    /**
     * The report names the switch the connection's dialog shows, as the restore note does, in the
     * plural for several connections and in the singular for one.
     */
    public function testKeylessConnectionsNameTheEnabledSwitch(): void
    {
        $several = self::text($this->render($this->outcome(keysNeeded: ['Sonarr Main', 'Radarr Main'])));
        $one = self::text($this->render($this->outcome(keysNeeded: ['Sonarr Main'])));

        self::assertStringContainsString('These connections arrived turned off, because the file carries no API key for them.', $several);
        self::assertStringContainsString('Enter each key on the ' . SettingsPath::Connections->value . ' page, then turn on each connection\'s Enabled switch.', $several);
        self::assertStringContainsString('This connection arrived turned off, because the file carries no API key for it.', $one);
        self::assertStringContainsString('Enter the key on the ' . SettingsPath::Connections->value . ' page, then turn on the connection\'s Enabled switch.', $one);
        self::assertStringNotContainsString('switch the connection on', $several . $one);
    }

    /** The words a reader sees, with the markup and the line breaks of the template taken out. */
    /** The report's text with runs of ordinary white space folded, which keeps a no-break space a page name holds. */
    private static function text(string $html): string
    {
        return (string) preg_replace('/[ \t\r\n]+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
    }

    /**
     * A group that landed nothing keeps its row. "0 schedules" is an answer; an absent row
     * is the silence this report was built to end.
     */
    public function testAGroupThatLandedNothingStillGetsARow(): void
    {
        $html = $this->render($this->outcome(counts: [
            ['label' => 'Settings', 'count' => 65],
            ['label' => 'Schedules', 'count' => 0],
        ]));

        self::assertStringContainsString('<th scope="row" class="data-table__fill" title="Schedules" data-title-value>Schedules</th>', $html);
        self::assertStringContainsString('<td class="data-table__num">0</td>', $html);
        self::assertStringContainsString('<td class="data-table__num">65</td>', $html);
        // The media-table class brings row hover and a tinted header column that
        // do not belong on a figures summary.
        self::assertStringNotContainsString('media-table', $html);
    }

    /**
     * Closing is what reloads the page (settings-bundle.js), so every exit has to be
     * recognizable as one. The × as much as Done.
     */
    public function testEveryWayOutOfTheDialogIsMarkedAsOne(): void
    {
        $html = $this->render($this->outcome());

        self::assertSame(2, substr_count($html, 'data-import-report-close'));
        self::assertStringContainsString('Closing this reloads the page', $html);
    }

    /** Nothing to report is not a reason to render half a dialog. */
    public function testACleanImportRendersNoAttentionSections(): void
    {
        $html = $this->render($this->outcome());

        self::assertStringNotContainsString('Missing Library Paths', $html);
        self::assertStringNotContainsString('Connections Needing a Key', $html);
        self::assertStringNotContainsString('Import Notes', $html);
        self::assertStringNotContainsString('Trigger URLs to Change', $html);
    }

    /**
     * A trigger that answers at another URL names the URL its app still calls and the one
     * to paste, with the readable name the trigger wizard ends it with.
     */
    public function testEveryTriggerAtANewUrlNamesItsOldAndNewUrl(): void
    {
        $html = $this->render($this->outcome(changedTriggerUrls: [
            ['name' => 'Bazarr: Clean Subtitle Files', 'oldPath' => '/hooks/triggers/9/bazarr-clean-subtitle-files', 'newPath' => '/hooks/triggers/0123456789abcdef0123456789abcdef/bazarr-clean-subtitle-files'],
            ['name' => 'Script cleanup', 'oldPath' => '', 'newPath' => '/hooks/triggers/fedcba9876543210fedcba9876543210/script-cleanup'],
        ]));

        self::assertStringContainsString('Trigger URLs to Change', $html);
        self::assertStringContainsString('<code>/<bdi>hooks</bdi>/<bdi>triggers</bdi>/<bdi>9</bdi>/<bdi>bazarr-clean-subtitle-files</bdi></code>', $html);
        self::assertStringContainsString('<code data-hook-path="/hooks/triggers/0123456789abcdef0123456789abcdef/bazarr-clean-subtitle-files">' . ViewEscape::shownPath('/hooks/triggers/0123456789abcdef0123456789abcdef/bazarr-clean-subtitle-files') . '</code>', $html);
        self::assertStringContainsString('from a file older than trigger numbers, now at', $html);
        self::assertStringContainsString('data-hook-path="/hooks/triggers/fedcba9876543210fedcba9876543210/script-cleanup"', $html);
    }

    /** Each saved preset the import replaced is named, with what happened to it and why. */
    public function testEverySavedPresetTheImportReplacedIsNamed(): void
    {
        $clean = $this->render($this->outcome());
        self::assertStringNotContainsString('Presets Replaced', $clean);

        $html = $this->render($this->outcome(replacedPresets: ['Column preset "Mine <wide>"', 'Filter preset "Big files"']));

        self::assertStringContainsString('<label id="import-report-replaced-label">Presets Replaced</label>', $html);
        self::assertStringContainsString('The file has a preset that matches each of these presets, because it has the same name or, for a task preset, because it was exported from that preset, so the import replaced the preset here with the one from the file.', $html);
        self::assertStringContainsString('<li>Column preset &quot;Mine &lt;wide&gt;&quot;</li>', $html);
        self::assertStringContainsString('<li>Filter preset &quot;Big files&quot;</li>', $html);
    }

    public function testEveryScheduleTriggerAndTagRuleThatArrivedOffIsNamed(): void
    {
        $html = $this->render($this->outcome(switchedOff: ['Nightly <scan>: new schedule', 'Bazarr cleans: trigger the file changes', 'Anime: new tag rule']));

        self::assertStringContainsString('Schedules, Triggers, and Tag Rules Switched Off', $html);
        self::assertStringContainsString('<li>Nightly &lt;scan&gt;: new schedule</li>', $html);
        self::assertStringContainsString('<li>Bazarr cleans: trigger the file changes</li>', $html);
        self::assertStringContainsString('<li>Anime: new tag rule</li>', $html);
    }

    /**
     * @param list<array{label: string, count: int}> $counts
     * @param list<string> $missingPaths
     * @param list<string> $keysNeeded
     * @param list<string> $notes
     * @param list<array{name: string, oldPath: string, newPath: string}> $changedTriggerUrls
     * @param list<string> $switchedOff
     * @param list<string> $replacedPresets
     */
    private function outcome(
        array $counts = [['label' => 'Settings', 'count' => 4]],
        array $missingPaths = [],
        array $keysNeeded = [],
        array $notes = [],
        array $changedTriggerUrls = [],
        array $switchedOff = [],
        array $replacedPresets = [],
    ): ImportOutcome {
        return new ImportOutcome(
            headline    : 'Imported 4 settings.',
            counts      : $counts,
            tags        : '',
            missingPaths: $missingPaths,
            keysNeeded  : $keysNeeded,
            changedTriggerUrls: $changedTriggerUrls,
            replacedPresets: $replacedPresets,
            switchedOff : $switchedOff,
            notes       : $notes,
            exportedAt  : '',
            version     : 2,
        );
    }

    private function render(ImportOutcome $outcome): string
    {
        ob_start();
        try {
            include self::PARTIAL;
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}
