<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\SettingsRegistry;
use App\Scheduling\Models\Schedule;
use App\Tasks\System\BackUpDatabaseSystemTask;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\CheckedViewRenderer;

/** Guards behavior-bearing markup that must survive moving controls between settings pages. */
final class SettingsInformationArchitectureRegressionTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $_SESSION['_csrf_token'] = 'settings-ia-test-token';
    }

    protected function tearDown(): void
    {
        unset($_SESSION['_csrf_token']);
    }

    public function testScanningKeepsMultilinePatternsAndExtensionTokenFields(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/scanning.php', $this->scalarPayload()));

        self::assertSame(1, $this->queryCount($xpath, '//textarea[@name="library.exclude.ignore_patterns"]'));
        self::assertSame(1, $this->queryCount($xpath, '//textarea[@name="library.exclude.no_enrich_patterns"]'));
        self::assertSame(4, $this->queryCount($xpath, '//*[@data-token-field and contains(@data-token-field, \'"catalog":"extension"\')]'));
        self::assertSame(2, $this->queryCount($xpath, '//*[@data-token-field and @data-suggested-value]'));
        self::assertSame(1, $this->queryCount($xpath, '//details[contains(@class, "settings-token-ref")]/summary[normalize-space()="Matching Reference"]'));
        self::assertSame(1, $this->queryCount($xpath, '//code[normalize-space()="*/Extras/*"]'));
    }

    /** HTMX islands inside a scalar form must not inherit its save-status target. */
    public function testScalarPageLoadersTargetTheirOwnStableContainers(): void
    {
        $tools = $this->xpath($this->renderer->render('pages/settings/tools.php', $this->scalarPayload() + [
            'external_tools' => [],
        ]));
        self::assertSame(1, $this->queryCount($tools, '//*[@id="managed-tools-list" and @hx-target="this"]'));

        $database = $this->xpath($this->renderer->render('pages/settings/database.php', $this->scalarPayload() + [
            'automatic' => [],
            'config'    => null,
        ]));
        self::assertSame(1, $this->queryCount($database, '//*[@id="database-size-card" and @hx-target="this"]'));

        $scanning = $this->xpath($this->renderer->render('pages/settings/scanning.php', $this->scalarPayload()));
        self::assertSame(1, $this->queryCount(
            $scanning,
            '//*[@id="extension-groups-settings" and @hx-target="this" and @data-settings-form-exclude]',
        ));

        $extensionGroups = $this->xpath($this->renderer->render('partials/extension-groups-settings.php', [
            'mergedGroups'  => [],
            'overrideNames' => [],
            'csrfToken'     => 'settings-ia-test-token',
        ]));
        self::assertSame(1, $this->queryCount(
            $extensionGroups,
            '//*[@id="extension-groups-settings" and @data-settings-form-exclude]',
        ));
    }

    /** On the shell a switch says its own state, so a row carries the switch with its hidden field and no caption. */
    public function testScalarBooleanControlsShowTheirCurrentState(): void
    {
        $backups = $this->xpath($this->renderer->render('pages/settings/backups.php', $this->scalarPayload() + [
            'supportExportDir' => '',
        ]));
        self::assertSame(1, $this->queryCount(
            $backups,
            '//div[contains(concat(" ", normalize-space(@class), " "), " settings-row ")][.//strong[normalize-space()="Compress Backups"]]//label[contains(concat(" ", normalize-space(@class), " "), " switch ")]/input[@type="hidden" and @name="backups.compress"]',
        ));
        self::assertSame(0, $this->queryCount(
            $backups,
            '//div[contains(concat(" ", normalize-space(@class), " "), " settings-row ")]//span[contains(concat(" ", normalize-space(@class), " "), " switch-label ")]',
        ));

        $scanning = $this->xpath($this->renderer->render('pages/settings/scanning.php', $this->scalarPayload()));
        self::assertSame(1, $this->queryCount(
            $scanning,
            '//div[contains(concat(" ", normalize-space(@class), " "), " settings-row ")][.//strong[normalize-space()="Skip Hidden Paths"]]//label[contains(concat(" ", normalize-space(@class), " "), " switch ")]/input[@type="hidden" and @name="skip_hidden"]',
        ));
    }

    /** Backups reports schedule state and exposes it to the local shared editor. */
    public function testBackupScheduleCardIsEditableWithNextRun(): void
    {
        $schedule = new Schedule(
            id           : 7,
            scheduleName : 'Back Up Database',
            kind         : Schedule::KIND_SYSTEM,
            systemKey    : 'database-backup',
            taskKey       : TaskKeys::of(BackUpDatabaseSystemTask::class),
            presetIds    : [],
            options      : [],
            targetPaths  : [],
            intervalValue: 3,
            intervalUnit : 'Days',
            anchorTime   : '01:00',
            enabled      : true,
            nextDueAt    : '2026-09-01 08:00:00',
            lastRunAt    : null,
            lastJobId    : null,
            createdAt    : '2026-08-01 08:00:00',
            updatedAt    : '2026-08-01 08:00:00',
        );
        $html = $this->renderer->render('partials/backup-schedule-card.php', [
            'schedule' => $schedule,
            'error'    => '',
        ]);

        self::assertStringContainsString('Every 3 days at 01:00', $html);
        self::assertStringContainsString('Next run:', $html);
        self::assertStringContainsString('2026-09-01 08:00:00 UTC', $html);
        self::assertStringContainsString('data-backup-schedule-edit', $html);
        self::assertStringContainsString('data-sched-interval-value="3"', $html);
        self::assertStringContainsString('href="/settings/system-schedules?setting=schedules.database_backup#system-schedules"', $html);
    }

    public function testDatabaseKeepsMaintenanceActionContracts(): void
    {
        $html = $this->renderer->render('pages/settings/database.php', $this->scalarPayload() + [
            'automatic' => [],
            'config'    => null,
        ]);

        self::assertStringContainsString('id="maintenance-actions-status"', $html);
        self::assertStringContainsString('id="purge-orphaned-btn"', $html);
        self::assertStringContainsString('once a week', $html);
        self::assertStringContainsString('href="/settings/system-schedules?setting=schedules.database_optimize#system-schedules"', $html);
        self::assertStringContainsString('never started automatically after adding or removing a library', $html);
        self::assertStringContainsString('data-database-action="purge"', $html);
        self::assertStringContainsString('data-automatic-field', $html);
        self::assertSame(1, $this->queryCount($this->xpath($html), '//button[@id="database-optimize-btn" and not(@hx-vals)]'));
        self::assertStringContainsString('hx-swap="outerHTML"', $html);
        self::assertSame(1, $this->queryCount(
            $this->xpath($html),
            '//section[@id="performance"]//div[contains(concat(" ", normalize-space(@class), " "), " settings-row ")][@data-advanced]',
        ));
        // The database directory is the shell's read-only field: a locked input with no
        // name, so it can be copied and never posts, rather than a box that invites an
        // edit config.json alone can make.
        self::assertSame(1, $this->queryCount(
            $this->xpath($html),
            '//div[contains(@class,"settings-readonly")]/input[@readonly and @aria-label="Database folder" and not(@name)]',
        ));
        // Each maintenance action is a row with its button in the value column, and the
        // three that remove records are the danger recipe.
        foreach (['database-optimize-btn', 'purge-orphaned-btn', 'purge-emptied-titles-btn', 'purge-albums-without-media-btn'] as $buttonId) {
            self::assertSame(1, $this->queryCount(
                $this->xpath($html),
                '//section[@id="maintenance"]//div[contains(concat(" ", normalize-space(@class), " "), " settings-row-value ")]/button[@id="' . $buttonId . '"]',
            ));
        }
        self::assertSame(3, $this->queryCount(
            $this->xpath($html),
            '//section[@id="maintenance"]//button[contains(concat(" ", normalize-space(@class), " "), " btn--danger ")]',
        ));
    }

    /**
     * The files Tabularr set aside are a section of their own, with its heading and its link under On
     * This Page like every other section, and the page has neither while there are none.
     */
    public function testSetAsideFilesAreASectionOfTheirOwnOnlyWhileThereAreAny(): void
    {
        $file = new \App\Backup\SetAsideFile(\App\Backup\SetAsideFolder::Databases, 'tabularr.db.set-aside-20261219-000021', 'tabularr.db', '2026-12-19 00:00:21', 4096);
        $with = $this->xpath($this->renderer->render('pages/settings/backups.php', $this->scalarPayload() + [
            'supportExportDir' => '',
            'setAsideFiles'    => [$file],
        ]));

        self::assertSame(1, $this->queryCount($with, '//section[@id="set-aside"]//h2[normalize-space()="Set-Aside Files"]'));
        self::assertSame(1, $this->queryCount($with, '//section[@id="set-aside"]//div[@id="set-aside-files"]//tbody/tr'));
        self::assertSame(1, $this->queryCount($with, '//nav[@aria-label="On this page"]//a[@href="#set-aside" and normalize-space()="Set-Aside Files"]'));
        self::assertSame(0, $this->queryCount($with, '//section[@id="history"]//*[@id="set-aside-files"]'));

        $without = $this->xpath($this->renderer->render('pages/settings/backups.php', $this->scalarPayload() + ['supportExportDir' => '']));
        self::assertSame(0, $this->queryCount($without, '//*[@id="set-aside" or @id="set-aside-files"]'));
        self::assertSame(0, $this->queryCount($without, '//a[@href="#set-aside"]'));
    }

    public function testBackupsKeepsProgressAndRefreshTargetsExpectedByItsJavascript(): void
    {
        $html = $this->renderer->render('pages/settings/backups.php', $this->scalarPayload() + [
            'supportExportDir' => '',
            'backupDirDefault' => 'C:\\data\\backups',
        ]);

        self::assertStringContainsString('id="backup-actions-status"', $html);
        self::assertStringContainsString('id="backup-list-table"', $html);
        self::assertStringContainsString('id="settings-import-status"', $html);
        $xpath = $this->xpath($html);
        $logs = $this->xpath($this->renderer->render('pages/settings/logs.php', $this->scalarPayload() + ['logDirConfigured' => true, 'logDir' => 'C:/data/logs', 'supportExportDir' => '']));
        self::assertSame(0, $this->queryCount($xpath, '//*[@id="support-export-btn"]'));
        self::assertSame(1, $this->queryCount($logs, '//*[@id="support-logs-export-status"]'));
        foreach (['backup-create-btn', 'backup-restore-latest-btn', 'support-export-btn', 'support-logs-export-btn'] as $buttonId) {
            self::assertSame(1, $this->queryCount(
                str_starts_with($buttonId, 'support') ? $logs : $xpath,
                '//button[@id="' . $buttonId . '" and not(@hx-vals) and @hx-swap="outerHTML"]',
            ));
        }
        foreach (['backup-create-btn', 'backup-restore-latest-btn'] as $buttonId) {
            self::assertSame(1, $this->queryCount(
                $xpath,
                '//button[@id="' . $buttonId . '" and @hx-confirm and @data-confirm-title and @data-confirm-ok]',
            ));
        }
        self::assertStringNotContainsString('id="database-action-status"', $html);
        self::assertStringNotContainsString('href="/settings/schedules#system-backup"', $html);
        self::assertStringContainsString('id="schedule-modal"', $html);
        self::assertStringContainsString('hx-post="/settings/schedules/backup-card-save"', $html);
        self::assertStringContainsString('hx-target="#backup-schedule-card"', $html);
        foreach (['schedule-interval-value', 'schedule-anchor-time', 'schedule-enabled'] as $controlId) {
            self::assertSame(1, $this->queryCount(
                $xpath,
                '//*[@id="schedule-form" and contains(@class, "modal-form-grid")]'
                . '//*[contains(@class, "modal-form-row")]'
                . '//*[contains(@class, "modal-form-control")]'
                . '//*[@id="' . $controlId . '"]',
            ));
        }
        self::assertStringContainsString('id="default-hint-db-backup-dir"', $html);
        // The support export is a row with its button in the value column, and its status
        // line sits under the description, where a sentence has room.
        self::assertSame(1, $this->queryCount(
            $logs,
            '//*[@id="support-export-btn"]/ancestor::div[contains(concat(" ", normalize-space(@class), " "), " settings-row-value ")]',
        ));
        self::assertSame(1, $this->queryCount(
            $logs,
            '//*[@id="support-export-status"]/ancestor::div[contains(concat(" ", normalize-space(@class), " "), " settings-row-key ")]',
        ));
        // Create backup and Restore latest sit in the history section's header, and the
        // history card is the flush one the table fills.
        self::assertSame(1, $this->queryCount(
            $xpath,
            '//section[@id="history"]//div[contains(@class, "settings-section-actions")]/button[@id="backup-create-btn"]',
        ));
        self::assertSame(1, $this->queryCount(
            $xpath,
            '//section[@id="history"]//div[contains(@class, "card--flush")]/*[@id="backup-list-table"]',
        ));
        self::assertSame(1, $this->queryCount(
            $xpath,
            '//section[@id="schedule"]/*[@id="backup-schedule-card" and contains(@class, "card--flush") and @hx-target="this"]',
        ));
    }

    public function testMovedHealthActionsKeepRealPageAnchors(): void
    {
        $tasks = $this->xpath($this->renderer->render('pages/settings/tasks.php', $this->scalarPayload() + [
            'automatic'      => [],
            'encoderConnectionNames' => ['Tdarr Main'],
        ]));
        self::assertSame(1, $this->queryCount(
            $tasks,
            '//span[contains(@class, "settings-row-desc")'
            . ' and contains(normalize-space(), "Tdarr Main has in progress")'
            . ' and contains(normalize-space(), "waiting in its queue")]',
        ));

        // `trash_dir` keeps its directory-validation wiring across the move to its own
        // page: the input is what carries the hx-post, so a section copied without it
        // would render identically and silently stop checking the path.
        $trash = $this->xpath($this->renderer->render('pages/settings/trash.php', $this->scalarPayload() + [
            'trashDir' => 'C:/data/trash',
        ]));
        self::assertSame(1, $this->queryCount(
            $trash,
            '//section[@id="trash-settings"]//*[@name="trash_dir" and @hx-post="/settings/validate-directory"]',
        ));
        self::assertSame(1, $this->queryCount($trash, '//*[@id="trash-dir-status"]'));

        $tools = $this->xpath($this->renderer->render('pages/settings/tools.php', $this->scalarPayload() + [
            'external_tools' => [],
        ]));
        self::assertSame(1, $this->queryCount($tools, '//section[@id="external-tools"]'));
        $tasksPage = $this->xpath($this->renderer->render('pages/settings/tasks.php', $this->scalarPayload() + [
            'automatic'      => [],
            'tempDirDefault' => 'C:\\data\\temp',
        ]));
        self::assertSame(1, $this->queryCount($tasksPage, '//section[@id="working-directory"]//*[@name="temp_dir" and @aria-describedby="default-hint-temp-dir"]'));
    }

    public function testFileNamingKeepsLayoutReferenceAndConnectionNames(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/file-naming.php', $this->scalarPayload() + [
            'sonarrConnectionName' => 'Living Room Sonarr',
            'radarrConnectionName' => 'Living Room Radarr',
        ]));

        self::assertSame(1, $this->queryCount($xpath, '//details[contains(@class, "settings-token-ref")]/summary[normalize-space()="Sonarr Token Reference"]'));
        self::assertSame(1, $this->queryCount($xpath, '//code[normalize-space()="{[Custom Formats]}"]'));
        self::assertSame(1, $this->queryCount(
            $xpath,
            '//*[@id="version-tag-prefix" and @pattern="[A-Za-z]{1,8}"]',
        ));
        self::assertSame(1, $this->queryCount($xpath, '//label[contains(@data-tooltip, "Standard Episode Format setting from") and contains(@data-tooltip, "Living Room Sonarr")]'));
        self::assertSame(1, $this->queryCount($xpath, '//label[contains(@data-tooltip, "Movie Folder Format setting from") and contains(@data-tooltip, "Living Room Radarr")]'));
        self::assertSame(1, $this->queryCount($xpath, '//*[@id="version-tag-preview-body"]/ancestor::section[@id="naming-formats"]'));
        // Each section shows its own change: a short sample right under Placement, and the
        // full preview inside Naming Formats, both listening to every field of both.
        self::assertSame(0, $this->queryCount($xpath, '//section[@id="preview"]'));
        self::assertSame(1, $this->queryCount(
            $xpath,
            '//*[@id="version-tag-placement"]/ancestor::div[contains(concat(" ", normalize-space(@class), " "), " settings-row ")][1]'
            . '/following-sibling::div[1]//*[@id="version-tag-sample-body" and contains(@hx-vals, "short")]',
        ));
        self::assertSame(2, $this->queryCount(
            $xpath,
            '//*[contains(concat(" ", normalize-space(@class), " "), " version-tag-sample ") and not(contains(@class, "callout"))'
            . ' and contains(@hx-trigger, "from:.js-version-tag-field") and @hx-include="#settings-file-naming-form"]',
        ));
        self::assertSame(1, $this->queryCount($xpath, '//*[@name="tasks.version_tag.servarr_format_count"]/ancestor::div[contains(concat(" ", normalize-space(@class), " "), " settings-row ")][@data-advanced]'));
    }

    public function testLibraryPathEditorKeepsEnhancementAndStatusHooks(): void
    {
        $html = $this->renderer->render('pages/settings/libraries.php', [
            'libraries'                 => [],
            'connections'               => [],
            'all_connections'           => [],
            'enabled_provider_services' => [],
        ]);

        foreach ([
            'id="path-form" class="modal-form-grid modal-form-grid--described"',
            'class="field modal-form-row"',
            'id="path-connection-id"',
            'id="path-connection-options"',
            'class="path-media-servers"',
            'id="path-title-depth-options"',
            'id="path-title-depth-help"',
            'id="path-title-depth-preview"',
            'class="path-inotify-detail"',
            'id="library-modal-spinner"',
            'id="path-modal-spinner"',
        ] as $contract) {
            self::assertStringContainsString($contract, $html);
        }
    }

    /**
     * The Add Library dialog's two rows carry no description, so it uses the compact form, whose
     * label column is as narrow as its labels and leaves the fields the rest of the dialog's width.
     * The described form's wide label column left an empty band beside the fields.
     */
    /** Default View carries a description, so the Add Library dialog uses the described form. */
    public function testAddLibraryUsesTheDescribedFormBecauseDefaultViewCarriesADescription(): void
    {
        $html = $this->renderer->render('pages/settings/libraries.php', [
            'libraries'                 => [],
            'connections'               => [],
            'all_connections'           => [],
            'enabled_provider_services' => [],
        ]);
        $xpath = $this->xpath($html);

        self::assertSame(1, $this->queryCount($xpath, '//form[@id="library-form" and contains(concat(" ", normalize-space(@class), " "), " modal-form-grid ")]'));
        self::assertSame(1, $this->queryCount($xpath, '//form[@id="library-form" and contains(@class, "modal-form-grid--described")]'));
        self::assertSame(1, $this->queryCount($xpath, '//form[@id="library-form"]//*[contains(concat(" ", normalize-space(@class), " "), " modal-form-desc ")]'));
    }

    public function testMovedScalarPagesUseTheEstablishedRowLayoutAndOnePageShell(): void
    {
        $pages = [
            'general'     => [],
            'scanning'    => [],
            'tasks'       => ['automatic' => []],
            'file-naming' => [],
            'database'    => ['automatic' => [], 'config' => null],
            'backups'     => ['supportExportDir' => ''],
            'events'      => $this->emptyEventsState(),
            'trash'       => ['trashDir' => 'C:/data/trash'],
        ];

        foreach ($pages as $page => $extra) {
            $html = $this->renderer->render(
                'pages/settings/' . $page . '.php',
                $this->scalarPayload() + $extra,
            );
            $xpath = $this->xpath($html);

            self::assertSame(1, $this->queryCount($xpath, '//div[contains(concat(" ", normalize-space(@class), " "), " settings-page ")]'), $page);
            self::assertSame(0, $this->queryCount($xpath, '//*[contains(@class, "settings-row-label") or contains(@class, "settings-row-control")]'), $page);
            self::assertGreaterThan(0, $this->queryCount($xpath, '//*[contains(concat(" ", normalize-space(@class), " "), " settings-row-key ")]'), $page);
            self::assertGreaterThan(0, $this->queryCount($xpath, '//*[contains(concat(" ", normalize-space(@class), " "), " settings-row-value ")]'), $page);
        }
    }

    public function testReorganizedPagesFollowTheApprovedSectionOrder(): void
    {
        $cases = [
            'scanning'    => [
                [],
                ['Indexing Scope', 'MediaInfo and Matching', 'Extension Groups', 'New Library Paths', 'NFO Files', 'New Subtitles', 'Filesystem Watcher', 'Media Server Rescans', 'Safety', 'Performance'],
            ],
            'tasks'       => [
                ['automatic' => []],
                ['Default Run Options', 'File Use Checks', 'Working Folder', 'Health Alerts', 'Scheduler', 'Workers', 'Task History'],
            ],
            'trash'       => [
                ['trashDir' => 'C:/data/trash'],
                ['Trash Settings', 'Trashed Files'],
            ],
            'file-naming' => [
                [],
                ['Long Name Handling', 'Version Tag', 'Naming Formats', 'Custom Formats'],
            ],
            'database'    => [
                ['automatic' => [], 'config' => null],
                ['Storage', 'Performance', 'Maintenance'],
            ],
            'backups'     => [
                ['supportExportDir' => ''],
                ['Backup Settings', 'Schedule', 'Backup History', 'Library Lists', 'Watch History', 'Settings Transfer'],
            ],
            'events'      => [
                $this->emptyEventsState(),
                ['Event History', 'Retention'],
            ],
        ];

        foreach ($cases as $page => [$extra, $expected]) {
            $html = $this->renderer->render(
                'pages/settings/' . $page . '.php',
                $this->scalarPayload() + $extra,
            );
            self::assertSame($expected, $this->headingTexts($this->xpath($html)), $page);
        }
    }

    public function testFileNamingKeepsTheLayoutsAndTheFormatsInTheirOwnSections(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/file-naming.php', $this->scalarPayload()));

        self::assertSame(1, $this->queryCount($xpath, '//section[@id="naming-formats"]//*[@name="library.sonarr_episode_filename_layout"]'));
        self::assertSame(1, $this->queryCount($xpath, '//section[@id="naming-formats"]//*[@name="library.radarr_movie_filename_layout"]'));
        self::assertSame(1, $this->queryCount($xpath, '//section[@id="custom-formats"]//*[@name="tasks.version_tag.servarr_format_count"]/ancestor::*[contains(concat(" ", @class, " "), " settings-row ")][@data-advanced]'));
    }

    /** Each scope is one section of three rows: the Only list, the excluded extensions and the excluded patterns. */
    public function testScanningKeepsEachScopeAsOneSection(): void
    {
        $xpath = $this->xpath($this->renderer->render('pages/settings/scanning.php', $this->scalarPayload()));

        self::assertSame(1, $this->queryCount($xpath, '//section[@id="indexing"][.//*[@id="index-only-extensions" and @data-token-field] and .//*[@id="exclude-ignore-extensions" and @data-token-field] and .//*[@name="library.exclude.ignore_patterns"]]'));
        self::assertSame(1, $this->queryCount($xpath, '//section[@id="enrichment"][.//*[@id="enrich-only-extensions" and @data-token-field] and .//*[@id="exclude-no-enrich-extensions" and @data-token-field] and .//*[@name="library.exclude.no_enrich_patterns"]]'));
        self::assertSame(1, $this->queryCount(
            $xpath,
            '//section[@id="indexing"]//div[contains(concat(" ", normalize-space(@class), " "), " settings-row--align-start ")]//*[@id="index-only-extensions" and @data-token-field]',
        ));
        self::assertSame(1, $this->queryCount(
            $xpath,
            '//section[@id="enrichment"]//*[@id="enrich-only-extensions" and @data-token-field and @data-suggested-value="@audio, @video, @disc"]',
        ));
        self::assertSame(1, $this->queryCount(
            $xpath,
            '//section[@id="enrichment"]//button[@data-apply-suggestions and normalize-space()="Use Default"]',
        ));
    }

    public function testMovedControlsKeepTheirEstablishedLabelsAndExplanations(): void
    {
        $general = $this->renderer->render('pages/settings/general.php', $this->scalarPayload() + [
            'automaticTimezone' => 'America/Los_Angeles',
        ]);
        self::assertStringContainsString('&quot;name&quot;:&quot;general.theme&quot;', $general);
        self::assertStringContainsString('&quot;name&quot;:&quot;general.date_format&quot;', $general);
        self::assertStringContainsString('&quot;name&quot;:&quot;general.timezone&quot;', $general);
        self::assertStringContainsString('This server: America/Los_Angeles', $general);
        self::assertStringContainsString('Idle Memory Release', $general);

        $tasks = $this->renderer->render('pages/settings/tasks.php', $this->scalarPayload() + [
            'automatic'      => [],
            'encoderConnectionNames' => ['Tdarr'],
        ]);
        foreach ([
            'Skip Files in Use',
            'Check Modification Time',
            'Check Copy Completeness',
            'Check Encoder Output',
            'Encoder Prepended Character',
            'Encoder Queue Check',
            'Delay Between Files',
            'Time Limit Per File', 'Time Limit Per Run',
            'Alert on Failure',
            'Staged Files Size',
            'MediaInfo History',
            'Prune Old Task Results',
            'Task Result Retention',
            'Skipped and Unchanged Task Results',
        ] as $copy) {
            self::assertStringContainsString($copy, $tasks);
        }
        self::assertStringContainsString('&quot;name&quot;:&quot;task_log_level&quot;', $tasks);

        // The trash knobs left this page for the one that lists what is in the trash.
        // Asserted as an absence too, so a half-finished move that leaves the controls
        // behind is caught here rather than by two pages fighting over one save route. The
        // key is asserted rather than the label.
        self::assertStringNotContainsString('name="tasks.trash.size_warning_gb"', $tasks);
        self::assertStringNotContainsString('Trash Retention', $tasks);

        $trash = $this->renderer->render('pages/settings/trash.php', $this->scalarPayload() + [
            'trashDir' => 'C:/data/trash',
        ]);
        foreach ([
            'Trash Folder',
            'Trash Retention',
            'Warn Above Size',
            'Measure Now',
        ] as $copy) {
            self::assertStringContainsString($copy, $trash);
        }

        $events = $this->renderer->render(
            'pages/settings/events.php',
            $this->scalarPayload() + $this->emptyEventsState(),
        );
        self::assertStringContainsString('Event History Retention', $events);
        self::assertStringNotContainsString('Use 0 to retain events indefinitely', $events);

        $logs = $this->renderer->render('pages/settings/logs.php', $this->scalarPayload() + [
            'logDirConfigured' => true,
            'logDir'           => 'C:/data/logs',
        ]);
        self::assertStringContainsString('&quot;name&quot;:&quot;minimum_log_level&quot;', $logs);
        self::assertStringContainsString('Max Log File Size', $logs);
        self::assertStringContainsString('Log Retention', $logs);
        // The log directory is the shell's read-only field: a locked input with no name,
        // so it can be copied and never posts.
        self::assertSame(1, $this->queryCount(
            $this->xpath($logs),
            '//div[contains(@class,"settings-readonly")]/input[@readonly and @aria-label="Log folder" and not(@name)]',
        ));
    }

    public function testStatusFollowsTheDiagnosticReadingOrder(): void
    {
        $health = '<section class="settings-section" id="health"><header class="settings-section-head">'
            . '<div class="settings-section-text"><h2>Health</h2></div></header></section>';
        $html = $this->renderer->render('pages/settings/status.php', [
            'healthSectionHtml'   => $health,
            'appVersion'          => 'v1.2.3',
            'appChannel'          => 'stable',
            'dbSchemaVersion'     => 10,
            'configSchemaVersion' => 3,
            'phpVersion'          => '8.5.0',
            'phpSapi'             => 'cli-server',
            'sqliteVersion'       => '3.49.0',
            'os'                  => 'Windows 11',
            'dbPath'              => 'C:/data/library.db',
            'dbSizeLabel'         => '1 MB',
            'backupDir'           => 'C:/data/backups',
        ]);

        self::assertSame(
            ['Health', 'Storage', 'Version', 'Runtime', 'Updates'],
            $this->headingTexts($this->xpath($html)),
        );
    }

    /** @return array<string, mixed> */
    private function emptyEventsState(): array
    {
        return [
            'rows'       => [],
            'total'      => 0,
            'page'       => 1,
            'perPage'    => 50,
            'totalPages' => 1,
            'minLevel'   => 'info',
            'domain'     => '',
            'search'     => '',
            'filtered'   => false,
        ];
    }

    /** @return array<string, mixed> */
    private function scalarPayload(): array
    {
        return [
            'values'               => [],
            'defaults'             => SettingsRegistry::definitions(),
            'showAdvancedSettings' => false,
            'restoreReportHtml'    => '',
        ];
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function queryCount(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }

    /** @return list<string> */
    private function headingTexts(DOMXPath $xpath): array
    {
        // A section title on the old layout is the `h2.settings-section-heading`, and on
        // the shell the `h2` of `.settings-section-text`, whose tag span is not the title.
        $nodes = $xpath->query(
            '//h2[contains(concat(" ", normalize-space(@class), " "), " settings-section-heading ")]'
            . ' | //*[contains(concat(" ", normalize-space(@class), " "), " settings-section-text ")]/h2',
        );
        self::assertNotFalse($nodes);

        $headings = [];
        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $text = '';
            foreach ($node->childNodes as $child) {
                if (!$child instanceof DOMElement) {
                    $text .= $child->textContent;
                }
            }
            $headings[] = trim((string) preg_replace('/\s+/', ' ', $text));
        }

        return $headings;
    }
}
