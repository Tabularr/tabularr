<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The web root holds the two entry scripts and the assets, and nothing a visitor could read.
 *
 * Caddy serves any file under `web/` before PHP runs, to every client, including one Network
 * Access refuses. A note or a document placed there is therefore public on every install.
 */
final class WebRootHoldsNoNotesTest extends TestCase
{
    public function testTheWebRootHoldsOnlyTheEntryScriptsAndTheAssets(): void
    {
        $entries = array_values(array_diff(scandir(dirname(__DIR__, 3) . '/web') ?: [], ['.', '..']));
        sort($entries);

        self::assertSame(['assets', 'index.php', 'router.php'], $entries);
    }

    public function testNoMarkdownNoteSitsOutsideTheFontFolders(): void
    {
        $assets = dirname(__DIR__, 3) . '/web/assets';
        $notes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($assets, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || strtolower($file->getExtension()) !== 'md') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($assets) + 1));
            if (!str_starts_with($relative, 'fonts/')) {
                $notes[] = $relative;
            }
        }

        self::assertSame([], $notes, 'A note under web/assets is served to every visitor.');
    }
}
