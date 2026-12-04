<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Files\EdgeHash;
use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\EdgeHashProcessor;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Drives {@see EdgeHashProcessor::calculate} against real files on disk, because the edge hash is
 * identity-critical (it seeds media-file dedup) and its whole contract is a function of the bytes
 * the filesystem actually returns. First 64KB and last 64KB, hashed with xxh3 into a 16-byte
 * value. A mock can't tell you the reader seeked to the right offset or ignored the middle.
 *
 * Pinned: the 16-byte shape; a <=64KB file's two halves are identical (first == last chunk); the
 * hash is sensitive to BOTH edges independently; it ignores everything between the edges (the
 * defining property of an *edge* hash); and a known input pins the exact xxh3 algorithm.
 */
final class EdgeHashProcessorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int CHUNK = 65536; // the 64KB edge window the processor reads

    private string $tempDir;

    private EdgeHashProcessor $processor;

    /** @var list<string> Unsuppressed diagnostics seen by {@see underWorkerErrorHandler}. */
    private array $escapedDiagnostics = [];

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('edgehash');
        $this->processor = new EdgeHashProcessor(self::createStub(LoggerInterface::class));
    }

    private function writeFile(string $bytes): string
    {
        $path = $this->tempDir . '/f-' . uniqid('', true) . '.bin';
        file_put_contents($path, $bytes);

        return $path;
    }

    private function hashOf(string $bytes): string
    {
        $result = $this->processor->calculate($this->writeFile($bytes));
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    // shape

    /**
     * The edge hash a file stamp reads on a mount whose file numbers do not last is the one this
     * class computes and a scan keeps, for every size around the 64 KB chunks.
     */
    public function testTheStampsEdgeHashIsTheOneAScanKeeps(): void
    {
        $root = $this->createTemporaryDirectory('edge-hash-same');
        foreach ([0, 1, 65_535, 65_536, 65_537, 131_072, 200_001] as $size) {
            $path = $root . '/' . $size . '.mkv';
            file_put_contents($path, $size === 0 ? '' : random_bytes($size));

            self::assertSame($this->processor->calculate($path)->getValue(), EdgeHash::ofPath($path, $size), $size . ' bytes');
        }
    }

    public function testProducesA16ByteBinaryHash(): void
    {
        // 16 bytes = two 8-byte xxh3_64 digests concatenated. Any file, any size.
        self::assertSame(16, strlen($this->hashOf('small')));
        self::assertSame(16, strlen($this->hashOf(str_repeat('Z', 3 * self::CHUNK))));
    }

    public function testSmallFileHasTwoIdenticalHalves(): void
    {
        // For a file <= 64KB the first and last chunk are the same bytes, so the two halves of
        // the digest must be byte-for-byte identical.
        $hash = $this->hashOf(str_repeat('A', 100));

        self::assertSame(substr($hash, 0, 8), substr($hash, 8, 8));
    }

    public function testKnownContentPinsTheXxh3Algorithm(): void
    {
        // 100 'A' bytes (<=64KB, so last == first): xxh3_64('A'*100) concatenated with itself.
        // Hardcoded so a swap to a different hash algorithm can't slip through.
        $hash = $this->hashOf(str_repeat('A', 100));

        self::assertSame('26d878ac49610dac26d878ac49610dac', bin2hex($hash));
    }

    // determinism & sensitivity

    public function testDeterministicForIdenticalContent(): void
    {
        $bytes = str_repeat('payload-', 5000); // 40KB, deterministic
        self::assertSame($this->hashOf($bytes), $this->hashOf($bytes));
    }

    public function testDistinguishesDifferentSmallFiles(): void
    {
        self::assertNotSame($this->hashOf('alpha'), $this->hashOf('beta'));
    }

    public function testLargeFileHalvesDifferWhenTheEdgesDiffer(): void
    {
        // A >64KB file whose leading and trailing 64KB differ must yield two DISTINCT halves.
        // Proof the digest isn't just the first chunk hashed twice.
        $hash = $this->hashOf(str_repeat('F', self::CHUNK) . str_repeat('L', self::CHUNK));

        self::assertNotSame(substr($hash, 0, 8), substr($hash, 8, 8));
    }

    public function testSensitiveToTheFirstEdge(): void
    {
        // Two >128KB files differing ONLY in the first 64KB. Different hash.
        $tail = str_repeat('M', self::CHUNK) . str_repeat('L', self::CHUNK);
        $a = $this->hashOf(str_repeat('F', self::CHUNK) . $tail);
        $b = $this->hashOf(str_repeat('G', self::CHUNK) . $tail);

        self::assertNotSame($a, $b);
    }

    public function testSensitiveToTheLastEdge(): void
    {
        // Two >128KB files differing ONLY in the last 64KB. Different hash. This is the assertion
        // that forces the reader to seek to (size - 64KB); reading the last chunk from offset 0
        // would make both files hash identically.
        $head = str_repeat('F', self::CHUNK) . str_repeat('M', self::CHUNK);
        $a = $this->hashOf($head . str_repeat('L', self::CHUNK));
        $b = $this->hashOf($head . str_repeat('Z', self::CHUNK));

        self::assertNotSame($a, $b);
    }

    public function testIgnoresTheBytesBetweenTheEdges(): void
    {
        // The defining property of an *edge* hash: two >128KB files with identical first and last
        // 64KB but a completely different middle must hash the SAME. A regression that hashed the
        // whole file (or the middle) would break this.
        $head = str_repeat('F', self::CHUNK);
        $foot = str_repeat('L', self::CHUNK);
        $a = $this->hashOf($head . str_repeat('M', self::CHUNK) . $foot);
        $b = $this->hashOf($head . str_repeat('X', self::CHUNK) . $foot);

        self::assertSame($a, $b);
    }

    // failure path

    /**
     * Runs $fn under the same rule bin/_cli_bootstrap.php imposes on the task worker: an
     * unsuppressed warning or notice is fatal. There the handler calls BootError::capture() and
     * exit(1). A scan that dies mid-file. Here it records the diagnostic into
     * {@see $escapedDiagnostics} so the test can assert the list came back empty; a regression
     * that lets a warning escape then shows up as a failed test rather than as a production
     * scan that halts mid-library.
     *
     *  The `error_reporting(E_ALL)` is not decoration, without it this test cannot fail.
     * The bootstrap raises the level (line 30) *before* installing the handler (line 46), and
     * the handler's suppression check is `error_reporting() & $severity`. PHPUnit runs tests at
     * error_reporting() == 245, which contains neither E_WARNING (2) nor E_USER_WARNING (512),
     * so that check answers "suppressed" for every warning the processor could raise and the
     * handler defers all of them. Dropping the `@` from the reads then still passes. The exact
     * false green this test exists to prevent. Restoring E_ALL puts the mask back where the
     * worker has it, and `@` is still honored because it narrows the level to a fatal-only
     * mask that excludes E_WARNING either way.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function underWorkerErrorHandler(callable $fn): mixed
    {
        $this->escapedDiagnostics = [];
        $escaped = &$this->escapedDiagnostics;
        $previousLevel = error_reporting(E_ALL);

        set_error_handler(static function (int $severity, string $message) use (&$escaped): bool {
            if (!(error_reporting() & $severity)) {
                // The same escape hatch bin/_cli_bootstrap.php:52 has: `@` narrows
                // error_reporting(), so a SUPPRESSED diagnostic lands here and is handed back
                // to PHP. An unsuppressed one is not, in the worker it becomes the exit(1).
                return false;
            }

            $escaped[] = $message;

            return true;
        });

        try {
            return $fn();
        } finally {
            restore_error_handler();
            error_reporting($previousLevel);
        }
    }

    private function assertNoDiagnosticEscaped(): void
    {
        self::assertSame(
            [],
            $this->escapedDiagnostics,
            'An unsuppressed diagnostic escaped calculate(); in the task worker this is exit(1), '
            . 'and the library scan stops on this file.',
        );
    }

    public function testMissingFileIsAFileSystemFailure(): void
    {
        $result = $this->underWorkerErrorHandler(
            fn() => $this->processor->calculate($this->tempDir . '/does-not-exist.bin'),
        );

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isFileSystemFailure());
        $this->assertNoDiagnosticEscaped();
    }

    public function testAnUnreadableFileFailsWithoutEmittingADiagnostic(): void
    {
        // The Google Drive case: the file stats as 180 bytes and opens fine, then every read is
        // refused with errno=22. The processor must come back with a failure Result. Under the
        // worker's handler an escaping warning would abort the whole scan, which is what
        // happened to the `G:/My Drive` scan on 2026-08-16.
        UnreadableStreamWrapper::refuseReads();
        try {
            $result = $this->underWorkerErrorHandler(
                fn() => $this->processor->calculate(UnreadableStreamWrapper::SCHEME . '://placeholder.gsheet'),
            );
        } finally {
            UnreadableStreamWrapper::unregister();
        }

        // First, because it is the defect this test is named for. Assert it after the message
        // checks and a regression reports itself as a missing "errno=22" substring, which reads
        // like a wording change rather than a scan-killing warning.
        $this->assertNoDiagnosticEscaped();

        self::assertTrue($result->isFailure());
        // The exact failure, not just "a failure": a wrapper that never opens also fails, and
        // would pass a looser assertion without the read ever being attempted.
        self::assertStringContainsString('Failed to read the first chunk for edge hash', $result->getMessage());
        // The underlying reason reaches the log. The suffix only survives because the handler
        // hands suppressed diagnostics back to PHP, leaving them in error_get_last().
        self::assertStringContainsString('errno=22', $result->getMessage());
    }

    public function testANonEmptyFileThatReadsBackEmptyIsNotHashed(): void
    {
        // Guards the collision, not the crash. If a read returns '' for a file the filesystem
        // claims is 180 bytes, hashing it anyway stamps every such file with the digest of ''.
        // They would then share a signature at a NON-zero size, so FileChangeClassifier's
        // `fileSize === 0` guard. The one written to stop identity theft between
        // indistinguishable files. Never sees them.
        UnreadableStreamWrapper::serveBytes(availableBytes: 0, declaredSize: 180);
        try {
            $result = $this->underWorkerErrorHandler(
                fn() => $this->processor->calculate(UnreadableStreamWrapper::SCHEME . '://placeholder.gsheet'),
            );
        } finally {
            UnreadableStreamWrapper::unregister();
        }

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Read 0 of 180 bytes for the first chunk', $result->getMessage());
        $this->assertNoDiagnosticEscaped();
    }

    public function testAShortFirstChunkIsNotHashed(): void
    {
        // 90 bytes back for a file that said 180. Hashing the 90 is worse than not hashing at
        // all: it is a VALID-looking fingerprint of the wrong content, so the same file read
        // healthily later hashes differently, the edge-hash equality guard rejects the match,
        // and a genuine rename is demoted to a new file. The row loses its history silently.
        UnreadableStreamWrapper::serveBytes(availableBytes: 90, declaredSize: 180);
        try {
            $result = $this->underWorkerErrorHandler(
                fn() => $this->processor->calculate(UnreadableStreamWrapper::SCHEME . '://shrunk.mkv'),
            );
        } finally {
            UnreadableStreamWrapper::unregister();
        }

        $this->assertNoDiagnosticEscaped();
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Read 90 of 180 bytes for the first chunk', $result->getMessage());
    }

    /*
     * There is deliberately NO testAShortLastChunkIsNotHashed().
     *
     * The last-chunk guard (`strlen($last) !== 65536`) cannot be reached through a stream
     * wrapper, and the reason is worth writing down so nobody spends an afternoon on it:
     * PHP issues exactly ONE stream_read() per fread() for a userland wrapper. It does not
     * loop to fill the request the way the plain-files path does, and caps it at the
     * stream's chunk size, 8192 by default. Measured on 8.5.7: fread($h, 65536) over a
     * wrapper returns 8192, and rises to 65536 only after stream_set_chunk_size($h, 65536),
     * which the processor has no reason to call. Reaching the last chunk needs a file over
     * 64KB, which needs the FIRST chunk to deliver a full 65536. So the wrapper can never
     * get there. Shrinking a real file behind a warmed stat cache does not work either:
     * ftruncate() invalidates the cache, so filesize() reports the new size.
     *
     * What that leaves untested is the string 'last' being passed at that call site. The
     * mechanism itself, the length comparison and chunkFailure(), is shared with the first
     * chunk and is covered by testAShortFirstChunkIsNotHashed() above.
     *
     * The strict length check is safe on real files: measured full 65536 on both chunks
     * across local NTFS, the Google Drive virtual filesystem, the Z: network mount and the
     * T: samba mount, which is every filesystem this app reads from.
     */

    public function testAFullyServedFileStillHashesThroughTheWrapper(): void
    {
        // The control for the two above: same wrapper, bytes all present. Without it a bug
        // that failed EVERY wrapper-backed read would leave both short-read tests green and
        // prove nothing about the length check specifically.
        UnreadableStreamWrapper::serveBytes(availableBytes: 180, declaredSize: 180);
        try {
            $result = $this->underWorkerErrorHandler(
                fn() => $this->processor->calculate(UnreadableStreamWrapper::SCHEME . '://intact.mkv'),
            );
        } finally {
            UnreadableStreamWrapper::unregister();
        }

        $this->assertNoDiagnosticEscaped();
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(16, strlen($result->getValue()));
    }

    public function testAGenuinelyEmptyFileStillHashes(): void
    {
        // The zero-byte read guard must not swallow real empty files: they are a normal library
        // resident (subtitle sidecars), and FileChangeClassifier already handles their
        // signature ambiguity by size. Their hash is the digest of '', that is intended.
        $result = $this->underWorkerErrorHandler(
            fn() => $this->processor->calculate($this->writeFile('')),
        );

        self::assertTrue($result->isSuccess());
        self::assertSame(16, strlen($result->getValue()));
        $this->assertNoDiagnosticEscaped();
    }
}

/**
 * A file whose reads do not deliver what its `stat()` promised.
 *
 * `url_stat` reports one size and the stream serves a different number of bytes, which is
 * exactly the shape of a Google Drive for Desktop `.gsheet` placeholder (180 bytes claimed,
 * every read refused) and of a file that shrank between the stat and the read.
 *
 * Three modes, because the failures are genuinely different:
 *   refuseReads()         . The read errors and warns; in the worker that warning is exit(1)
 *   serveBytes(0, 180)    . A silent empty read; hashing it mints a COLLIDING signature
 *   serveBytes(90, 180)   . A silent short read; hashing it mints a WRONG-but-unique one
 * and `serveBytes` with a declared size over 64KB puts the shortfall on the LAST chunk, the
 * one reached through a seek rather than straight off the front of the file.
 */
final class UnreadableStreamWrapper
{
    // No hyphen: PHP's URL parser does not accept one in a scheme, so `edgehash-unreadable://`
    // never reaches the wrapper at all. Fopen() fails first and the test passes on the WRONG
    // failure, never exercising the read path it exists to cover.
    public const string SCHEME = 'edgehashunreadable';

    /** Bytes `url_stat()` claims the file has. */
    private static int $declaredSize = 180;

    /** Bytes the stream will actually serve, or null to refuse every read outright. */
    private static ?int $availableBytes = null;

    private int $position = 0;

    /** @var resource|null set by PHP; unused, but the wrapper contract expects the property. */
    public $context;

    /** Every read fails and warns. The Google Drive placeholder. */
    public static function refuseReads(int $declaredSize = 180): void
    {
        self::install($declaredSize, null);
    }

    /** Reads succeed but run out after $availableBytes, though stat promised $declaredSize. */
    public static function serveBytes(int $availableBytes, int $declaredSize): void
    {
        self::install($declaredSize, $availableBytes);
    }

    private static function install(int $declaredSize, ?int $availableBytes): void
    {
        self::$declaredSize = $declaredSize;
        self::$availableBytes = $availableBytes;
        // Every test probes the same URL and filesize() answers from the stat cache, without
        // this, one test reads the size the previous one declared.
        clearstatcache();
        stream_wrapper_register(self::SCHEME, self::class);
    }

    public static function unregister(): void
    {
        stream_wrapper_unregister(self::SCHEME);
        self::$declaredSize = 180;
        self::$availableBytes = null;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->position = 0;

        return true;
    }

    public function stream_read(int $count): string|false
    {
        if (self::$availableBytes === null) {
            // What the Drive filesystem does: refuse, and warn while doing it.
            trigger_error('Read of ' . $count . ' bytes failed with errno=22 Invalid argument', E_USER_WARNING);

            return false;
        }

        $remaining = self::$availableBytes - $this->position;
        if ($remaining <= 0) {
            return '';
        }

        $length = min($count, $remaining);
        $this->position += $length;

        return str_repeat('x', $length);
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        $this->position = match ($whence) {
            SEEK_CUR => $this->position + $offset,
            SEEK_END => self::$declaredSize + $offset,
            default  => $offset,
        };

        return true;
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_eof(): bool
    {
        return self::$availableBytes !== null && $this->position >= self::$availableBytes;
    }

    public function stream_close(): void {}

    /** @return array<int|string, int> */
    public function stream_stat(): array
    {
        return $this->url_stat('', 0);
    }

    /** @return array<int|string, int> */
    public function url_stat(string $path, int $flags): array
    {
        return ['size' => self::$declaredSize, 7 => self::$declaredSize, 'mode' => 0100644, 2 => 0100644];
    }
}
