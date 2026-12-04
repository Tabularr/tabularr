<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Logging;

use PHPUnit\Framework\TestCase;

/**
 * Banner visibility is per-run state a task sets in `beforeBatch()`, never a constructor
 * side effect.
 *
 * `BatchLogPresenter` is a process-lifetime singleton, so a `setShowItemPath(false)` in a
 * constructor runs when the container builds the object and applies to every run on that
 * process, including runs of other tasks. `ServarrProcessor` did exactly that, and once a
 * tracker factory started pulling it into every batch run, no task printed a file name at
 * all. Nothing in the diff that caused it looks wrong: the call sits in the constructor of
 * a class that really does want the banner off.
 *
 * A task that wants the banner off says so in `beforeBatch()`, where the presenter's
 * per-run reset can undo it.
 */
final class BannerVisibilityOwnershipTest extends TestCase
{
    private const string APP_DIR = __DIR__ . '/../../../../src';

    public function testNoConstructorTurnsTheBannerOff(): void
    {
        $offenders = [];
        foreach ($this->appPhpFiles() as $path => $source) {
            foreach ($this->constructorBodies($source) as $body) {
                if (str_contains($body, 'setShowItemPath(')) {
                    $offenders[] = $path;
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            'banner visibility is per-run state a task sets in beforeBatch(), never a constructor '
            . 'side effect: the presenter is a process singleton and the flag would outlive the run',
        );
    }

    /** The scan is only meaningful if it actually reads constructor bodies. */
    public function testTheScanReadsConstructorBodies(): void
    {
        $bodies = 0;
        $sawBeforeBatchCaller = false;
        foreach ($this->appPhpFiles() as $path => $source) {
            $bodies += count($this->constructorBodies($source));
            if (str_ends_with($path, 'SyncTitleFolderName.php')) {
                $sawBeforeBatchCaller = str_contains($source, 'setShowItemPath(false)');
            }
        }

        self::assertGreaterThan(200, $bodies, 'the walk should find a constructor in most App classes');
        self::assertTrue($sawBeforeBatchCaller, 'SyncTitleFolderName still turns the banner off, in beforeBatch()');
    }

    /**
 * The body of every `__construct` in the source, brace-matched from its signature.
 *
 * An abstract or interface constructor has no body and is skipped.
 *
 * @return list<string>
 */
    private function constructorBodies(string $source): array
    {
        $bodies = [];
        $offset = 0;

        while (($found = strpos($source, 'function __construct', $offset)) !== false) {
            $offset = $found + 1;

            $parenOpen = strpos($source, '(', $found);
            if ($parenOpen === false) {
                continue;
            }
            $parenClose = $this->matchingBracket($source, $parenOpen, '(', ')');
            if ($parenClose === null) {
                continue;
            }

            $braceOpen = strpos($source, '{', $parenClose);
            $semicolon = strpos($source, ';', $parenClose);
            if ($braceOpen === false || ($semicolon !== false && $semicolon < $braceOpen)) {
                continue;
            }

            $braceClose = $this->matchingBracket($source, $braceOpen, '{', '}');
            if ($braceClose === null) {
                continue;
            }

            $bodies[] = substr($source, $braceOpen, $braceClose - $braceOpen + 1);
        }

        return $bodies;
    }

    /** The position of the bracket closing the one at $open, or null when unbalanced. */
    private function matchingBracket(string $source, int $open, string $opening, string $closing): ?int
    {
        $depth = 0;
        for ($i = $open, $length = strlen($source); $i < $length; $i++) {
            if ($source[$i] === $opening) {
                $depth++;
                continue;
            }
            if ($source[$i] === $closing) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
 * Every `src/**.php` file, keyed by path.
 *
 * @return array<string, string>
 */
    private function appPhpFiles(): array
    {
        $sources = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::APP_DIR, \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $sources[$file->getPathname()] = (string) file_get_contents($file->getPathname());
        }

        return $sources;
    }
}
