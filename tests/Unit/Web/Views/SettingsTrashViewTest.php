<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\SettingsPath;
use App\Library\Files\DeleteReason;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashRemovalReason;
use App\Web\Models\TrashLedgerEntry;
use App\Web\Presenters\TrashCopyRoleVocabulary;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Pins the Trash page markup, and above all the three row states. Which are the page's
 * entire content. Getting one wrong is not a cosmetic fault:
 *
 *  - offering Restore on a row whose bytes are gone produces a button that can only fail;
 *  - withholding it from a row whose copy IS there hides the one recovery the app has;
 *  - printing a removal date for a legacy `unknown` row states a cleanup time nothing ever
 *    recorded, and the reader has no way to tell it is a guess.
 */
final class SettingsTrashViewTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private ViewRenderer $renderer;
    private string $trashDir = '';

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $this->renderer->setGlobal('dateFormatter', new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC'));
        $this->renderer->setGlobal('byteFormatter', new ByteFormatter());
        $_SESSION['_csrf_token'] = 'trash-view-test-token';

        $this->trashDir = $this->createTemporaryDirectory('trash-view');
    }

    protected function tearDown(): void
    {
        unset($_SESSION['_csrf_token']);
    }

    public function testCheckboxColumnStartsHiddenAndOnlyActiveCopiesCanBeSelected(): void
    {
        $existing = $this->trashDir . '/kept.mkv';
        file_put_contents($existing, 'copy');
        $html = $this->renderTable([
            $this->entry('kept.mkv', trashedPath: $existing),
            $this->entry('missing.mkv', trashedPath: $this->trashDir . '/missing.mkv'),
            $this->entry('removed.mkv', removedAt: '2026-10-24 12:00:00', removedReason: TrashRemovalReason::EMPTIED),
        ]);
        self::assertSame(2, substr_count($html, 'data-trash-select="'));
        self::assertSame(1, substr_count($html, 'class="row-select-cb" disabled'), 'A removed row keeps a grayed box.');
        self::assertStringContainsString('data-tooltip="This file is no longer in the trash"', $html);
        self::assertSame(4, substr_count($html, 'data-trash-column="checkboxes" hidden'));
        self::assertStringContainsString('class="row-select-cb-master" data-trash-select-all', $html);
        self::assertStringContainsString('class="row-select-cb"', $html);
        self::assertStringContainsString('&quot;label&quot;:&quot;Checkboxes&quot;', $html);
    }

    public function testDefaultTrashHasTheCountingControlWithoutAConfigurationGate(): void
    {
        $this->trashDir = '';
        $html = $this->renderPage();
        self::assertStringNotContainsString('data-trash-ready', $html);
        self::assertStringNotContainsString('Configure a trash directory first', $html);
        self::assertStringContainsString('data-tooltip="Counting matching files"', $html);
        self::assertStringContainsString('placeholder="Inside each library"', $html);
    }

    public function testFiltersFormIsTheNamedHxIncludeTarget(): void
    {
        $html = $this->renderPage();

        self::assertStringContainsString('id="trash-filters"', $html);
        self::assertStringContainsString('hx-include="#trash-filters"', $html);
        self::assertDoesNotMatchRegularExpression('/hx-include="[^#]/', $html);
        self::assertStringContainsString('id="trash-table"', $html);
        self::assertStringContainsString('id="trash-empty"', $html);
        self::assertStringContainsString('data-setting-key="trash.empty"', $html);
        self::assertStringContainsString('hx-trigger="refresh"', $html);
        self::assertMatchesRegularExpression('/id="trash-table" data-live-morph\s+hx-get="\/settings\/trash\/table"\s+hx-target="this"/', $html);
        self::assertStringNotContainsString('hx-trigger="load, refresh"', $html);
        // The re-read after a restore is triggered by app/settings-trash, which needs the
        // `refresh` trigger above and nothing else. A hidden button clicked from an inline
        // hx-on used to stand in for it, and could not report the endpoint's 409.
        self::assertStringNotContainsString('id="trash-refresh"', $html);
        self::assertStringNotContainsString('hx-on--after-request', $html);
        self::assertStringContainsString('class="settings-page settings-page--wide"', $html);
        self::assertStringNotContainsString('data-settings-rail', $html);
    }

    public function testStatusReferencesIncludeTheSettingsPath(): void
    {
        $html = $this->renderPage();

        self::assertSame(2, substr_count($html, '<span class="text-emphasis">Settings' . SettingsPath::FIRST_ARROW . '<a class="reference-link" href="/settings/status?setting=status.health#health" aria-label="' . SettingsPath::Status->value . '">Status</a></span>'));
    }

    public function testColumnsExcludeInternalIdentifiersAndOfferReasonAndExtensionSorting(): void
    {
        $html = $this->renderTable([$this->entry('kept.mkv')]);

        self::assertStringNotContainsString('trash-path', $html);
        self::assertStringNotContainsString('file-id" hidden', $html);
        self::assertStringNotContainsString('Trash path', $html);
        self::assertStringNotContainsString('File ID', $html);
        self::assertStringContainsString('data-trash-sort="why"', $html);
        self::assertStringContainsString('data-trash-sort="extension"', $html);
        self::assertStringContainsString('class="trash-column-controls"', $html);
        self::assertStringNotContainsString('fa-sort', $html);
        self::assertStringNotContainsString('is-sorted', $html);
        self::assertStringContainsString('name="sort" value=""', $this->renderPage());
    }

    public function testOnlyTheManuallySortedColumnShowsItsDirection(): void
    {
        $html = $this->renderer->render('partials/trash-table.php', [
            'sort' => 'extension',
            'direction' => 'asc',
            'sortManual' => true,
        ] + $this->state([$this->entry('kept.mkv')]));

        self::assertSame(1, substr_count($html, 'fa-sort-up'));
        self::assertSame(1, substr_count($html, 'aria-sort="ascending"'));
        self::assertStringNotContainsString('fa-sort-down', $html);
    }

    public function testThePagerOffersTenRowsPerPage(): void
    {
        $html = $this->renderTable([$this->entry('one.mkv')]);

        self::assertStringContainsString('&quot;value&quot;:&quot;10&quot;', $html);
    }

    /**
     * The card sits inside the page form, so it is not a form of its own and it stays out
     * of the save baseline. Each filter reloads the table itself, so there is no Apply.
     */
    public function testTheFiltersReloadTheTableOnChangeFromInsideThePageForm(): void
    {
        $html = $this->renderPage();

        self::assertStringContainsString(
            '<div id="trash-filters" class="card card--flush card--clip" data-settings-form-exclude>',
            $html,
        );
        self::assertStringNotContainsString('<form id="trash-filters"', $html);
        self::assertStringNotContainsString('>Apply<', $html);
        self::assertSame(3, substr_count($html, 'hx-trigger="change"'), 'all comboboxes reload the table on change');
        self::assertStringContainsString('hx-trigger="input changed delay:400ms, search"', $html);
    }

    /** Measure now is a row of the settings section with the anchor Status links to, and its status lands under the description. */
    public function testMeasureNowIsARowWithItsStatusUnderTheDescription(): void
    {
        $html = $this->renderPage();

        self::assertMatchesRegularExpression(
            '/<div class="settings-row" id="trash-measure"[^>]*>.*?<div id="trash-measure-status" class="dir-status" aria-live="polite"><\/div>.*?hx-post="\/settings\/task-config\/measure-folder-sizes".*?hx-target="#trash-measure-status"/s',
            $html,
        );
    }

    /** The toolbar offers state, source and task before any file appears. */
    public function testTheChipsOfferEveryOptionWithoutADatabaseRead(): void
    {
        $html = $this->renderPage();

        self::assertStringContainsString('&quot;name&quot;:&quot;state&quot;', $html);
        self::assertStringContainsString('&quot;name&quot;:&quot;source&quot;', $html);
        self::assertStringContainsString('&quot;name&quot;:&quot;task&quot;', $html);
        self::assertStringContainsString('&quot;label&quot;:&quot;All Tasks&quot;', $html);
        foreach (['All States', 'All Sources', 'In Trash', 'Removed', 'Deleted by User', 'Replaced by a Task'] as $label) {
            self::assertStringContainsString('&quot;label&quot;:&quot;' . $label . '&quot;', $html);
        }
    }

    public function testTheOriginalFolderShowsItsRootInTextAndHover(): void
    {
        $html = $this->renderTable([$this->entry('ep.mkv', filePath: '/library/Show/ep.mkv')]);

        self::assertStringContainsString('title="/library/Show" data-title-value dir="ltr">/<bdi>library</bdi>/<bdi>Show</bdi></span>', $html);
        self::assertMatchesRegularExpression('~title="/library/Show/ep\.mkv" data-title-value><span class="data-table__cut"><span class="data-table__cut-tail">ep\.mkv</span>~', $html);
    }

    /** A row whose task or role this version does not know reads in words, never as the stored key. */
    public function testNoRowShowsAStoredKey(): void
    {
        $file = new TrashLedgerEntry(mediaFileId: 42, trashedPath: '/trash/ep.mkv', removedAt: null, removedReason: null, filename: 'ep.mkv', filePath: '/library/Show/ep.mkv', fileSize: 1, deletedAt: '2026-08-01 10:00:00', deletedReason: 'reason_x9', logJobId: 0, logFileHistoryId: 0, changeTaskKey: 'deadbeef');
        $html = $this->renderTable([$file]);

        self::assertStringContainsString('Removed task', $html);
        self::assertStringNotContainsString('deadbeef', $html);
        self::assertStringNotContainsString('reason_x9', $html);
        self::assertSame('Backup copy', TrashCopyRoleVocabulary::of('role_x9')['label']);
        self::assertSame('Backup copy', TrashCopyRoleVocabulary::of('')['label']);
    }

    /**
     * An NFO file that went to the trash with a video says so under its name, and its role says
     * that restoring the video puts it back. A copy of any other role still says Copy of.
     */
    public function testAFileTrashedWithAVideoNamesTheVideo(): void
    {
        $nfo = new TrashLedgerEntry(
            mediaFileId: 42,
            trashedPath: '/trash/movie.nfo.trashed',
            removedAt: null,
            removedReason: null,
            filename: 'movie.nfo.trashed',
            filePath: '/library/Sintel (2010)/Sintel (2010).mkv',
            fileSize: 12,
            deletedAt: '2026-12-16 10:00:00',
            deletedReason: '',
            kind: TrashLedgerEntry::KIND_COPY,
            rowId: 5,
            role: TrashCopyRole::TRASHED_WITH,
        );
        $other = new TrashLedgerEntry(
            mediaFileId: 42,
            trashedPath: '/trash/ep.mkv.trashed',
            removedAt: null,
            removedReason: null,
            filename: 'ep.mkv.trashed',
            filePath: '/library/Show/ep.mkv',
            fileSize: 12,
            deletedAt: '2026-12-16 10:00:00',
            deletedReason: '',
            kind: TrashLedgerEntry::KIND_COPY,
            rowId: 6,
            role: TrashCopyRole::TRASHED,
        );

        $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($this->renderTable([$nfo, $other]))));

        self::assertIsString($text);
        self::assertStringContainsString('Trashed with Sintel (2010).mkv', $text);
        self::assertStringNotContainsString('Copy of Sintel (2010).mkv', $text);
        self::assertStringContainsString('Copy of ep.mkv', $text);
        self::assertSame(
            'A file that went to the trash with the video or audio file it belongs to. Restoring that file puts this one back.',
            TrashCopyRoleVocabulary::of(TrashCopyRole::TRASHED_WITH)['explanation'],
        );
        self::assertSame(
            'A file a task moved to the trash before it stopped, recorded once it ended.',
            TrashCopyRoleVocabulary::of(TrashCopyRole::TRASHED)['explanation'],
        );
    }

    /** State 1: the ledger points at a file that is really there. */
    public function testARowWhoseCopyIsOnDiskOffersPreviewAndRestore(): void
    {
        $path = $this->trashDir . '/kept.mkv';
        file_put_contents($path, 'bytes');

        $html = $this->renderTable([$this->entry('kept.mkv', trashedPath: $path)]);

        // No "In Trash" label. It was drawn on every restorable row and on no other, so it
        // repeated what the absence of "Copy missing" / "Deleted" already
        // says. Beside a Restore button that cannot be offered for anything else.
        self::assertStringNotContainsString('In Trash<', $html);
        self::assertStringContainsString('aria-label="Play the copy kept in trash"', $html);
        self::assertStringContainsString('hx-post="/ui/files/42/restore"', $html);
        self::assertStringContainsString('data-confirm-title="Restore This File"', $html);
        self::assertStringContainsString('data-action="preview.open-trashed-version"', $html);
        self::assertStringContainsString('data-file-id="42"', $html);
        self::assertMatchesRegularExpression(
            '~<button(?=[^>]*hx-post="/ui/files/42/restore")(?![^>]*hx-vals=)[^>]*>~s',
            $html,
            'The restore control inherits the CSRF header.',
        );
    }

    /**
     * A restore writes the file back into its library, so library access refuses it where
     * every other write is refused, and the button says which reason it was.
     *
     * The button keeps its place and loses its `hx-post`, which is the shape the file
     * history timeline uses. `aria-disabled` rather than `disabled`, because Chrome drops
     * pointer events on a disabled control and with them the title that is the only thing
     * this button is here to say.
     */
    public function testRestoreIsRefusedWhileTheLibraryIsReadOnly(): void
    {
        $path = $this->trashDir . '/kept.mkv';
        file_put_contents($path, 'bytes');
        $this->renderer->setGlobal('writePolicy', FixedWritePolicy::globallyReadOnly());

        $html = $this->renderTable([$this->entry('kept.mkv', trashedPath: $path)]);

        self::assertStringContainsString('data-trash-restore', $html);
        self::assertStringContainsString('aria-disabled="true"', $html);
        self::assertStringContainsString('Library Access is read only', $html);
        self::assertStringNotContainsString('hx-post="/ui/files/42/restore"', $html);
    }

    /** The same row under a library the app may write to keeps its working button. */
    public function testRestoreIsOfferedWhileTheLibraryIsWritable(): void
    {
        $path = $this->trashDir . '/kept.mkv';
        file_put_contents($path, 'bytes');
        $this->renderer->setGlobal('writePolicy', FixedWritePolicy::readOnlyUnder(['/elsewhere']));

        $html = $this->renderTable([$this->entry('kept.mkv', trashedPath: $path)]);

        self::assertStringContainsString('hx-post="/ui/files/42/restore"', $html);
        self::assertStringNotContainsString('aria-disabled="true"', $html);
    }

    /**
     * State 2: the ledger still believes in a copy that is not on disk. Trash emptied by
     * hand with retention off, so nothing ever marked the row. It renders as unrecoverable
     * and offers nothing. And the page must NOT mark it, which is why there is no write
     * of any kind in this render path.
     */
    public function testARowWhosePointerIsLiveButFileIsGoneOffersNothing(): void
    {
        $html = $this->renderTable([
            $this->entry('vanished.mkv', trashedPath: $this->trashDir . '/not-here.mkv'),
        ]);

        self::assertStringContainsString('Copy missing', $html);
        self::assertStringNotContainsString('hx-post="/ui/files/42/restore"', $html);
        self::assertStringNotContainsString('data-action="preview.open-trashed-version"', $html);
    }

    /**
     * A copy whose trash folder is not reachable says so rather than reading as missing,
     * keeps Delete, which offers to forget it, and asks the disk nothing about the copy.
     */
    public function testARowWhoseTrashFolderIsNotReachableSaysSo(): void
    {
        $missing = $this->createTemporaryDirectory('trash-view-offline') . '/gone/.trash/ep.mkv';
        $html = $this->renderer->render('partials/trash-table.php', $this->state([
            $this->entry('ep.mkv', trashedPath: $missing),
        ]) + ['offlineRows' => ['file:42' => true]]);

        self::assertStringContainsString('Folder not reachable', $html);
        self::assertStringNotContainsString('Copy missing', $html);
        self::assertStringContainsString('data-trash-delete="file:42"', $html);
        self::assertStringNotContainsString('hx-post="/ui/files/42/restore"', $html);
    }

    /** A forgotten copy reads as forgotten, with why. */
    public function testAForgottenRowSaysItWasForgottenWhileItsFolderWasAway(): void
    {
        $html = $this->renderTable([
            $this->entry('away.mkv', removedAt: '2026-08-20 09:00:00', removedReason: TrashRemovalReason::FORGOTTEN),
        ]);

        self::assertStringContainsString('Forgotten', $html);
        self::assertStringContainsString('data-tooltip="Forgotten while its trash folder was not reachable"', $html);
    }

    /** State 4: marked removed, with the date and the reason in plain words. */
    public function testARemovedRowShowsWhenAndWhyTheCopyWent(): void
    {
        $html = $this->renderTable([
            $this->entry('expired.mkv', removedAt: '2026-08-20 09:00:00', removedReason: TrashRemovalReason::EXPIRED),
        ]);

        self::assertStringContainsString('Expired', $html);
        self::assertStringContainsString('data-tooltip="Retention cleanup"', $html);
        self::assertMatchesRegularExpression('~<td class="data-table__fit data-table__muted" data-label="Trashed">\s*<span class="data-table__line">.*?</span>\s*<span class="trash-status">\s*<span class="trash-removal">~', $html);
        self::assertStringContainsString('2026-08-20', $html);
        self::assertStringNotContainsString('hx-post="/ui/files/42/restore"', $html);
    }

    /**
     * The View log button, on the row states that have a log and not on the ones that
     * do not.
     *
     * It reaches the same endpoint and the same modal as the task monitor's. Settings to
     * Trash is where someone asks "what happened to this file?", and a row that could name
     * the run but not open its log answered half the question. It is offered even where
     * the copy is gone: the log outlives the file, and on a row that can no longer be
     * restored it is the only account left of what took it.
     */
    public function testARowWithATaskLogOffersItEvenWhenTheCopyIsGone(): void
    {
        $html = $this->renderTable([
            $this->entry(
                'expired.mkv',
                removedAt: '2026-08-20 09:00:00',
                removedReason: TrashRemovalReason::EXPIRED,
                logJobId: 91,
                logFileHistoryId: 7,
            ),
        ]);

        self::assertStringContainsString(
            'hx-get="/partials/task-log/91?media_file_id=42&amp;file_history_id=7"',
            $html,
        );
        self::assertStringContainsString('hx-target="#task-log-modal-anchor"', $html);
        self::assertStringContainsString('aria-label="Open the task log for this file"', $html);
    }

    public function testARowWhoseRunKeptNoLogOffersNoLogButton(): void
    {
        $html = $this->renderTable([$this->entry('quiet.mkv')]);

        self::assertStringNotContainsString('/partials/task-log/', $html);
        self::assertStringNotContainsString('aria-label="Open the task log for this file"', $html);
    }

    public function testARestoredRowSaysSo(): void
    {
        $html = $this->renderTable([
            $this->entry('back.mkv', removedAt: '2026-08-20 09:00:00', removedReason: TrashRemovalReason::RESTORED),
        ]);

        self::assertStringContainsString('Restored', $html);
        self::assertStringContainsString('data-tooltip="Put back in the library"', $html);
    }

    public function testACopyRemovedOutsideTheAppSaysSoRatherThanBlamingRetention(): void
    {
        $html = $this->renderTable([
            $this->entry('handswept.mkv', removedAt: '2026-08-20 09:00:00', removedReason: TrashRemovalReason::MISSING),
        ]);

        self::assertStringContainsString('data-tooltip="Removed outside Tabularr"', $html);
        self::assertStringNotContainsString('Retention cleanup', $html);
    }

    /**
     * The legacy backfill's row. Its `deleted_at` is the file's soft-delete time. A
     * floor, not a cleanup date. So the page says the copy is gone and says nothing at all
     * about when, because it does not know.
     */
    public function testALegacyUnknownRowShowsNoRemovalDate(): void
    {
        $html = $this->renderTable([
            $this->entry(
                'legacy.mkv',
                trashedPath: '',
                deletedAt: '2026-01-05 08:30:00',
                removedAt: '2026-01-05 08:30:00',
                removedReason: TrashRemovalReason::UNKNOWN,
            ),
        ]);

        self::assertStringContainsString('Removed', $html);
        // No detail line at all: `unknown` has no human label AND no date it may claim.
        // The trashed-on column still carries the soft-delete time, which is a real fact.
        self::assertStringNotContainsString('trash-state-detail', $html);
    }

    /**
     * A restored row, which is the one row whose `media_files` columns lie by omission: the
     * restore cleared `deleted_at` and `deleted_reason`, so the "Trashed" and "Why" cells
     * have nothing to draw from. Running the delete-reason vocabulary over the empty string
     * yields "Removed". For a file sitting live on disk, the opposite of true.
     *
     * Found in the browser, on the row this page had just restored.
     */
    public function testARestoredRowIsNotLabeledRemoved(): void
    {
        $html = $this->renderTable([
            $this->entry(
                'back.mkv',
                deletedAt: null,
                deletedReason: '',
                removedAt: '2026-08-20 09:00:00',
                removedReason: TrashRemovalReason::RESTORED,
            ),
        ]);

        self::assertStringContainsString('Put back', $html);
        self::assertStringNotContainsString('>Removed<', $html);
        self::assertStringContainsString('Restored', $html);
    }

    public function testAnEmptiedCopyShowsDeletionAsItsState(): void
    {
        $html = $this->renderTable([
            $this->entry('emptied.mkv', removedAt: '2026-08-20 09:00:00', removedReason: TrashRemovalReason::EMPTIED),
        ]);

        self::assertStringContainsString('class="badge badge--muted" data-tooltip=', $html);
        self::assertStringContainsString('>Deleted</span>', $html);
        self::assertStringContainsString('data-tooltip="Emptied from settings"', $html);
        self::assertStringNotContainsString('No longer restorable', $html);
    }

    public function testPagerOffersNumberedNavigation(): void
    {
        $html = $this->renderer->render('partials/trash-table.php', [
            'total' => 21,
            'totalPages' => 2,
        ] + $this->state([$this->entry('kept.mkv')]));

        self::assertStringContainsString('class="app-pagination"', $html);
        self::assertStringContainsString('aria-label="Page 2"', $html);
        self::assertStringContainsString('hx-get="/settings/trash/table?page=2"', $html);
    }

    /** The reason vocabulary is the shared one, not a second copy that could drift. */
    public function testWhyAFileWasTrashedUsesTheSharedDeleteReasonWording(): void
    {
        $html = $this->renderTable([
            $this->entry('rewritten.mkv', deletedReason: DeleteReason::PROCESSED),
        ]);

        self::assertStringContainsString('Replaced', $html);
        self::assertStringContainsString('A task rewrote this file', $html);
        self::assertStringNotContainsString('>Processed<', $html, 'the storage word means the opposite to a reader');
    }

    public function testWhyUsesTheTaskChangeVerbWhenAvailable(): void
    {
        $html = $this->renderer->render('partials/trash-table.php', [
            'changeVerbs' => [42 => 'converted'],
        ] + $this->state([
            $this->entry('rewritten.mkv', deletedReason: DeleteReason::PROCESSED),
        ]));

        self::assertMatchesRegularExpression('/Converted\\s*<\\/span>/', $html);
        self::assertStringContainsString('A task converted this file', $html);
    }

    /**
     * Restore This File of a split's original says what happens to the parts and the subtitles,
     * and the dialog of a plain file says what it said before.
     */
    public function testRestoreOfASplitSaysWhatHappensToItsPartsAndSubtitles(): void
    {
        $path = $this->trashDir . '/combined.mkv';
        file_put_contents($path, 'bytes');
        $rows = [$this->entry('combined.mkv', trashedPath: $path, deletedReason: DeleteReason::CONSUMED)];

        $split = $this->renderer->render('partials/trash-table.php', ['splitRows' => [42 => true]] + $this->state($rows));
        $plain = $this->renderTable($rows);

        self::assertStringContainsString(
            'data-confirm-detail="This file goes back to its old path. Its parts and the subtitle files, NFO files, and thumbnails named for them move to the trash, and its own subtitle files, NFO file, and thumbnail come back. '
            . 'Any other file at that path moves to the trash too. Your media managers and media servers are told."',
            $split,
        );
        self::assertStringContainsString(
            'data-confirm-detail="This file goes back to its old path. The version that replaced it, and any other file at that path, move to the trash. '
            . 'Your media managers and media servers are told."',
            $plain,
        );
        self::assertStringNotContainsString('Its parts', $plain);
    }

    public function testWhyNamesASplitWhenTheTaskRecordedTheTrashMove(): void
    {
        $html = $this->renderer->render('partials/trash-table.php', [
            'changeVerbs' => [42 => 'split'],
        ] + $this->state([
            $this->entry('combined.mkv', deletedReason: DeleteReason::TRASHED),
        ]));

        self::assertMatchesRegularExpression('/Split\\s*<\\/span>/', $html);
    }

    public function testTheFileCellCarriesTheOriginalDirectory(): void
    {
        $html = $this->renderTable([$this->entry('ep.mkv', filePath: '/library/Show/Season 01/ep.mkv')]);

        self::assertStringContainsString('ep.mkv', $html);
        self::assertStringContainsString('/library/Show/Season 01', $html);
    }

    /**
     * An empty ledger and an empty filter result are different answers: the second means
     * the file may still be there under another chip.
     */
    public function testTheEmptyStateDistinguishesAnEmptyTrashFromNoMatches(): void
    {
        $empty = $this->renderer->render('partials/trash-table.php', $this->state([]));
        self::assertStringContainsString('Nothing is in the trash.', $empty);
        self::assertStringContainsString('kept until you delete them', $empty);

        $filtered = $this->renderer->render(
            'partials/trash-table.php',
            ['filtered' => true, 'ledgerTotal' => 9] + $this->state([]),
        );
        self::assertStringContainsString('No trashed files match these filters.', $filtered);
    }

    /** The retention setting is named in the empty state, from the registry value. */
    public function testTheEmptyStateNamesTheConfiguredRetention(): void
    {
        $html = $this->renderer->render(
            'partials/trash-table.php',
            ['retentionDays' => 30] + $this->state([]),
        );

        self::assertStringContainsString('kept 30 days', $html);
    }

    public function testEveryPageOwnedClassIsDefinedInSettingsTrashCss(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/css/app/settings-trash.css');
        preg_match_all('/\.(trash-[a-z0-9-]+)/', $css, $cssMatches);
        $defined = array_unique($cssMatches[1]);

        $path = $this->trashDir . '/kept.mkv';
        file_put_contents($path, 'bytes');
        $rendered = $this->collectTrashClasses($this->renderPage([
            $this->entry('kept.mkv', trashedPath: $path),
            $this->entry('gone.mkv', removedAt: '2026-08-20 09:00:00', removedReason: TrashRemovalReason::EXPIRED),
        ]));

        self::assertNotSame([], $rendered, 'the scan found no trash-* classes — it would pass vacuously');
        self::assertNotSame([], array_intersect($rendered, $defined), 'the stylesheet scan found no selectors');

        $undefined = array_values(array_diff($rendered, $defined));
        sort($undefined);
        self::assertSame(
            [],
            $undefined,
            "These classes are rendered by the Trash page but defined in no selector in "
            . "settings-trash.css, so they style nothing:\n  " . implode("\n  ", $undefined),
        );
    }

    // Fixture plumbing

    private function entry(
        string $filename,
        string $filePath = '/library/Show/ep.mkv',
        string $trashedPath = '/trash/ep.mkv',
        ?string $deletedAt = '2026-08-01 10:00:00',
        string $deletedReason = DeleteReason::TRASHED,
        ?string $removedAt = null,
        ?string $removedReason = null,
        int $logJobId = 0,
        int $logFileHistoryId = 0,
    ): TrashLedgerEntry {
        return new TrashLedgerEntry(
            mediaFileId: 42,
            trashedPath: $trashedPath,
            removedAt: $removedAt,
            removedReason: $removedReason,
            filename: $filename,
            filePath: $filePath,
            fileSize: 1024,
            deletedAt: $deletedAt,
            deletedReason: $deletedReason,
            logJobId: $logJobId,
            logFileHistoryId: $logFileHistoryId,
        );
    }

    /** @param list<TrashLedgerEntry> $rows */
    private function renderPage(array $rows = []): string
    {
        return $this->renderer->render(
            'pages/settings/trash.php',
            $this->state($rows) + [
                'values' => [],
                'defaults' => \App\Config\SettingsRegistry::definitions(),
                'trashDir' => $this->trashDir,
            ],
        );
    }

    /** @param list<TrashLedgerEntry> $rows */
    private function renderTable(array $rows): string
    {
        return $this->renderer->render('partials/trash-table.php', $this->state($rows));
    }

    /**
     * The controller's survey answers which copies are files. Here a row is present when its
     * copy is on disk, which is the answer the survey gives for a folder that responds.
     *
     * @param list<TrashLedgerEntry> $rows
     * @return array<string, mixed>
     */
    private function state(array $rows): array
    {
        $present = [];
        foreach ($rows as $row) {
            if ($row->isInTrash() && $row->trashedPath !== '' && is_file($row->trashedPath)) {
                $present[$row->key()] = true;
            }
        }

        return [
            'rows' => $rows,
            'presentRows' => $present,
            'total' => count($rows),
            'ledgerTotal' => count($rows),
            'page' => 1,
            'perPage' => \App\Config\SettingsRegistry::TRASH_DEFAULT_PER_PAGE,
            'totalPages' => 1,
            'search' => '',
            'state' => '',
            'source' => '',
            'filtered' => false,
            'retentionDays' => 0,
        ];
    }

    /** @return list<string> */
    private function collectTrashClasses(string $html): array
    {
        preg_match_all('/class="([^"]*)"/', $html, $matches);

        $classes = [];
        foreach ($matches[1] as $attr) {
            foreach (preg_split('/\s+/', trim($attr)) ?: [] as $class) {
                if (str_starts_with($class, 'trash-')) {
                    $classes[$class] = true;
                }
            }
        }

        return array_keys($classes);
    }
}
