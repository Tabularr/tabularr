<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every test that renders a view renders it through CheckedViewRenderer.
 *
 * CheckedViewRenderer fails a test whose view draws a native title outside a clipped value, and
 * a test that builds the plain ViewRenderer would render past that check. A double of
 * ViewRenderer renders no view, so it passes.
 */
final class ViewTestsRenderThroughTheCheckTest extends TestCase
{
    private const string TESTS = __DIR__ . '/../../..';

    public function testNoTestBuildsThePlainViewRenderer(): void
    {
        $found = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::TESTS));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace('\\', '/', (string) $file->getRealPath());
            if (str_contains($path, '/data/')) {
                continue;
            }
            $source = (string) file_get_contents($path);
            if (preg_match('/new\s+\\\\?(?:App\\\\Web\\\\Templating\\\\)?ViewRenderer\s*\(/', $source) === 1) {
                $found[] = substr($path, (int) strpos($path, '/tests/') + 1);
            }
        }

        self::assertSame([], $found, "Render views through Tests\\Support\\Web\\CheckedViewRenderer:\n  " . implode("\n  ", $found));
    }
}
