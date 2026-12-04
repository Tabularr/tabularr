<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Backup\SystemBackup;
use App\Web\Templating\ViewRenderer;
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
        yield 'a status no version writes' => ['failed', 'failed', 'badge', false];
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
}
