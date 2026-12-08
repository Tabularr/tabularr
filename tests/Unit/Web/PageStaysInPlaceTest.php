<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The page stays where the person left it: nothing reloads it or sends it elsewhere outside
 * one reasoned allowlist, and every live region is patched in place.
 *
 * Tabularr behaves as a desktop app, so an action redraws only what it changed, and a live
 * update patches the page rather than swapping a whole list. CODING_STANDARDS "The page stays
 * where the person left it" is the rule. This test holds its two mechanical halves.
 *
 * The first half finds every `location.reload()`, `location.assign()`, `location.replace()`,
 * assignment to `location` or `location.href`, `<meta http-equiv="refresh">`, and
 * `HX-Refresh`, `HX-Redirect`, and `HX-Location` header in `web/assets/js` and `src`, comments
 * excluded, and fails on each one that {@see self::ALLOWED} does not name with its reason. An
 * entry is one of three kinds. The whole app changed under the page, such as a sign-in or a
 * restore. The person pressed a control whose name says it goes somewhere, such as a link or an
 * Open button. Or the address is a download, which the browser saves and the page stays.
 * Another window's address, such as a sign-in popup's, is not this page and is not found.
 *
 * The second half finds every element in `src/Web` whose `hx-trigger` names an event that an
 * action or a live update raises, such as `refresh`, a `*-refresh` event an action fires, or a
 * live event `from:body`, and fails on each one whose swapped element carries no
 * `data-live-morph`, so its refresh would replace it whole, unless
 * {@see self::REFRESHED_REGIONS_REPLACED_WHOLE} names its file with a reason. The events a person
 * causes on the element itself, such as `click`, `change`, and `input`, and the page's own
 * `load` draw what the person asked for and are not refreshes.
 * A live update a script handles without HTMX is outside this check and is reviewed by hand.
 */
final class PageStaysInPlaceTest extends TestCase
{
    private const string WHOLE_APP = 'The whole app changed under the page';
    private const string NAMED = 'A control whose name says it goes somewhere';
    private const string DOWNLOAD = 'A download, which leaves the page where it is';

    /**
     * The `hx-trigger` events a person causes on the page, and the page's own arrival, which
     * draw what the person asked for rather than refresh what is there.
     *
     * @var list<string>
     */
    private const array PERSONS_OWN_EVENTS = ['load', 'revealed', 'intersect', 'click', 'dblclick', 'change', 'input', 'submit', 'keyup', 'keydown', 'search', 'focus', 'blur', 'toggle', 'mouseenter', 'mouseleave'];

    /** The walk must find at least this many script files, or it read nothing. */
    private const int MIN_JS_FILES = 300;

    /** The walk must find at least this many PHP files, or it read nothing. */
    private const int MIN_PHP_FILES = 1000;

    /**
     * Every reload, redirect, and navigation the app may make, by file: a piece of the line
     * that does it, how many lines carry that piece, its kind, and why the page may leave.
     *
     * @var array<string, list<array{string, int, string, string}>>
     */
    private const array ALLOWED = [
        'web/assets/js/app/core.js' => [
            ['window.location.assign(header || "/login")', 1, self::WHOLE_APP, 'A 401 means the session ended, so the page goes to the sign-in page.'],
        ],
        'web/assets/js/app/global-events.js' => [
            ['window.location.assign(target)', 1, self::WHOLE_APP, 'An HTMX request answered 401 with the sign-in page, because the session ended.'],
            ['window.location.assign(mediaTablePathUrl(path))', 1, self::NAMED, 'The Open in Media Table button of the toast that says a path scan started.'],
        ],
        'web/assets/js/app/desktop-history.js' => [
            ['location.reload()', 1, self::NAMED, 'The Reload command of the desktop window, which the person chose.'],
        ],
        'web/assets/js/app/desktop-server.js' => [
            ['window.location.reload()', 1, self::WHOLE_APP, 'Another launch of the Server now serves the desktop window, after the Desktop switched servers or relaunched one.'],
        ],
        'web/assets/js/app/system-menu.js' => [
            ['window.location.reload()', 2, self::WHOLE_APP, 'The Server is back after a restart or an update, so the page loads from the new process.'],
        ],
        'web/assets/js/app/page-restore.js' => [
            ['win.location.reload()', 1, self::WHOLE_APP, "The browser's Back restored a page from its cache, which is older than the app."],
        ],
        'web/assets/js/app/setup-connections.js' => [
            ['window.location.reload()', 1, self::WHOLE_APP, 'A row refresh came back as the sign-in page, because the session ended.'],
        ],
        'web/assets/js/app/setup.js' => [
            ['window.location.assign(url)', 1, self::NAMED, "A Setup step's Next, Back, or Skip button, which moves to another step's page."],
            ['window.location.replace(url)', 1, self::NAMED, "A Setup step's Next, Back, or Skip button, which replaces the step's guard entry in the history."],
            ['window.location.reload()', 1, self::WHOLE_APP, "The browser's Back returned to a step whose state changed since it was drawn."],
        ],
        'web/assets/js/app/settings-bundle.js' => [
            ['download=1', 1, self::DOWNLOAD, 'Export Settings saves the settings file.'],
            ['window.location.reload()', 1, self::WHOLE_APP, 'A settings import changed settings on every page.'],
        ],
        'web/assets/js/app/settings-title-tags-sets.js' => [
            ['download=1', 1, self::DOWNLOAD, 'Export saves the tag sets file.'],
        ],
        'web/assets/js/app/settings-title-tags-transfer.js' => [
            ['download=1', 1, self::DOWNLOAD, 'Export saves the tags file.'],
        ],
        'web/assets/js/app/settings-title-tags-tag-menu.js' => [
            ['window.location.href = data.ttagBrowseUrl', 1, self::NAMED, 'The Open in Media Table item of a tag row menu.'],
        ],
        'web/assets/js/app/settings-libraries.js' => [
            ['window.location.href = href', 1, self::NAMED, 'A link the person clicked with unsaved changes, once they chose Leave Page.'],
        ],
        'web/assets/js/app/settings-moves.js' => [
            ['window.location.replace(to)', 1, self::NAMED, 'An old address of a settings page that moved, which the person opened, follows to the new address.'],
        ],
        'web/assets/js/app/settings-search.js' => [
            ['window.location.assign(row.href)', 1, self::NAMED, 'A result of the settings search, which is a link.'],
        ],
        'web/assets/js/app/top-search.js' => [
            ['window.location.assign(', 4, self::NAMED, 'The search box goes to its results, and a suggestion is a link to its title or filter.'],
        ],
        'web/assets/js/app/media-grid.js' => [
            ['window.location.assign(href)', 1, self::NAMED, 'A grid action that carries an address is a link.'],
        ],
        'web/assets/js/app/held-libraries.js' => [
            ['window.location.assign(HELD_LIBRARIES_URL)', 1, self::NAMED, 'The Open Status button of the toast about libraries on hold.'],
        ],
        'web/assets/js/app/library-access.js' => [
            ['window.location.assign(LIBRARY_ACCESS_URL)', 1, self::NAMED, 'The Open Library Access button of the toast about a refusal opens the Library Access switch, as its name says.'],
        ],
        'web/assets/js/app/subtitle-arrival-toast.js' => [
            ['window.location.assign(url)', 1, self::NAMED, 'The Open New Subtitles button of the toast about new subtitles opens the New Subtitles page, as its name says.'],
        ],
        'web/assets/js/app/tag-set-arrival.js' => [
            ['location.assign(`/settings/tags#tag-set-review=', 1, self::NAMED, "The website's Send to Tabularr address, which the person opened, opens the tag set's review on the Title Tags page."],
        ],
        'src/Web/Views/pages/migration.php' => [
            ['window.location.reload()', 2, self::WHOLE_APP, 'The database migration finished, so the app the page belongs to is new.'],
        ],
        'src/Web/Views/layout-gate.php' => [
            ['http-equiv="refresh"', 1, self::WHOLE_APP, 'The gate page shows while the app cannot answer, and a reload is how it comes back without a script.'],
        ],
        'src/Web/Controllers/SettingsBackupController.php' => [
            ["withHeader('HX-Refresh', 'true')", 1, self::WHOLE_APP, 'A restore replaced the database and the settings under every page.'],
        ],
        'src/Web/Security/ClaimGate.php' => [
            ["withHeader('HX-Redirect', self::CLAIM_PATH)", 1, self::WHOLE_APP, 'The server has no owner yet, so every page goes to the claim page.'],
        ],
        'src/Web/WebKernel.php' => [
            ["withHeader('HX-Redirect', \$decision->loginUrl)", 1, self::WHOLE_APP, 'The request needs a sign-in, so the page goes to the sign-in page.'],
        ],
    ];

    /**
     * Refreshed regions that a refresh replaces whole, by file: how many there are and why each
     * holds nothing a person could lose.
     *
     * @var array<string, array{int, string}>
     */
    private const array REFRESHED_REGIONS_REPLACED_WHOLE = [
        'src/Web/Views/pages/media-table.php' => [1, 'The wrap holds the Scan button alone, whose menu lives outside it, so a refresh loses no fold, text, or selection.'],
        'src/Web/Views/partials/settings/libraries/master-detail.php' => [1, 'The wrap holds the Scan button alone, whose menu lives outside it, so a refresh loses no fold, text, or selection.'],
        'src/Web/Views/partials/topbar-health.php' => [1, 'The badge is one button whose list opens in a popover outside it.'],
        'src/Web/Views/partials/library-stats-panel.php' => [1, 'The watcher only starts the refresh, whose answer lands in #library-stats-panel-loader, which carries data-live-morph.'],
        'src/Web/Views/partials/setup/connections.php' => [1, "app/setup-connections holds each row's typed fields, choices, and connecting state between the answer and the swap, and puts them back on the new rows, so the redraw keeps what the person typed."],
        'src/Web/Views/partials/track-preset-builder/_custom-rule-ctl.php' => [1, "The drag handle's move is the person's own edit, which redraws the rule's section as the builder's buttons do, and its answer names the handle that takes the focus."],
        'src/Web/Views/partials/track-preset-builder/_setting-names.php' => [1, "The drag handle's move is the person's own edit, which redraws the setting's section as the builder's buttons do, and its answer names the handle that takes the focus."],
        'src/Web/Views/partials/track-preset-builder/_setting-order.php' => [1, "The drag handle's move is the person's own edit, which redraws the setting's section as the builder's buttons do, and its answer names the handle that takes the focus."],
        'src/Web/Views/partials/task-monitor-footer.php' => [1, 'A refresh redraws the Task Monitor footer whole until the footer carries data-live-morph, which waits for another change to this file to land first.'],
    ];

    /**
     * Refreshed regions that name no `hx-target` of their own, by file: how many there are and
     * why no ancestor's target can take their answer.
     *
     * @var array<string, array{int, string}>
     */
    private const array REFRESHED_REGIONS_WITHOUT_A_TARGET = [
        'src/Web/Controllers/TaskPartialsController.php' => [1, "The scan activity's error answer stands in the sidebar's foot, where no ancestor names a target, and gains its own target once another change to this file lands first."],
    ];

    /**
     * The rows of the lists that a refresh patches in place, by file: a piece of the row's
     * opening tag and the attribute that tag must carry. A patch pairs elements by id, so a row
     * without one hands its node, its focus, and its open fold to whichever row takes its place.
     * A row menu that a script builds is kept across a patch while its attributes are unchanged,
     * so it carries the row's name in `data-menu-name`, and a rename builds it again.
     *
     * @var array<string, list<array{string, string}>>
     */
    private const array PATCHED_LIST_ROWS = [
        'src/Web/Views/partials/settings/notifications/target-list.php' => [['class="notifications-row', 'id='], ['class="notifications-actions-combo"', 'data-menu-name=']],
        'src/Web/Views/partials/settings/script-tasks/script-task-list.php' => [['class="script-tasks-row', 'id=']],
        'src/Web/Views/partials/settings/task-presets/preset-list.php' => [['class="data-table__group"', 'id='], ['class="task-presets-row"', 'id='], ['class="task-presets-actions-combo"', 'data-menu-name=']],
        'src/Web/Views/partials/settings/triggers/trigger-list.php' => [['class="triggers-row', 'id='], ['class="triggers-actions-combo"', 'data-menu-name=']],
        'src/Web/Views/partials/trash-table.php' => [['data-trash-row=', 'id=']],
        'src/Web/Views/partials/events-table.php' => [['<tr id="event-<', 'id='], ['class="data-table__detail"', 'id=']],
        'src/Web/Views/partials/backup-list-table.php' => [['<tr id="backup-', 'id=']],
        'src/Web/Views/partials/settings/backups/library-list-table.php' => [['<tr id="library-list-', 'id=']],
        'src/Web/Views/partials/settings/backups/watch-history-table.php' => [['<tr id="watch-history-save-', 'id=']],
        'src/Web/Views/partials/settings/tags/apps.php' => [['class="card card--sm ttag-sync-app ', 'id=']],
        'src/Web/Views/partials/settings/tags/nav.php' => [['class="section-nav-item ttag-nav-item', 'id=']],
        'src/Web/Views/partials/settings/libraries/master-detail.php' => [
            ['settings-master-item is-active"', 'id='],
            ['settings-master-item"', 'id='],
            ['class="library-detail library-detail-single"', 'id='],
            ['library-detail-single library-paths-head"', 'id='],
            ['<tbody ', 'id='],
            ['class="library-path-row"', 'id='],
            ['class="lib-scan-combo', 'data-menu-name='],
            ['class="path-actions-combo"', 'data-menu-name='],
            ['library-detail-danger"', 'id='],
        ],
    ];

    public function testTheWalkReadsTheWholeApp(): void
    {
        self::assertGreaterThanOrEqual(self::MIN_JS_FILES, count(self::files('web/assets/js', '.js')), 'The script walk collapsed, so this guard would pass without reading anything.');
        self::assertGreaterThanOrEqual(self::MIN_PHP_FILES, count(self::files('src', '.php')), 'The PHP walk collapsed, so this guard would pass without reading anything.');
    }

    public function testTheDetectorsFindAPlantedReload(): void
    {
        self::assertSame([2, 3, 4, 5, 6], array_keys(self::jsFindings(implode("\n", [
            '// window.location.reload() in a comment is not found',
            'button.onclick = () => window.location.reload();',
            'location.href = "/media";',
            'win.location.assign(next);',
            'document.location = "/";',
            'window.location.replace(url);',
            'const location = rows[0];',
            'host.dataset.location = value;',
            '<div data-location="short">',
            'popup.location.href = approveUrl;',
        ]), 0)));
        self::assertSame([2, 3], array_keys(self::phpFindings(implode("\n", [
            '<?php // HX-Refresh in a comment is not found',
            "return Response::html('')->withHeader('HX-Refresh', 'true');",
            '?><script>window.location.reload();</script>',
        ]))));
        self::assertSame([2, 5, 6, 7, 8, 10, 16], self::refreshedRegionsReplacedWhole(implode("\n", [
            '<div id="a" hx-get="/a"',
            ' hx-trigger="x from:body, live-updates-opened from:body">',
            '<div id="b" hx-trigger="live-updates-opened from:body" data-live-morph>',
            "<?php \$kept = ['hx-trigger' => 'live-updates-opened from:body', 'data-live-morph' => true]; ?>",
            "<?php \$lost = ['hx-trigger' => 'live-updates-opened from:body']; ?>",
            '<div id="c" hx-get="/c" hx-trigger="load, refresh" hx-swap="innerHTML">',
            '<div id="d" hx-trigger="notes-refresh">',
            '<div id="e" hx-trigger="<?= $triggers ?>" hx-swap="outerHTML">',
            '<input name="q" hx-get="/q" hx-trigger="input changed delay:300ms, search">',
            "<?php \$built = ['hx-trigger' => \$events]; ?>",
            '<select hx-get="/s" hx-trigger="change, load">',
            '<div id="f" hx-trigger="load, refresh" <?= $on ? "data-x" : "" ?> data-live-morph>',
            '<form hx-post="/g" hx-trigger="change, pane-pause" hx-swap="none">',
            '<button hx-get="/h" hx-trigger="list-refresh" hx-target="#list">',
            '<div id="list" data-live-morph></div>',
            '<button hx-get="/i" hx-trigger="list-refresh" hx-target="#elsewhere">',
        ])));
        self::assertSame([1, 4], self::refreshedRegionsWithoutATarget(implode("\n", [
            '<div id="a" hx-get="/a" hx-trigger="load, refresh" data-live-morph>',
            '<div id="b" hx-get="/b" hx-trigger="refresh" hx-target="this" data-live-morph>',
            '<div id="c" hx-trigger="refresh" data-live-morph>',
            "<?php \$attributes = ['hx-get' => '/d', 'hx-trigger' => 'load, refresh', 'data-live-morph' => true]; ?>",
            "<?php \$aimed = ['hx-get' => '/e', 'hx-trigger' => 'refresh', 'hx-target' => 'this']; ?>",
            '<input name="q" hx-get="/q" hx-trigger="input changed delay:300ms">',
        ])));
    }

    public function testNothingReloadsOrLeavesThePageOutsideTheAllowlist(): void
    {
        $found = [];
        foreach (self::files('web/assets/js', '.js') as $file) {
            foreach (self::jsFindings((string) file_get_contents(self::root() . '/' . $file), 0) as $line => $text) {
                $found[$file][$line] = $text;
            }
        }
        foreach (self::files('src', '.php') as $file) {
            foreach (self::phpFindings((string) file_get_contents(self::root() . '/' . $file)) as $line => $text) {
                $found[$file][$line] = $text;
            }
        }

        $unlisted = [];
        $miscounted = [];
        foreach ($found as $file => $lines) {
            $entries = self::ALLOWED[$file] ?? [];
            $counts = array_fill(0, count($entries), 0);
            foreach ($lines as $line => $text) {
                $index = self::entryFor($entries, $text);
                if ($index === null) {
                    $unlisted[] = $file . ':' . $line . '  ' . $text;
                    continue;
                }
                $counts[$index]++;
            }
            foreach ($entries as $index => [$piece, $count]) {
                if ($counts[$index] !== $count) {
                    $miscounted[] = sprintf('%s: "%s" is listed %d times and found %d times', $file, $piece, $count, $counts[$index]);
                }
            }
        }
        foreach (array_diff_key(self::ALLOWED, $found) as $file => $entries) {
            $miscounted[] = $file . ' is listed but holds none of its entries.';
        }

        self::assertSame([], $unlisted, "These reload the page or send it elsewhere. An action redraws only what it changed,\n"
            . "and only a control whose name says it goes somewhere leaves the page. When the whole app\n"
            . "changed under the page, list the line in ALLOWED with its reason:\n  " . implode("\n  ", $unlisted));
        self::assertSame([], $miscounted, "The allowlist no longer matches the code. Remove an entry whose line is gone, and\n"
            . "never raise a count without a reason for the new line:\n  " . implode("\n  ", $miscounted));
    }

    public function testEveryRefreshedRegionIsPatchedInPlace(): void
    {
        $unlisted = [];
        $miscounted = [];
        $seen = [];
        foreach (self::files('src/Web', '.php') as $file) {
            $lines = self::refreshedRegionsReplacedWhole((string) file_get_contents(self::root() . '/' . $file));
            if ($lines === []) {
                continue;
            }
            $seen[$file] = true;
            $listed = self::REFRESHED_REGIONS_REPLACED_WHOLE[$file] ?? null;
            if ($listed === null) {
                foreach ($lines as $line) {
                    $unlisted[] = $file . ':' . $line;
                }
                continue;
            }
            if ($listed[0] !== count($lines)) {
                $miscounted[] = sprintf('%s: %d listed and %d found', $file, $listed[0], count($lines));
            }
        }
        foreach (array_diff_key(self::REFRESHED_REGIONS_REPLACED_WHOLE, $seen) as $file => $listed) {
            $miscounted[] = $file . ' is listed but holds no refreshed region that is replaced whole.';
        }

        self::assertSame([], $unlisted, "These live regions are replaced whole by each refresh, which closes folds and menus,\n"
            . "drops typed text and a selection, and resets the scroll inside them. Add data-live-morph,\n"
            . "or list the file with the reason it holds nothing a person could lose:\n  " . implode("\n  ", $unlisted));
        self::assertSame([], $miscounted, "The refreshed region allowlist no longer matches the views:\n  " . implode("\n  ", $miscounted));
    }

    public function testEveryRefreshedRegionNamesItsOwnTarget(): void
    {
        $found = [];
        $miscounted = [];
        $seen = [];
        foreach (self::files('src/Web', '.php') as $file) {
            $lines = self::refreshedRegionsWithoutATarget((string) file_get_contents(self::root() . '/' . $file));
            if ($lines === []) {
                continue;
            }
            $seen[$file] = true;
            $listed = self::REFRESHED_REGIONS_WITHOUT_A_TARGET[$file] ?? null;
            if ($listed !== null) {
                if ($listed[0] !== count($lines)) {
                    $miscounted[] = sprintf('%s: %d listed and %d found', $file, $listed[0], count($lines));
                }
                continue;
            }
            foreach ($lines as $line) {
                $found[] = $file . ':' . $line;
            }
        }
        foreach (array_diff_key(self::REFRESHED_REGIONS_WITHOUT_A_TARGET, $seen) as $file => $listed) {
            $miscounted[] = $file . ' is listed but holds no refreshed region without a target.';
        }
        self::assertSame([], $miscounted, "The list of refreshed regions without a target no longer matches the views:\n  " . implode("\n  ", $miscounted));

        self::assertSame([], $found, "These refreshed regions name no hx-target, so they take the one an ancestor names, and a\n"
            . "settings form around them sends each refresh into its save status instead of the region.\n"
            . "Add hx-target=\"this\" with hx-disinherit=\"hx-target\", so the controls inside keep their own:\n  " . implode("\n  ", $found));
    }

    public function testEveryRowOfAPatchedListCarriesItsId(): void
    {
        $missing = [];
        foreach (self::PATCHED_LIST_ROWS as $file => $rules) {
            $source = (string) file_get_contents(self::root() . '/' . $file);
            foreach ($rules as [$piece, $attribute]) {
                $found = 0;
                for ($at = strpos($source, $piece); $at !== false; $at = strpos($source, $piece, $at + 1)) {
                    $found++;
                    [$start, $end] = self::tagAround($source, $at);
                    // The name starts after a space or a quote, so `data-connection-id=` is no `id=`.
                    if (preg_match('/(?<![\w-])' . preg_quote($attribute, '/') . '/', substr($source, $start, $end - $start)) !== 1) {
                        $missing[] = sprintf('%s:%d  %s has no %s', $file, substr_count(substr($source, 0, $at), "\n") + 1, $piece, rtrim($attribute, '='));
                    }
                }
                if ($found === 0) {
                    $missing[] = $file . ' holds no ' . $piece . ', so its entry no longer matches the view.';
                }
            }
        }

        self::assertSame([], $missing, "A row of a list that a refresh patches in place needs an id, and a row menu a script builds needs\n"
            . "the row's name, or the patch gives one row's node, focus, and fold to another:\n  " . implode("\n  ", $missing));
    }

    /**
     * The index of the entry whose piece the line carries, or null.
     *
     * @param list<array{string, int, string, string}> $entries
     */
    private static function entryFor(array $entries, string $text): ?int
    {
        foreach ($entries as $index => [$piece]) {
            if (str_contains($text, $piece)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The lines of a script that reload the page or change its address, by line number from
     * `$offset + 1`. A line that starts a comment is skipped, as is another window's address.
     *
     * @return array<int, string>
     */
    private static function jsFindings(string $source, int $offset): array
    {
        $object = '(?:(?:window|document|self|top|parent|globalThis|win)\s*\.\s*)?';
        $patterns = [
            '/(?<![\w$.-])' . $object . 'location\s*\.\s*(?:reload|assign|replace)\s*\(/',
            '/(?<![\w$.-])' . $object . 'location(?:\s*\.\s*href)?\s*=(?![=>])/',
        ];
        $found = [];
        foreach (preg_split('/\R/', $source) ?: [] as $index => $line) {
            $trimmed = ltrim($line);
            if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '/*')) {
                continue;
            }
            if (preg_match('/\b(?:const|let|var)\s+location\b/', $line) === 1) {
                continue;
            }
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $line) === 1) {
                    $found[$offset + $index + 1] = trim($line);
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * The lines of a PHP file whose code, strings, or markup reload the page or redirect it,
     * comments excluded by the tokenizer.
     *
     * @return array<int, string>
     */
    private static function phpFindings(string $source): array
    {
        $lines = preg_split('/\R/', $source) ?: [];
        $found = [];
        foreach (token_get_all($source) as $token) {
            if (!is_array($token) || in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            [, $text, $start] = $token;
            foreach (self::jsFindings($text, $start - 1) as $line => $unused) {
                $found[$line] = trim($lines[$line - 1] ?? '');
            }
            if (preg_match_all('/HX-(?:Refresh|Redirect|Location)\b|http-equiv=["\']?refresh/i', $text, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[0] as [, $at]) {
                    $line = $start + substr_count(substr($text, 0, $at), "\n");
                    $found[$line] = trim($lines[$line - 1] ?? '');
                }
            }
        }
        ksort($found);

        return $found;
    }

    /**
     * The lines of the refreshed regions in a view that carry no `data-live-morph`.
     *
     * A refreshed region is an element whose `hx-trigger` names an event that something other
     * than the person's own input on the page raises: an action's `refresh`, a live event, an
     * event `from:body`, or a trigger the view builds in code, whose events this cannot read.
     * The events a person causes directly, such as `click`, `change`, and `input`, and the
     * page's own `load`, `revealed`, and `intersect`, draw what the person asked for and are
     * not refreshes. The tag runs as {@see self::tagAround()} finds it.
     *
     * @return list<int>
     */
    private static function refreshedRegionsReplacedWhole(string $source): array
    {
        $lines = [];
        foreach (self::refreshTags($source) as $line => $tag) {
            if (!str_contains(self::swappedTag($source, $tag), 'data-live-morph')) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * The opening tags of the refreshed regions in a view, by the line their `hx-trigger` is on.
     * A region whose answer swaps nothing, `hx-swap="none"`, is left out.
     *
     * @return array<int, string>
     */
    private static function refreshTags(string $source): array
    {
        $tags = [];
        $found = preg_match_all('/hx-trigger\s*=\s*(["\'])|([\'"])hx-trigger\2\s*=>\s*/', $source, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($found > 0 ? $matches : [] as $match) {
            $at = (int) $match[0][1];
            $valueStart = $at + strlen($match[0][0]);
            $value = self::triggerValue($source, $valueStart, isset($match[1][0]) && $match[1][0] !== '' ? $match[1][0] : null);
            if (!self::namesARefresh($value)) {
                continue;
            }
            [$start, $end] = self::tagAround($source, $at);
            $tag = substr($source, $start, $end - $start);
            if (preg_match('/hx-swap\s*=\s*["\']none["\']/', $tag) === 1) {
                continue;
            }
            $tags[substr_count(substr($source, 0, $at), "\n") + 1] = $tag;
        }

        return $tags;
    }

    /**
     * The lines of the refreshed regions in a view that send a request and name no `hx-target`.
     * Such a region takes the target its nearest ancestor names, so a settings form around it
     * sends each refresh into the form's save status and the region never changes. A region
     * whose trigger only raises a request elsewhere, with no verb of its own, is not counted.
     * The region names `hx-disinherit="hx-target"` beside it, so the controls inside keep
     * targeting themselves rather than the region, but only the target is checked here.
     *
     * @return list<int>
     */
    private static function refreshedRegionsWithoutATarget(string $source): array
    {
        $lines = [];
        foreach (self::refreshTags($source) as $line => $tag) {
            if (preg_match('/hx-(?:get|post|put|patch|delete)\b/', $tag) === 1 && preg_match('/hx-target\b/', $tag) !== 1) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * The opening tag of the element a refresh swaps: the tag itself, or the tag of the element
     * its `hx-target` names by id when the view holds that element too. A target the view does
     * not hold is returned as nothing, so the region counts as replaced whole.
     */
    private static function swappedTag(string $source, string $tag): string
    {
        if (preg_match('/hx-target\s*=\s*["\']#([\w-]+)["\']/', $tag, $target) !== 1) {
            return $tag;
        }
        $id = strpos($source, 'id="' . $target[1] . '"');
        if ($id === false) {
            return '';
        }
        [$start, $end] = self::tagAround($source, $id);

        return substr($source, $start, $end - $start);
    }

    /**
     * The text of an `hx-trigger` value that starts at `$at`. In markup it runs to its closing
     * quote, past any PHP echo inside it. In a PHP array it is the string literal after the
     * arrow, and any other expression is returned as `<?` so it counts as unreadable.
     */
    private static function triggerValue(string $source, int $at, ?string $quote): string
    {
        if ($quote === null) {
            $quote = $source[$at] ?? '';
            if ($quote !== "'" && $quote !== '"') {
                return '<?';
            }
            $at++;
        }
        $value = '';
        $length = strlen($source);
        while ($at < $length && $source[$at] !== $quote) {
            if (substr($source, $at, 2) === '<?') {
                $close = strpos($source, '?>', $at);
                $close = $close === false ? $length : $close + 2;
                $value .= substr($source, $at, $close - $at);
                $at = $close;
                continue;
            }
            $value .= $source[$at];
            $at++;
        }

        return $value;
    }

    /** Whether an `hx-trigger` value names an event that refreshes the region, as {@see self::refreshedRegionsReplacedWhole()} defines one. */
    private static function namesARefresh(string $value): bool
    {
        if (str_contains($value, '<?') || str_contains($value, 'from:body')) {
            return true;
        }
        foreach (explode(',', $value) as $part) {
            $event = preg_replace('/\[.*$/', '', strtok(trim($part), " \t\n") ?: '');
            if ($event !== '' && !in_array($event, self::PERSONS_OWN_EVENTS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where the opening tag around the attribute at `$at` starts and ends. In markup the tag
     * runs from the `<` and a letter before it to the first `>` after it that closes no PHP tag
     * and no arrow. An attribute in PHP code, such as an attribute array, belongs to the PHP
     * block around it, which then carries the other attributes too.
     *
     * @return array{int, int}
     */
    private static function tagAround(string $source, int $at): array
    {
        $before = substr($source, 0, $at);
        $phpOpen = strrpos($before, '<?');
        $phpClose = strrpos($before, '?>');
        if ($phpOpen !== false && ($phpClose === false || $phpOpen > $phpClose)) {
            $end = strpos($source, '?>', $at);

            return [$phpOpen, $end === false ? strlen($source) : $end];
        }
        $start = preg_match_all('/<[a-zA-Z]/', $before, $opens, PREG_OFFSET_CAPTURE) > 0 ? $opens[0][count($opens[0]) - 1][1] : 0;
        $end = strlen($source);
        for ($cursor = $at; $cursor < strlen($source); $cursor++) {
            if (substr($source, $cursor, 2) === '<?') {
                $close = strpos($source, '?>', $cursor);
                $cursor = $close === false ? strlen($source) : $close + 1;
                continue;
            }
            if ($source[$cursor] === '>' && !in_array($source[$cursor - 1] ?? '', ['?', '=', '-'], true)) {
                $end = $cursor;
                break;
            }
        }

        return [$start, $end];
    }

    /** @return list<string> the files under `$dir` with the extension, relative to the root */
    private static function files(string $dir, string $extension): array
    {
        $files = [];
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::root() . '/' . $dir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($walk as $entry) {
            if ($entry instanceof SplFileInfo && $entry->isFile() && str_ends_with($entry->getFilename(), $extension)) {
                $files[] = substr(str_replace('\\', '/', $entry->getPathname()), strlen(self::root()) + 1);
            }
        }
        sort($files);

        return $files;
    }

    private static function root(): string
    {
        return str_replace('\\', '/', dirname(__DIR__, 3));
    }
}
