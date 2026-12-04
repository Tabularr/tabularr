<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Web\Config\AppDestination;
use PHPUnit\Framework\TestCase;

/**
 * A manual page about one of Tabularr's own pages has an address made from that page's name, so a
 * reader who knows the page's name finds its manual page at /manual/<section>/<name>, and an
 * address left from a name the page no longer has, such as review-matches for Metadata Matches,
 * fails here.
 */
final class ManualPageAddressTest extends TestCase
{
    private const string MANUAL = __DIR__ . '/../../../site/content/manual';

    public function testAManualPageTitledAfterAnAppPageIsAddressedByThatPagesName(): void
    {
        $checked = 0;
        foreach ($this->pages() as $path => $title) {
            foreach (AppDestination::cases() as $page) {
                if ($title !== $page->label()) {
                    continue;
                }
                $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($page->label())), '-');
                self::assertSame($slug . '.md', basename($path), 'The manual page about ' . $page->label() . ' is addressed by its name.');
                $checked++;
            }
        }

        self::assertGreaterThanOrEqual(2, $checked, 'Staged Files and Metadata Matches each have a manual page.');
    }

    /** @return array<string, string> each manual page's path and its title */
    private function pages(): array
    {
        $pages = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::MANUAL, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'md') {
                continue;
            }
            $text = (string) file_get_contents($file->getPathname());
            if (preg_match('/^title: (.+)$/m', $text, $match) === 1) {
                $pages[$file->getPathname()] = trim($match[1]);
            }
        }

        return $pages;
    }
}
