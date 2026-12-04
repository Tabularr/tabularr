<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Backup\LibraryList\LibraryListExport;
use App\Backup\LibraryList\LibraryListTrigger;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The Library Lists table on Settings → Backups.
 *
 * Each row's files download from buttons under its description, so a list of five files
 * takes no column of its own and the table keeps its numbers readable at 800 px.
 */
final class LibraryListTableTest extends TestCase
{
    private const array FILES = [
        'tabularr-titles-2026-11-15.csv',
        'tabularr-files-2026-11-15.csv.gz',
        'radarr-list.json',
        'sonarr-list.json',
        'lidarr-list.json',
    ];

    public function testEachFileDownloadsFromAButtonUnderTheDescription(): void
    {
        $xpath = $this->xpath($this->render());
        $links = $xpath->query('//tbody/tr[1]/td[2]//span[contains(@class, "settings-item-row")]/a[@download]');

        self::assertNotFalse($links);
        self::assertSame(5, $links->length);
        $labels = [];
        $hrefs = [];
        foreach ($links as $link) {
            self::assertInstanceOf(\DOMElement::class, $link);
            $labels[] = trim($link->textContent);
            $hrefs[] = $link->getAttribute('href');
        }
        self::assertSame(['Titles', 'Files', 'Radarr', 'Sonarr', 'Lidarr'], $labels);
        self::assertSame('/ui/settings/library-lists/library-list-20261116-052711/tabularr-titles-2026-11-15.csv', $hrefs[0]);
        self::assertSame('/ui/settings/library-lists/library-list-20261116-052711/lidarr-list.json', $hrefs[4]);
    }

    /** No column holds the buttons, and every row has one cell per heading. */
    public function testTheTableHasNoDownloadColumn(): void
    {
        $xpath = $this->xpath($this->render());

        self::assertSame(['Written', 'Lists', 'Titles', 'Files', 'Size'], $this->texts($xpath, '//thead//th'));
        self::assertSame(5, $this->countNodes($xpath, '//tbody/tr[1]/td'));
        self::assertSame(0, $this->countNodes($xpath, '//td[contains(@class, "data-table__actions")]'));
    }

    public function testTheDescriptionSaysTheDayTheScopeAndTheBackup(): void
    {
        $xpath = $this->xpath($this->render(LibraryListTrigger::Backup, true));
        $line = $this->texts($xpath, '//tbody/tr[1]/td[2]/span[contains(@class, "data-table__line")]');

        self::assertSame(['2026-11-15, removed files only, with a backup'], array_map(
            static fn(string $text): string => (string) preg_replace('/\s+/', ' ', $text),
            $line,
        ));
    }

    private function render(LibraryListTrigger $trigger = LibraryListTrigger::Manual, bool $removedOnly = false): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views');

        return $renderer->render('partials/settings/backups/library-list-table.php', [
            'exports' => [new LibraryListExport(
                'library-list-20261116-052711',
                '/data/library-lists/library-list-20261116-052711',
                1_794_806_831,
                '2026-11-15',
                $removedOnly,
                $trigger,
                69_467,
                137_864,
                36_342_456,
                self::FILES,
            )],
            'refusal' => '',
        ]);
    }

    /** @return list<string> */
    private function texts(DOMXPath $xpath, string $query): array
    {
        $nodes = $xpath->query($query);
        $texts = [];
        if ($nodes !== false) {
            foreach ($nodes as $node) {
                if ($node instanceof \DOMElement) {
                    $texts[] = trim($node->textContent);
                }
            }
        }

        return $texts;
    }

    private function countNodes(DOMXPath $xpath, string $query): int
    {
        $nodes = $xpath->query($query);

        return $nodes === false ? 0 : $nodes->length;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML('<!DOCTYPE html><html lang="en"><body>' . $html . '</body></html>', LIBXML_NOERROR);

        return new DOMXPath($document);
    }
}
