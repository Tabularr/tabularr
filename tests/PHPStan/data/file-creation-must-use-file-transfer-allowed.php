<?php

declare(strict_types=1);

namespace App\Core\Logging;

/** The allowlisted side: a log sink, which writes under the data root and nowhere else. */
class FakeLogSink
{
    public function append(string $logFile, string $line): void
    {
        file_put_contents($logFile, $line, FILE_APPEND);
        @mkdir(dirname($logFile), 0755, true);
    }
}

namespace App\MediaProcessing\Subtitles;

/** What a writer outside the allowlist may still do, because none of it creates a file. */
class FakeSubtitleReader
{
    public function read(string $path): void
    {
        $handle = fopen($path, 'rb');
        $text = fopen($path, 'r');
        $private = fopen($path, 'rbe');
        $nonBlocking = fopen($path, 'rbn');
        $lines = new \SplFileObject($path);
        $readOnly = new \SplFileObject($path, 'rt');
    }

    /** `r+` opens a file that exists and rewrites it in place, which keeps its mode. */
    public function rewriteInPlace(string $path): void
    {
        $handle = fopen($path, 'r+b');
    }

    /** A `php://` stream is memory or a temp file PHP owns, not a file in a library. */
    public function buffer(int $limit): void
    {
        $memory = fopen('php://memory', 'w+b');
        $spill = fopen('php://temp/maxmemory:' . $limit, 'w+b');
    }
}

namespace Tests\Fixture;

/** Outside `App\` entirely. The rule is scoped to application code. */
class FakeOutsideTheAppNamespace
{
    public function write(string $path): void
    {
        file_put_contents($path, 'x');
    }
}
