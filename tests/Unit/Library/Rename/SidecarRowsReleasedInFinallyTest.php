<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use PHPUnit\Framework\TestCase;

/**
 * Every method that writes a video's sidecar moves down releases the row in a `finally`, through
 * {@see \App\Library\Rename\SidecarFiles::release()}, so a task that throws between writing the
 * moves down and settling them never leaves the row under a worker that goes on to other jobs,
 * where its sidecars would wait until the worker ends.
 */
final class SidecarRowsReleasedInFinallyTest extends TestCase
{
    private const string SOURCE = __DIR__ . '/../../../../src';

    /** The calls that write the moves down. */
    private const string WRITES = '/->(?:sidecarFiles|followingSidecars)->writeDown(?:Moves)?\(/';

    public function testEveryMethodThatWritesTheMovesDownReleasesTheRowInAFinally(): void
    {
        $writers = [];
        $missing = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::SOURCE, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match(self::WRITES, $source) !== 1) {
                continue;
            }
            foreach (self::methods($source) as $name => $body) {
                // A method named writeDown only passes the call on, and the place that moves the video releases the row.
                if ($name === 'writeDown' || preg_match(self::WRITES, $body) !== 1) {
                    continue;
                }
                $writers[] = $file->getBasename('.php') . '::' . $name;
                if (preg_match('/finally\s*\{[^}]*->release\(/s', $body) !== 1) {
                    $missing[] = $file->getBasename('.php') . '::' . $name;
                }
            }
        }
        sort($writers);

        self::assertSame([], $missing, 'These methods write sidecar moves down and do not release the row in a finally.');
        // The scan must find the places it guards, or it passes while checking nothing.
        self::assertCount(10, $writers, implode(', ', $writers));
    }

    /**
     * Each method of a class source by its name, with its body.
     *
     * @return array<string, string>
     */
    private static function methods(string $source): array
    {
        preg_match_all('/function\s+(\w+)\s*\(/', $source, $found, PREG_OFFSET_CAPTURE);
        $methods = [];
        foreach ($found[1] as $index => [$name, $offset]) {
            $end = $found[0][$index + 1][1] ?? strlen($source);
            $methods[$name] = substr($source, $offset, $end - $offset);
        }

        return $methods;
    }
}
