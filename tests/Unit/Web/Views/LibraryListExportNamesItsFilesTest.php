<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Export Library List dialog names the five files it writes as one list, with the serial
 * comma before its last item as every list of Tabularr's text has.
 */
final class LibraryListExportNamesItsFilesTest extends TestCase
{
    public function testTheListOfFilesHasTheSerialComma(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/backups/library-list-export-modal.php', [
            'csrfToken'           => 't',
            'libraryListDir'      => '/data/exports',
            'libraryListToday'    => '2026-12-03',
            'libraryListEarliest' => '2026-01-01',
        ]);
        $text = (string) preg_replace('/\s+/', ' ', strip_tags($html));

        self::assertStringContainsString('radarr-list.json, sonarr-list.json, and lidarr-list.json.', $text);
    }
}
