<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Backup\SystemBackup;
use App\Core\Utils\ByteFormatter;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Backup History offers Restore only on a backup that finished, and names each status.
 *
 * Reported on 2026-11-26: a backup an upgrade stopped stayed at "creating" with Restore.
 */
final class BackupListStatusTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, bool}> */
    public static function rows(): iterable
    {
        yield 'created' => ['created', 'Created', 'badge', true];
        yield 'creating' => ['creating', 'Creating', 'badge--info', false];
        yield 'stopped' => ['stopped', 'Stopped', 'badge--warning', false];
        yield 'failed' => ['failed', 'Failed', 'badge--danger', false];
        yield 'a status no version writes' => ['broken', 'broken', 'badge', false];
    }

    #[DataProvider('rows')]
    public function testARowShowsItsStatusAndRestoreOnlyWhenItFinished(string $status, string $label, string $class, bool $restore): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views');
        $html = $renderer->render('partials/backup-list-table.php', ['items' => [
            new SystemBackup(3, 'backup_v0.1.0_20261126_193823', '/backups/backup_v0.1.0_20261126_193823.db', 4096, $status, [], null, null, [], '2026-11-26 19:38:23'),
        ]]);

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);

        $badges = $xpath->query('//td[contains(@class, "settings-col-standard")]/span');
        self::assertNotFalse($badges);
        self::assertSame(1, $badges->length);
        $badge = $badges->item(0);
        self::assertInstanceOf(DOMElement::class, $badge);
        self::assertSame($label, trim($badge->textContent));
        self::assertStringContainsString($class, $badge->getAttribute('class'));

        $buttons = $xpath->query('//button[@data-database-action="restore"]');
        self::assertNotFalse($buttons);
        self::assertSame($restore ? 1 : 0, $buttons->length, $status . ($restore ? ' lost its Restore.' : ' offers Restore.'));
    }

    /**
     * A backup that was stopped or that failed is listed for a day with why, and with no Download
     * or Restore, because it has no file.
     */
    public function testAStoppedOrFailedRowSaysWhyAndOffersNoFile(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views');
        $html = $renderer->render('partials/backup-list-table.php', ['items' => [
            new SystemBackup(5, 'backup_v0.1.0_20261206_101500', '/backups/backup_v0.1.0_20261206_101500.db', 0, 'stopped', ['end_reason' => 'Stopped by a person'], null, null, [], '2026-12-06 10:15:00'),
            new SystemBackup(4, 'backup_v0.1.0_20261206_091500', '/backups/backup_v0.1.0_20261206_091500.db', 0, 'failed', ['end_reason' => 'The disk was full.'], null, null, [], '2026-12-06 09:15:00'),
            new SystemBackup(3, 'backup_v0.1.0_20261205_091500', '/backups/backup_v0.1.0_20261205_091500.db', 0, 'stopped', [], null, null, [], '2026-12-05 09:15:00'),
        ], 'byteFormatter' => new ByteFormatter()]);

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);

        $reasons = $xpath->query('//*[@data-backup-end-reason]');
        self::assertNotFalse($reasons);
        $read = [];
        foreach ($reasons as $reason) {
            self::assertInstanceOf(\DOMElement::class, $reason);
            $read[] = trim($reason->textContent);
        }
        self::assertSame(['Stopped by a person', 'The disk was full.', 'Stopped when Tabularr stopped'], $read);
        // Reported on 2026-12-06: the name filled the one-line cell and cut the reason off, and a
        // long reason then pushed the name out, so the reason follows under the name and wraps.
        $kept = $xpath->query('//td[contains(@class, "data-table__fill")][span[contains(@class, "data-table__cut")]/span[contains(@class, "data-table__cut-head")]]'
            . '/span[contains(@class, "data-table__whole")][@data-backup-end-reason]');
        self::assertNotFalse($kept);
        self::assertSame(3, $kept->length, 'Each reason follows under its name and wraps rather than cut.');
        $buttons = $xpath->query('//button[@data-backup-download or @data-database-action="restore"]');
        self::assertNotFalse($buttons);
        self::assertSame(0, $buttons->length);
        $sizes = $xpath->query('//tbody/tr/td[2]');
        self::assertNotFalse($sizes);
        foreach ($sizes as $size) {
            self::assertInstanceOf(\DOMElement::class, $size);
            self::assertSame('', trim($size->textContent), 'A row with no file shows no size.');
        }
    }

    /**
     * Reported on 2026-12-05: a backup that runs has no file yet, so its row shows no size
     * rather than 0 B, and the row is marked so the page knows the list already shows it.
     */
    public function testTheRowOfABackupThatRunsShowsNoSizeAndIsMarked(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views');
        $html = $renderer->render('partials/backup-list-table.php', [
            'items' => [
                new SystemBackup(4, 'backup_v0.1.0_20261205_205221', '/backups/backup_v0.1.0_20261205_205221.db', 0, 'creating', [], null, null, [], '2026-12-05 20:52:21'),
                new SystemBackup(3, 'backup_v0.1.0_20261204_101500', '/backups/backup_v0.1.0_20261204_101500.db', 4096, 'created', [], null, null, [], '2026-12-04 10:15:00'),
            ],
            'byteFormatter' => new ByteFormatter(),
        ]);

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);

        $marked = $xpath->query('//tr[@data-backup-creating]');
        self::assertNotFalse($marked);
        self::assertSame(1, $marked->length, 'Only the running backup\'s row is marked.');
        $sizes = $xpath->query('//tbody/tr/td[2]');
        self::assertNotFalse($sizes);
        $running = $sizes->item(0);
        $finished = $sizes->item(1);
        self::assertInstanceOf(DOMElement::class, $running);
        self::assertInstanceOf(DOMElement::class, $finished);
        self::assertSame('', trim($running->textContent), 'A backup with no file yet shows no size.');
        self::assertSame('4.00 KB', trim($finished->textContent));
    }
}
