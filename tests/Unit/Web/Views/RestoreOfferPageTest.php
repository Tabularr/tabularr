<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Backup\Recovery\NewerData;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The page that offers the backup an update made, when the database comes from a newer version. */
final class RestoreOfferPageTest extends TestCase
{
    /**
     * The database is the one store of the libraries and the connections, so the backup puts back
     * the ones it was made with, whatever stays in the settings file.
     */
    public function testTheLibrariesAndConnectionsAreSaidToGoBackWithTheBackup(): void
    {
        $html = (new CheckedViewRenderer(\dirname(__DIR__, 4) . '/src/Web/Views'))->render('pages/restore-offer.php', [
            'newer' => new NewerData(400, 0), 'databaseReads' => 366, 'configReads' => 5, 'version' => 'v0.2.0',
            'backupName' => 'pre_update_v0.3.0_from_v366_20261220_051641.db.gz', 'backupMadeAt' => '2026-12-20 05:16:41',
            'backupUpdatedBy' => 'v0.3.0', 'backupSize' => '81 KB', 'backupDirectory' => '/data/backups',
            'formToken' => 'token', 'codeRequired' => false, 'codeCommand' => null, 'actionPath' => '/restore-offer', 'error' => '',
        ]);
        $text = preg_replace('/\s+/', ' ', strip_tags($html)) ?? '';

        self::assertStringContainsString('Your libraries and connections go back to what they were when the backup was made', $text);
        self::assertStringNotContainsString('stay as they are now', $text);
    }
}
