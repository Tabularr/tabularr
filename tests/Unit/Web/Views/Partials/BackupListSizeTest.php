<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Backup\SystemBackup;
use App\Core\Utils\ByteFormatter;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** Pins backup row sizes and the foot line's count and combined on-disk size. */
final class BackupListSizeTest extends TestCase
{
    public function testRowsAndTotalUseTheStandardByteFormat(): void
    {
        $items = [];
        foreach ([1536, 1572864] as $id => $bytes) {
            $items[] = new SystemBackup($id, 'backup.db', '/backups/backup.db', $bytes, 'created', [], null, null, [], '2026-10-17 12:00:00');
        }

        $html = $this->render($items);

        self::assertStringContainsString('<td class="data-table__num">1.50 KB</td>', $html);
        self::assertStringContainsString('<td class="data-table__num">1.50 MB</td>', $html);
        self::assertStringContainsString('2 backups, 1.50 MB on disk', $html);
    }

    /**
     * A row that stopped or is still being written is no backup a person can restore, so the
     * count leaves it out, while the size still adds every file the rows name on disk.
     */
    public function testTheCountLeavesOutRowsThatAreNotCreated(): void
    {
        $items = [];
        foreach (['created', 'stopped', 'created', 'creating', 'stopped', 'created'] as $id => $status) {
            $items[] = new SystemBackup($id, 'backup.db', '/backups/backup.db', 1048576, $status, [], null, null, [], '2026-10-17 12:00:00');
        }

        $html = $this->render($items);

        self::assertStringContainsString('3 backups, 6.00 MB on disk', $html);
    }

    /** @param list<SystemBackup> $items */
    private function render(array $items): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views');
        $renderer->setGlobal('byteFormatter', new ByteFormatter());

        return $renderer->render('partials/backup-list-table.php', ['items' => $items]);
    }
}
