<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Core\Utils\ProcessUtils;
use App\Web\Http\FileHolder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The process that keeps a handed-off file open for the web server holds that file alone, and
 * ends on its own, whatever the PHP thread that started it does next.
 */
final class FileHolderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The app looks for bash once a process, and an earlier test may have asked under a PATH of its own. */
    protected function setUp(): void
    {
        (new \ReflectionProperty(ProcessUtils::class, 'bashPath'))->setValue(null, null);
    }

    /** The script keeps descriptors 0 to 3 and closes every other one before the holder starts. */
    public function testTheScriptKeepsOnlyTheFileAndTheStandardDescriptors(): void
    {
        $script = FileHolder::script(7);

        self::assertStringContainsString('[ "$n" -le 3 ] || eval "exec $n>&-"', $script);
        self::assertStringContainsString('sleep 7 </dev/null >/dev/null 2>&1 & echo $!', $script);
        self::assertStringContainsString('sleep 1 ', FileHolder::script(0), 'A holder keeps the file at least a second.');
        self::assertSame(3, FileHolder::DESCRIPTOR);
    }

    /**
     * A host without bash, or without `/proc/self/fd` as Windows, starts no holder, so PHP
     * streams the file and no child keeps what the process had open.
     */
    public function testAHostWithoutBashOrProcStartsNoHolder(): void
    {
        $folder = $this->createTemporaryDirectory('file-holder-none');
        file_put_contents($folder . '/film.mkv', 'film bytes');
        $film = fopen($folder . '/film.mkv', 'rb');
        self::assertIsResource($film);

        self::assertNull(FileHolder::hold($film, 1, ''));
        if (!is_dir('/proc/self/fd')) {
            self::assertNull(FileHolder::hold($film, 1, 'bash'));
        }
        fclose($film);
    }

    /**
     * Hand-offs of one file within {@see FileHolder::SHARE_SECONDS} share a holder, which then
     * lives long enough to give the last of them {@see FileHolder::KEEP_SECONDS}. Another file,
     * or the same file later, gets a holder of its own.
     */
    public function testHandOffsOfOneFileShareAHolderForAWhile(): void
    {
        if (!is_dir('/proc/self/fd') || trim((string) shell_exec('command -v bash 2>/dev/null')) === '') {
            self::markTestSkipped('This host has no /proc or no bash.');
        }
        $folder = $this->createTemporaryDirectory('file-holder-shared');
        file_put_contents($folder . '/film.mkv', 'film bytes');
        file_put_contents($folder . '/other.mkv', 'other bytes');
        $first = fopen($folder . '/film.mkv', 'rbe');
        $again = fopen($folder . '/film.mkv', 'rbe');
        $other = fopen($folder . '/other.mkv', 'rbe');
        self::assertIsResource($first);
        self::assertIsResource($again);
        self::assertIsResource($other);
        $start = 1_000_000.0 + random_int(0, 1_000_000);

        $pid = FileHolder::holderOf($first, $start);
        $shared = FileHolder::holderOf($again, $start + FileHolder::SHARE_SECONDS);
        $otherPid = FileHolder::holderOf($other, $start + 1);
        $later = FileHolder::holderOf($again, $start + FileHolder::SHARE_SECONDS + 1);

        self::assertNotNull($pid);
        self::assertSame($pid, $shared);
        self::assertNotNull($otherPid);
        self::assertNotSame($pid, $otherPid);
        self::assertSame('other bytes', file_get_contents('/proc/' . $otherPid . '/fd/3'));
        self::assertNotNull($later);
        self::assertNotSame($pid, $later, 'A holder past its sharing time is not shared.');
        // bash names the holder once it is forked, a moment before it becomes `sleep`.
        $deadline = microtime(true) + 5;
        do {
            $command = trim(str_replace("\0", ' ', (string) file_get_contents('/proc/' . $pid . '/cmdline')));
        } while (!str_starts_with($command, 'sleep ') && microtime(true) < $deadline);
        self::assertSame('sleep ' . (FileHolder::KEEP_SECONDS + FileHolder::SHARE_SECONDS), $command);
        posix_kill($otherPid, 9);
        $deadline = microtime(true) + 5;
        while (is_file('/proc/' . $otherPid . '/stat') && microtime(true) < $deadline) {
            usleep(50_000);
            clearstatcache(true);
        }
        $replaced = FileHolder::holderOf($other, $start + 2);
        self::assertNotNull($replaced);
        self::assertNotSame($otherPid, $replaced, 'A holder that ended is not shared.');
        foreach ([$pid, $later, $replaced] as $holder) {
            posix_kill($holder, 15);
        }
        fclose($first);
        fclose($again);
        fclose($other);
    }

    /** The holder's descriptor 3 opens the file it was given, it holds nothing else, and it ends. */
    public function testAHolderKeepsTheFileAloneUntilItEnds(): void
    {
        if (!is_dir('/proc/self/fd') || trim((string) shell_exec('command -v bash 2>/dev/null')) === '') {
            self::markTestSkipped('This host has no /proc or no bash.');
        }
        $folder = $this->createTemporaryDirectory('file-holder');
        file_put_contents($folder . '/film.mkv', 'film bytes');
        file_put_contents($folder . '/other', 'other bytes');
        $film = fopen($folder . '/film.mkv', 'rbe');
        $other = fopen($folder . '/other', 'rb');
        self::assertIsResource($film);
        self::assertIsResource($other);

        $pid = FileHolder::hold($film, 1);
        fclose($film);

        self::assertNotNull($pid);
        self::assertSame('film bytes', file_get_contents('/proc/' . $pid . '/fd/3'));
        $held = array_values(array_diff((array) scandir('/proc/' . $pid . '/fd'), ['.', '..']));
        sort($held);
        self::assertSame(['0', '1', '2', '3'], $held, 'The holder keeps no descriptor of this process but the file.');
        // A thread-safe PHP keeps /proc/PID/fd/3 in its realpath cache as the file's own path.
        $deadline = microtime(true) + 5;
        do {
            usleep(50_000);
            clearstatcache(true);
        } while (file_exists('/proc/' . $pid . '/fd/3') && microtime(true) < $deadline);
        self::assertFileDoesNotExist('/proc/' . $pid . '/fd/3', 'The holder ends on its own.');
        fclose($other);
    }
}
