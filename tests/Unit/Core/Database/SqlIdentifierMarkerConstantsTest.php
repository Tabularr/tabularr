<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A `sql-identifier` marker that names a constant names one the source declares.
 *
 * The marker tells a reader where an interpolated identifier was validated. One that names a
 * constant nobody declared points the reader at a check that does not exist.
 */
final class SqlIdentifierMarkerConstantsTest extends TestCase
{
    private const string SOURCE = __DIR__ . '/../../../../src';

    public function testEveryConstantAMarkerNamesIsDeclared(): void
    {
        $files = $this->sourceFiles();
        self::assertGreaterThan(900, count($files), 'The scan of src/ collapsed.');

        $declared = [];
        $markers = [];
        foreach ($files as $path) {
            $source = (string) file_get_contents($path);
            preg_match_all('/\bconst\s+(?:\w+\s+)?([A-Z][A-Z0-9]*(?:_[A-Z0-9]+)+)\s*=/', $source, $constants);
            foreach ($constants[1] as $name) {
                $declared[$name] = true;
            }
            preg_match_all('~sql-identifier:(.*?)\*/~s', $source, $comments);
            foreach ($comments[1] as $comment) {
                preg_match_all('/\b([A-Z][A-Z0-9]*(?:_[A-Z0-9]+)+)\b/', $comment, $names);
                foreach ($names[1] as $name) {
                    $markers[$name][] = basename($path);
                }
            }
        }
        self::assertNotSame([], $markers, 'No marker names a constant, so the scan read nothing.');

        $missing = [];
        foreach ($markers as $name => $where) {
            if (!isset($declared[$name])) {
                $missing[] = $name . ' in ' . implode(', ', array_unique($where));
            }
        }

        self::assertSame([], $missing, "A sql-identifier marker names a constant no source declares:\n  " . implode("\n  ", $missing));
    }

    /** @return list<string> */
    private function sourceFiles(): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::SOURCE, RecursiveDirectoryIterator::SKIP_DOTS));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
