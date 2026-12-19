<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata\Providers;

use PHPUnit\Framework\TestCase;

/**
 * Every read of a file through a metadata provider, such as mkvmerge's, keeps the failure it ends
 * with, because a tool that cannot run is named in that failure's causes and the file's report reads
 * it there: a run then blocks the file under the tool's name rather than failing it as a file whose
 * tracks could not be read. A read that turns a failure into an empty array, as the old
 * `getMetadata()` did, loses that cause.
 */
final class MetadataReadsKeepTheirFailureTest extends TestCase
{
    public function testNoCodeReadsAProvidersMetadataAsAnArray(): void
    {
        $root = \dirname(__DIR__, 5) . '/src';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $number => $line) {
                if (preg_match('/Provider\s*->\s*getMetadata\s*\(|function\s+getMetadata\s*\(\s*TaskRunFile/', $line) === 1) {
                    $found[] = substr($file->getPathname(), \strlen($root) + 1) . ':' . ($number + 1);
                }
            }
        }

        self::assertSame([], $found, 'Read getMetadataResult() and pass its failure on as the cause.');
    }
}
