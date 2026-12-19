<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Backup\SystemBackup;
use App\Config\SettingsRegistry;
use App\Core\Utils\NameMark;
use App\Web\Confirm\ConfirmLines;
use App\Web\Confirm\RestoredBackup;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The confirmations on Settings → Backups state their consequence once.
 *
 * The dialog shows `hx-confirm` as its message and `data-confirm-detail` as a muted line
 * under it. A restore carried the same sentence in both, so the dialog said it twice. A
 * restore now names its backup in one sentence and `Restore` carries the verb.
 */
final class BackupRestoreConfirmationTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views');
        $_SESSION['_csrf_token'] = 'backup-confirm-test-token';
    }

    protected function tearDown(): void
    {
        unset($_SESSION['_csrf_token']);
    }

    public function testARowRestoreNamesItsBackupAndListsWhatItReplaces(): void
    {
        $html = $this->renderer->render('partials/backup-list-table.php', [
            'items'     => [$this->backup(7, 'tabularr_2026-09-28 & more.db.gz')],
            'csrfToken' => 'backup-confirm-test-token',
            'error'     => '',
        ]);

        $button = $this->button($html, '//button[@data-database-action="restore"]');

        self::assertSame(
            'This puts Tabularr back to tabularr_2026-09-28 & more.db.gz. Everything changed since then is lost.',
            $button->getAttribute('hx-confirm'),
        );
        self::assertSame(NameMark::plain(RestoredBackup::DETAIL), $button->getAttribute('data-confirm-detail'), 'An attribute holds the words alone.');
        self::assertSame(ConfirmLines::of(RestoredBackup::cases()), json_decode($button->getAttribute('data-confirm-list'), true, 8, JSON_THROW_ON_ERROR));
        self::assertSame('Restore', $button->getAttribute('data-confirm-ok'));
    }

    public function testRestoreLatestNamesTheNewestBackupAndListsWhatItReplaces(): void
    {
        $button = $this->button($this->backupsPage(), '//button[@id="backup-restore-latest-btn"]');

        self::assertSame(
            'This puts Tabularr back to the newest finished backup in the list. Everything changed since then is lost.',
            $button->getAttribute('hx-confirm'),
        );
        self::assertSame(NameMark::plain(RestoredBackup::DETAIL), $button->getAttribute('data-confirm-detail'), 'An attribute holds the words alone.');
        self::assertSame(ConfirmLines::of(RestoredBackup::cases()), json_decode($button->getAttribute('data-confirm-list'), true, 8, JSON_THROW_ON_ERROR));
        self::assertSame('Restore', $button->getAttribute('data-confirm-ok'));
    }

    public function testTheSupportExportDetailAddsToTheMessageRatherThanRepeatingIt(): void
    {
        $button = $this->button($this->logsPage(), '//button[@id="support-export-btn"]');

        self::assertSame(
            'This copies the whole database with credentials removed.',
            $button->getAttribute('hx-confirm'),
        );
        self::assertSame(
            'It can take several minutes and replaces any previous support export.',
            $button->getAttribute('data-confirm-detail'),
        );
    }

    private function logsPage(): string
    {
        return $this->renderer->render('pages/settings/logs.php', [
            'values'               => [],
            'defaults'             => SettingsRegistry::definitions(),
            'showAdvancedSettings' => false,
            'supportExportDir'     => '',
        ]);
    }

    private function backupsPage(): string
    {
        return $this->renderer->render('pages/settings/backups.php', [
            'values'               => [],
            'defaults'             => SettingsRegistry::definitions(),
            'showAdvancedSettings' => false,
            'supportExportDir'     => '',
            'backupDirDefault'     => 'C:\\data\\backups',
            'restoreReportHtml'    => '',
        ]);
    }

    private function backup(int $id, string $name): SystemBackup
    {
        return new SystemBackup(
            id: $id,
            backupName: $name,
            backupPath: 'C:/data/backups/' . $name,
            backupSizeBytes: 1048576,
            status: 'created',
            metadata: [],
            configSourcePath: null,
            configJson: null,
            configSettings: [],
            createdAt: '2026-09-28 12:00:00',
        );
    }

    private function button(string $html, string $expression): DOMElement
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $nodes = (new DOMXPath($document))->query($expression);
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length, 'Expected exactly one button for ' . $expression);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }
}
