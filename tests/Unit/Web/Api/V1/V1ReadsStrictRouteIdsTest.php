<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1;

use App\Web\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * Every class under `src/Web/Api/V1` reads a route id through
 * {@see Request::getStrictRouteId()}, so `/jobs/1e3` is not job 1000 on any v1 endpoint.
 */
final class V1ReadsStrictRouteIdsTest extends TestCase
{
    public function testNoV1ClassReadsALenientRouteId(): void
    {
        $root = dirname(__DIR__, 5) . '/src/Web/Api/V1';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $lenient = [];
        $scanned = 0;
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $scanned++;
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match('/->getRouteId\(|->getIntRoute\(/', $source) === 1) {
                $lenient[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        self::assertGreaterThan(20, $scanned);
        self::assertSame([], $lenient, 'Read v1 route ids with Request::getStrictRouteId().');
    }
}
