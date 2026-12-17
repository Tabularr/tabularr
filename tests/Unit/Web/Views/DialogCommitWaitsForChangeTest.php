<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A Save or Apply that commits an edit stays disabled until the edit holds a change, as
 * STYLE_GUIDELINES "Dialog actions" states.
 *
 * Every view holding a primary button labeled Save or Apply is listed here, either with the
 * line that gates its commit or with the reason it needs no gate. A new one fails the build
 * until it is listed, and a listed gate that disappears fails it too.
 */
final class DialogCommitWaitsForChangeTest extends TestCase
{
    private const string VIEWS_ROOT = 'src/Web/Views';

    private const string SETTINGS_PAGE_GATE = 'saveBtn.disabled = fieldsMatchBaseline(form, baseline);';

    /**
     * Each gated view, the file that gates it, and a line that file holds.
     *
     * @var array<string, array{string, string}>
     */
    private const array GATED = [
        'src/Web/Views/pages/settings/backups.php' => ['web/assets/js/app/settings-defaults.js', self::SETTINGS_PAGE_GATE],
        'src/Web/Views/pages/settings/database.php' => ['web/assets/js/app/settings-defaults.js', self::SETTINGS_PAGE_GATE],
        'src/Web/Views/pages/settings/events.php' => ['web/assets/js/app/settings-defaults.js', self::SETTINGS_PAGE_GATE],
        'src/Web/Views/pages/settings/file-naming.php' => ['web/assets/js/app/settings-defaults.js', self::SETTINGS_PAGE_GATE],
        'src/Web/Views/pages/settings/general.php' => ['web/assets/js/app/settings-defaults.js', self::SETTINGS_PAGE_GATE],
        'src/Web/Views/pages/settings/logs.php' => ['web/assets/js/app/settings-defaults.js', self::SETTINGS_PAGE_GATE],
        'src/Web/Views/pages/settings/media-table.php' => ['web/assets/js/app/settings-defaults.js', self::SETTINGS_PAGE_GATE],
        'src/Web/Views/pages/settings/metadata.php' => ['web/assets/js/app/settings-defaults.js', self::SETTINGS_PAGE_GATE],
        'src/Web/Views/pages/settings/scanning.php' => ['web/assets/js/app/settings-defaults.js', self::SETTINGS_PAGE_GATE],
        'src/Web/Views/pages/settings/security.php' => ['web/assets/js/app/settings-defaults.js', self::SETTINGS_PAGE_GATE],
        'src/Web/Views/pages/settings/tasks.php' => ['web/assets/js/app/settings-defaults.js', self::SETTINGS_PAGE_GATE],
        'src/Web/Views/pages/settings/tools.php' => ['web/assets/js/app/settings-defaults.js', self::SETTINGS_PAGE_GATE],
        'src/Web/Views/pages/settings/subtitles.php' => ['web/assets/js/app/settings-defaults.js', self::SETTINGS_PAGE_GATE],
        'src/Web/Views/pages/settings/trash.php' => ['web/assets/js/app/settings-defaults.js', self::SETTINGS_PAGE_GATE],
        'src/Web/Views/pages/settings/desktop.php' => ['web/assets/js/app/desktop-settings.js', 'saveButton.disabled = !hasUnsavedEdits();'],
        'src/Web/Views/partials/opening-rule-modal.php' => ['web/assets/js/app/opening-rule-dialog.js', '() => !dialog.saving && missingPart() === "" && (dialog.draft.id === "" || isChanged())'],
        'src/Web/Views/partials/settings/keyboard/capture-popover.php' => ['web/assets/js/app/settings-keyboard.js', 'save.disabled = chord === "";'],
        'src/Web/Views/partials/settings/media-table/section-path-translation.php' => ['web/assets/js/app/settings-path-translation.js', 'saveBtn.disabled = serialize(block) === baseline;'],
        'src/Web/Views/partials/ctx-dialog-edit-tracks.php' => ['web/assets/js/app/track-editor.js', 'button.disabled = blocked || dirty || changed.streams === 0;'],
        'src/Web/Views/partials/ctx-dialog-metadata-choices.php' => ['src/Web/Views/partials/ctx-dialog-metadata-choices.php', 'data-commit-when-changed>'],
        'src/Web/Views/partials/ctx-dialog-release-info.php' => ['web/assets/js/app/release-info.js', "submit.disabled = !retry && form.querySelector('input[name=\"changed[]\"]:not(:disabled), input[name=\"reset[]\"]:checked') === null;"],
        'src/Web/Views/partials/media-table/column-builder-modal.php' => ['web/assets/js/app/builder-actions.js', 'return creating || Boolean(hasUnsavedEdit());'],
        'src/Web/Views/partials/media-table/filter-builder-modal.php' => ['web/assets/js/app/builder-actions.js', 'return creating || Boolean(hasUnsavedEdit());'],
        'src/Web/Views/partials/media-table/style-builder-modal.php' => ['web/assets/js/app/builder-actions.js', 'return creating || Boolean(hasUnsavedEdit());'],
        'src/Web/Views/partials/track-preset-builder/builder.php' => ['web/assets/js/app/track-preset-builder.js', 'gateCommit(root, () => saves, () => builderHasSomethingToSave(root));'],
        'src/Web/Views/partials/settings/connections/connection-modal.php' => ['web/assets/js/app/settings-connections.js', 'gateFormCommit(/** @type {HTMLFormElement|null} */ (document.getElementById("connection-form")), isEdit);'],
        'src/Web/Views/partials/settings/connections/path-mapping-modal.php' => ['web/assets/js/app/settings-connections.js', 'return completeMappingsKey(collectPathMappingRows())'],
        'src/Web/Views/partials/settings/libraries/library-modal.php' => ['web/assets/js/app/settings-libraries.js', 'gateFormCommit(/** @type {HTMLFormElement|null} */ (document.getElementById("library-form")), isEdit);'],
        'src/Web/Views/partials/settings/libraries/path-modal.php' => ['web/assets/js/app/settings-libraries.js', 'gateFormCommit(/** @type {HTMLFormElement|null} */ (document.getElementById("path-form")), isEdit);'],
        'src/Web/Views/partials/settings/notifications/target-modal.php' => ['web/assets/js/app/notification-target-dialog.js', '}, () => dialog.id < 1 || snapshot() !== dialog.baseline);'],
        'src/Web/Views/partials/settings/schedules/schedule-modal.php' => ['web/assets/js/app/settings-schedules.js', 'gateFormCommit(/** @type {HTMLFormElement|null} */ (document.getElementById("schedule-form")), isEdit);'],
        'src/Web/Views/partials/settings/tags/modals.php' => ['web/assets/js/app/settings-title-tags-definitions.js', 'gateFormCommit(modal?.querySelector("form") || null, editing);'],
        'src/Web/Views/partials/settings/tags/appearance-dialog.php' => ['src/Web/Views/partials/settings/tags/appearance-dialog.php', "<?= \$holdCommit ? ' data-commit-when-changed' : '' ?>"],
        'src/Web/Views/partials/settings/tags/group-editor.php' => ['src/Web/Views/partials/settings/tags/group-editor.php', "<?= \$holdCommit ? ' data-commit-when-changed' : '' ?>"],
        'src/Web/Views/partials/settings/tags/sync-dialog.php' => ['src/Web/Views/partials/settings/tags/sync-dialog.php', "<?= \$holdCommit ? ' data-commit-when-changed' : '' ?>"],
        'src/Web/Views/partials/settings/tags/tag-editor.php' => ['src/Web/Views/partials/settings/tags/tag-editor.php', "<?= \$holdCommit ? ' data-commit-when-changed' : '' ?>"],
        'src/Web/Views/partials/tags/title-strip.php' => ['src/Web/Views/partials/tags/title-strip.php', 'data-commit-when-changed>'],
        'src/Web/Views/partials/title-edit-dialog.php' => ['src/Web/Views/partials/title-edit-dialog.php', 'data-commit-when-changed>'],
        'src/Web/Views/partials/setup/foot.php' => ['web/assets/js/app/setup.js', 'save.disabled = !unsaved && !save.hasAttribute("data-setup-unset");'],
        'src/Web/Views/partials/path-list-favorite-form.php' => ['web/assets/js/app/path-lists.js', 'gateCommit(form, () => (save ? [save] : []), () => !editing || fieldSnapshot(form) !== baseline);'],
    ];

    /**
     * Views whose Save commits no edit of a stored record, with the reason.
     *
     * @var array<string, string>
     */
    private const array UNGATED = [
        'src/Web/Views/partials/settings/backups/watch-history-save-button.php' => 'The button opens the Save Watch History dialog.',
        'src/Web/Views/partials/settings/backups/watch-history-save-dialog.php' => 'The dialog starts a run, which saves what the server holds whether or not an option changed.',
        'src/Web/Views/partials/tags/tag-modal.php' => 'The dialog only creates a tag, and an empty form reports the missing label on Save.',
        'src/Web/Views/partials/settings/triggers/wizard-modal.php' => 'Save trigger is the step that stores the trigger and leads to its setup, so it runs whether or not a field changed, and an empty name or task is refused before it.',
    ];

    /**
     * `modals.php` holds the workspace, rule and policy dialogs, and each opener says whether
     * it edits a stored record.
     */
    private const array SHARED_TAG_DIALOG_GATES = [
        'web/assets/js/app/settings-title-tags-definitions.js' => [
            'splitIds(data.ttagRuleTagIds).map(Number), row !== null);',
            'splitIds(data.ttagPolicyTagIds).map(Number), row !== null);',
        ],
        'web/assets/js/app/settings-title-tags-tag-menu.js' => [
            'gateFormCommit(modal?.querySelector("form") || null, Boolean(data.ttagWorkspaceId));',
        ],
    ];

    public function testEveryViewWithASaveIsListed(): void
    {
        $unlisted = array_values(array_filter(
            self::viewsWithACommit(),
            static fn(string $path): bool => !isset(self::GATED[$path]) && !isset(self::UNGATED[$path]),
        ));

        self::assertSame(
            [],
            $unlisted,
            "These views hold a Save or Apply that this test does not know. Gate the commit until the\n"
            . "dialog holds a change and list the gate in GATED, or say in UNGATED why it needs none.\n"
            . implode("\n", $unlisted),
        );
    }

    public function testEveryListedViewStillHoldsACommit(): void
    {
        $found = self::viewsWithACommit();
        $stale = array_values(array_diff(array_merge(array_keys(self::GATED), array_keys(self::UNGATED)), $found));

        self::assertSame([], $stale, "These views no longer hold a Save or Apply. Remove them.\n" . implode("\n", $stale));
    }

    public function testEveryGateIsStillInPlace(): void
    {
        $missing = [];
        foreach (self::GATED as $view => [$file, $line]) {
            if (!str_contains(self::read($file), $line)) {
                $missing[] = $view . ': ' . $file . ' no longer holds ' . $line;
            }
        }
        foreach (self::SHARED_TAG_DIALOG_GATES as $file => $lines) {
            foreach ($lines as $line) {
                if (!str_contains(self::read($file), $line)) {
                    $missing[] = $file . ' no longer holds ' . $line;
                }
            }
        }

        self::assertSame([], $missing, "These commits lost their gate.\n" . implode("\n", $missing));
    }

    /** The scan reaches the dialogs, so a clean result is never a vacuous pass. */
    public function testTheScanSeesTheCommits(): void
    {
        self::assertGreaterThan(25, count(self::viewsWithACommit()));
    }

    /**
     * Every view holding a `btn--primary` button whose markup says Save or Apply.
     *
     * @return list<string>
     */
    private static function viewsWithACommit(): array
    {
        $views = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::VIEWS_ROOT));
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            $matched = preg_match_all('/<button\b.*?<\/button>/s', self::read($path), $buttons);
            if ($matched === false) {
                continue;
            }
            foreach ($buttons[0] as $button) {
                if (str_contains($button, 'btn--primary') && preg_match('/\b(Save|Apply)\b/', $button) === 1) {
                    $views[] = $path;
                    break;
                }
            }
        }
        sort($views);

        return $views;
    }

    private static function read(string $path): string
    {
        $source = file_get_contents($path);
        self::assertIsString($source, $path . ' cannot be read');

        return $source;
    }
}
