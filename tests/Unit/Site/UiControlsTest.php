<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Content\UiControls;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Reads which names the app draws as a button and which as a menu item, from source text. */
final class UiControlsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAButtonIsAnElementWithTheBtnClassOrAConfirmsButton(): void
    {
        $source = <<<'PHP'
            <button type="button" class="btn btn--sm" data-id="<?= $id ?>"><?= Icon::Add->html() ?> Add Library</button>
            <a class="btn btn--ghost" href="/x">Open Viewer</a>
            <button type="button" class="btn" aria-pressed="false">Skipped</button>
            <button type="button" class="tabs__tab" role="tab">Files</button>
            <button type="button" class="combobox-toggle">Columns</button>
            <button class="btn"><?= $busy ? 'Saving' : 'Save' ?></button>
            <button data-confirm-ok="Restore" class="btn">Restore</button>
            <span data-confirm-ok="<?= $desktop ? 'Quit' : 'Shut down' ?>"></span>
            $html = '<button type="button" class="btn">' . '<i class="' . Icon::AddItem->classes() . '"></i> New Token</button>';
            PHP;
        $script = 'confirm({okLabel: cut ? "Move Here" : "Copy Here", altOk: {label: "Keep Both", variant: "secondary"}});';

        self::assertSame(
            ['Add Library', 'Open Viewer', 'Saving', 'Save', 'Restore', 'New Token', 'Restore', 'Quit', 'Shut down'],
            UiControls::buttonTexts($source),
        );
        self::assertSame(['Move Here', 'Copy Here', 'Keep Both'], UiControls::buttonTexts($script));
    }

    public function testAMenuItemIsAContextMenuItemAnActionMenuEntryOrAFooterButton(): void
    {
        $script = <<<'JS'
            html += ctxItem("move", `${iconHtml("move-to")} Move to Folder…`, d(true));
            createComboBox({options: [{value: "rescan", label: "Rescan All", icon: iconClasses("rescan")}], checkmark: false});
            createComboBox({footerButton: {label: "Edit Filter Presets", icon: "x"}});
            JS;
        $view = <<<'PHP'
            $options = [['value' => 'path-mappings', 'label' => 'Manage Path Mappings', 'icon' => 'fa-solid fa-x']];
            $select = [['value' => 'auto', 'label' => 'Automatic']];
            $actions = ['checkmark' => false, 'options' => $options];
            PHP;

        self::assertSame(['Move to Folder', 'Rescan All', 'Edit Filter Presets'], UiControls::menuTexts($script));
        self::assertSame(['Manage Path Mappings'], UiControls::menuTexts($view));
        self::assertSame([], UiControls::menuTexts("\$options = [['value' => 'a', 'label' => 'Video', 'icon' => 'fa-film']];"));

        $rowMenu = <<<'PHP'
            $rowActions = ['icon' => Icon::MoreActions->classes(), 'options' => [['value' => 'activity', 'label' => 'Activity', 'icon' => Icon::History->classes()]]];
            'get-latest' => $submenu($value, 'Get Latest Data', Icon::GetLatestData->classes(), $latestDataActions),
            PHP;
        self::assertSame(['Activity', 'Get Latest Data'], UiControls::menuTexts($rowMenu), 'A row menu and a submenu are menus.');
    }

    public function testANameTheAppAlsoShowsAsALabelAColumnAnOptionOrATabIsOther(): void
    {
        $source = <<<'PHP'
            <label for="x">Language</label><th class="c">Title</th><h3>Run</h3>
            <button class="segmented-control__item" aria-pressed="true">After</button>
            $select = [['value' => 'auto', 'label' => 'Automatic']];
            $tabs['tracks'] = 'Tracks';
            PHP;

        self::assertSame(['Language', 'Title', 'Run', 'After', 'Automatic', 'Tracks'], UiControls::otherTexts($source));
    }

    /**
     * A button that shows an icon alone is named by its label, its title, or its tooltip and keeps
     * its icon, from a Font Awesome class or an `Icon` case. A toggle is no button, and a label
     * built in code names nothing.
     */
    public function testAnIconButtonIsNamedByItsLabelAndKeepsItsIcon(): void
    {
        $source = <<<'PHP'
            <button class="btn btn--icon" type="button" title="<?= $no ? 'Read only' : 'Retry failed files' ?>" aria-label="Retry failed files">
                <i class="fa-solid fa-rotate-right"></i>
            </button>
            <button class="btn btn--icon" type="button" title="Open the log"><?= Icon::Log->html() ?></button>
            <button class="btn btn--icon" type="button" aria-label="<?= $label ?>" data-tooltip="Sync now"><i class="fa-solid fa-rotate"></i></button>
            <button class="btn btn--icon" type="button" aria-pressed="true" title="Mark Reviewed"><?= Icon::Reviewed->html() ?></button>
            $html = '<button class="btn btn--icon" aria-label="' . ViewEscape::escape($label) . '"><i class="fa-solid fa-chevron-right"></i></button>';
            PHP;

        self::assertSame(
            ['Retry failed files' => 'fa-rotate-right', 'Open the log' => 'fa-file-lines', 'Sync now' => 'fa-rotate'],
            UiControls::iconButtons($source, ['Log' => 'fa-file-lines', 'Reviewed' => 'fa-circle-check']),
        );
        self::assertSame([], UiControls::buttonTexts($source), 'An icon alone is no text.');
    }

    /** A button whose spans a script shows one at a time gives each span's text. */
    public function testAButtonOfAlternativeSpansGivesEachText(): void
    {
        $source = <<<'PHP'
            <button type="button" class="btn btn--primary"><?= Icon::RunTask->html() ?><span class="when-live">Run &amp; Monitor</span><span
                    class="when-dry">Dry Run &amp; Monitor</span></button>
            PHP;

        self::assertSame(['Run & Monitor', 'Dry Run & Monitor'], UiControls::buttonTexts($source));
    }

    /**
     * A heading or a tab names a place, so it is never a button. A select's option, a label
     * and a column veto a single word only, because a guide that names Title may mean the
     * column, while one that names Mark Reviewed means the button.
     */
    public function testOnlyASingleWordOrAPlaceIsTakenFromTheButtons(): void
    {
        $root = $this->createTemporaryDirectory('ui-controls');
        mkdir($root . '/src/Web', 0o777, true);
        file_put_contents($root . '/src/Web/a.php', <<<'PHP'
            <button class="btn">Mark Reviewed</button><button class="btn">Title</button><button class="btn">Matcher Calibration</button>
            <h2>Matcher Calibration</h2><th>Title</th>
            $select = [['value' => 'review', 'label' => 'Mark Reviewed']];
            <button class="btn btn--icon" title="Close"><i class="fa-solid fa-xmark"></i></button><button class="btn">Close</button>
            PHP);

        $controls = UiControls::fromRepository($root, []);

        self::assertSame(['Close', 'Mark Reviewed'], $controls->buttons);
        self::assertSame([], $controls->iconButtons, 'A name the app also writes as text draws no icon.');
        self::assertSame(['Matcher Calibration', 'Title'], $controls->eitherButtons);
    }

    /** A connection's sign-in names its button in buttonLabel(), and an entry with an icon in a row's menu is a menu item. */
    public function testASignInButtonLabelIsAButtonAndAMenuEntryWithALiteralLabelIsAMenuItem(): void
    {
        $root = $this->createTemporaryDirectory('ui-controls');
        mkdir($root . '/src/Web', 0o777, true);
        mkdir($root . '/src/Connections/Plex', 0o777, true);
        file_put_contents($root . '/src/Connections/Plex/SignIn.php', <<<'PHP'
            <?php
            final class SignIn
            {
                public function buttonLabel(): string
                {
                    return 'Sign In with Plex';
                }
            }
            PHP);
        file_put_contents($root . '/src/Web/menu.php', <<<'PHP'
            <?php
            $deleteOptions = ['library' => ['value' => 'delete', 'label' => 'Delete Library', 'icon' => Icon::DeleteItem->classes()]];
            $menu = ['icon' => Icon::MoreActions->classes(), 'checkmark' => false];
            PHP);

        $controls = UiControls::fromRepository($root, []);

        self::assertSame(['Sign In with Plex'], $controls->buttons);
        self::assertSame(['Delete Library'], $controls->menuItems);
    }

    /** A group row's button is a button, and a sort button is the name of its column. */
    public function testAButtonInsideAHeadingIsNotItsName(): void
    {
        $source = <<<'PHP'
            <th scope="rowgroup"><div><button type="button" class="library-open"><span>Movies</span></button>
                <button class="btn btn--sm add-path-btn" type="button"><i class="<?= Icon::AddItem->classes() ?>"></i> Add Path</button></div></th>
            <th><button type="button" class="data-table__sort">Trashed</button></th>
            PHP;

        self::assertSame(['Movies', 'Trashed'], UiControls::otherTexts($source));
        self::assertSame(['Add Path'], UiControls::buttonTexts($source));
    }

    /** A summary with the btn class opens a menu and is a button, and one that only wraps a button never hides it. */
    public function testASummaryWithTheBtnClassIsAButtonAndAPlainOneHidesNoButton(): void
    {
        $source = <<<'JS'
            `<details><summary class="btn btn--sm task-picker-add-filter-btn"><i class="${iconClasses("add-item")}"></i>Add Filter</summary><div class="menu"></div></details>`
            <details><summary class="history-event-head"><span>Scan</span><button class="btn btn--xs" type="button">View Log</button></summary></details>
            <div class="sf-btn-label">Outputs</div>
            JS;

        self::assertSame(['View Log', 'Add Filter'], UiControls::buttonTexts($source));
        self::assertSame([], UiControls::otherTexts('<summary class="btn">Add Filter</summary>'));
    }

    /**
     * A setting's label stays a button when the app draws it on the button that names the setting,
     * such as Empty Trash. A name the rule leaves plain while the app draws it on a button or a
     * toggle is shared, which a page's buttons header can claim.
     */
    public function testASettingsOwnButtonStaysAButtonAndAVetoedButtonIsShared(): void
    {
        $root = $this->createTemporaryDirectory('ui-controls');
        mkdir($root . '/src/Web', 0o777, true);
        file_put_contents($root . '/src/Web/a.php', <<<'PHP'
            <button type="button" id="trash-empty" class="btn btn--sm" data-setting-key="trash.empty">Empty Trash</button>
            <button class="btn">Hide</button><select><option>Hide</option></select>
            <button class="btn btn--sm" aria-pressed="false">Details</button><th>Details</th>
            <button class="btn">Retention Days</button>
            PHP);

        $controls = UiControls::fromRepository($root, ['Empty Trash', 'Retention Days']);

        self::assertSame(['Empty Trash'], $controls->buttons);
        self::assertSame(['Details', 'Hide', 'Retention Days'], $controls->eitherButtons);
    }

    /**
     * A page's name is shared when a button carries it too, such as Metadata Matches, which is
     * the page and the button that opens a title's dialog, so a guide may name the page plain.
     */
    public function testAPageNameAButtonCarriesIsShared(): void
    {
        $root = $this->createTemporaryDirectory('ui-controls');
        mkdir($root . '/src/Web', 0o777, true);
        file_put_contents($root . '/src/Web/a.php', <<<'PHP'
            <button class="btn btn--link">Metadata Matches</button>
            <button class="btn">Search Match</button>
            PHP);

        $controls = UiControls::fromRepository($root, [], pages: ['Metadata Matches', 'Media']);

        self::assertSame(['Search Match'], $controls->buttons);
        self::assertSame(['Metadata Matches'], $controls->eitherButtons);
    }

    /**
     * Every element of the app that carries the btn class is one the reader reads, so the next
     * kind of element drawn as a button, as the summary of Add Filter was, fails here rather than
     * drawing its name plain in the manual.
     */
    public function testEveryElementWithTheBtnClassIsOneTheReaderReads(): void
    {
        $repository = dirname(__DIR__, 3);
        $unread = [];
        foreach (['src/Web' => 'php', 'web/assets/js/app' => 'js'] as $dir => $extension) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($repository . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== $extension) {
                    continue;
                }
                $source = str_replace('\\"', '"', (string) file_get_contents($file->getPathname()));
                if (preg_match_all('/<([a-z][a-z0-9]*)\b([^<>]*)>/', $source, $tags, PREG_SET_ORDER) === 0) {
                    continue;
                }
                foreach ($tags as [$whole, $tag, $attributes]) {
                    if (UiControls::hasButtonClass($attributes) && preg_match('/^(?:' . UiControls::BUTTON_TAGS . ')$/', $tag) !== 1) {
                        $unread[] = $dir . '/' . $file->getFilename() . ': ' . $whole;
                    }
                }
            }
        }

        self::assertSame([], $unread, 'UiControls reads a button from ' . UiControls::BUTTON_TAGS . ' alone. Draw these as one of those, or teach it the element.');
    }

    /**
     * A button whose text the code fills in gives its fixed words with a slot where the value goes,
     * and one text for each branch of an `if`, so Install Update's button reads `Update to {}`. A
     * value in an attribute, even one that holds `->` or `=>`, stays out of the name, and an icon
     * the code adds leaves no slot.
     */
    public function testAButtonTheCodeFillsInGivesItsFixedWordsAndASlot(): void
    {
        $source = <<<'PHP'
            <button type="button" class="btn">
                <?php if ($throughTray): ?>
                    Download <?= ViewEscape::escape($latestVersion) ?>
                <?php else: ?>
                    Update to <?= ViewEscape::escape($latestVersion) ?>
                <?php endif; ?>
            </button>
            $html = '<a class="btn" href="' . $view->url() . '" aria-label="' . ViewEscape::escape($view->label()) . '">Open ' . ViewEscape::escape($view['label']) . '</a>';
            $row = '<button class="btn" hx-vals="' . json(['action' => 'skip', 'rows' => $key]) . '">' . Icon::Close->html() . ' Skip</button>';
            PHP;
        $script = 'confirm({okLabel: `Load ${formattedCount} Files`});';

        self::assertSame(['Download {}', 'Update to {}', 'Open {}', 'Skip'], UiControls::buttonTexts($source));
        self::assertSame(['Load {} Files'], UiControls::buttonTexts($script));
    }

    /**
     * A script that joins a button's markup from string pieces with `+` gives the button's words,
     * as a PHP view that joins them with `.` does: an icon the script joins in leaves nothing, a
     * value leaves a slot, and a button that shows only an icon is named by its label.
     */
    public function testAButtonAScriptJoinsFromPiecesGivesItsWords(): void
    {
        $script = <<<'JS'
            const monitorBtn = '<button class="btn tcp-monitor-btn" type="button">'
                + iconHtml("task-monitor") + " Task Monitor"
                + "</button>";
            const cancelBtn = '<button class="btn btn--danger tcp-cancel-btn" type="button">'
                + '<i class="' + iconClasses("action-cancel") + '"></i> Cancel'
                + "</button>";
            const openBtn = '<button class="btn" type="button">Open ' + escapeHtml(name) + "</button>";
            const hide = '<button type="button" class="btn btn--icon" aria-label="Hide this tip"'
                + ` data-tooltip="Hide this tip for good.">`
                + '<i class="fa-solid fa-xmark"></i>' + "</button>";
            JS;

        self::assertSame(['Task Monitor', 'Cancel', 'Open {}'], UiControls::buttonTexts($script));
        self::assertSame(['Hide this tip' => 'fa-xmark'], UiControls::iconButtons($script));
    }

    /**
     * A script draws an icon through `iconHtml("key")` or `iconClasses("key")`, which name the
     * icon by its key in app/icons, so an icon button only a script draws is read as one whose
     * view writes the `<i class>` itself.
     */
    public function testAScriptIconButtonIsReadByTheKeyOfItsIcon(): void
    {
        $script = <<<'JS'
            row.innerHTML = '<input type="text" name="server_path[]">'
                + '<button type="button" class="btn btn--ghost path-mapping-remove" aria-label="Remove mapping">'
                + iconHtml("remove-item") + "</button>";
            const stop = `<button type="button" class="btn btn--icon" data-tooltip="Stop the run">${iconHtml('action-cancel', 'icon-sm')}</button>`;
            const copy = '<button class="btn btn--icon" aria-label="Copy the path"><i class="' + iconClasses("copy-filename") + '"></i></button>';
            const unknown = '<button class="btn btn--icon" aria-label="Unknown icon">' + iconHtml("no-such-key") + "</button>";
            JS;

        self::assertSame(
            ['Remove mapping' => 'fa-xmark', 'Stop the run' => 'fa-ban', 'Copy the path' => 'fa-file-lines'],
            UiControls::iconButtons($script, ['remove-item' => 'fa-xmark', 'action-cancel' => 'fa-ban', 'copy-filename' => 'fa-file-lines']),
        );
    }

    /**
     * A button that shows an icon alone and carries an `aria-label` is a button whatever its class,
     * as the path bar's *Clear path filter* is `path-nav-clear-path`, because a person meets it as
     * a button. Without the `btn` class only the `aria-label` names it, since a tooltip alone also
     * sits on a chip or a link a person reads as text, and a link without the class stays a link.
     */
    public function testAnIconButtonWithALabelIsReadWhateverItsClass(): void
    {
        $script = <<<'JS'
            html += '<button type="button" class="path-nav-clear-path" data-action="path-nav-clear-path"'
                + ' data-tooltip="Clear path filter" aria-label="Clear path filter">'
                + iconHtml("remove-item") + "</button>";
            const chip = '<button type="button" class="path-nav-chip-label" data-tooltip="Open the folder">' + iconHtml("remove-item") + "</button>";
            const link = '<a class="crumb" href="/" aria-label="Go home">' + iconHtml("remove-item") + "</a>";
            const named = '<button type="button" class="chip" aria-label="Has text">' + iconHtml("remove-item") + "Text</button>";
            JS;

        self::assertSame(
            ['Clear path filter' => 'fa-xmark'],
            UiControls::iconButtons($script, ['remove-item' => 'fa-xmark']),
        );
    }
}
