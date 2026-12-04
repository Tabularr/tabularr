<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Core\Logging\LogDirectoryLister;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The lister decides what the Settings → Logs page may show and, through
 * {@see LogDirectoryLister::resolve()}, what the tail/download endpoints may open.
 * so both halves are exercised against a real directory rather than a mocked disk.
 *
 * Two behaviors are easy to get backwards and are pinned deliberately:
 *
 *  - It is wider than `LogArchive::isArchive()`. That predicate gates deletion and
 *    therefore only matches names a rotation produced; this one answers "what can the
 *    user look at?", so a human-dropped `probe.log` is listed. A lister narrowed to
 *    the archive predicate would show the user an empty page with 50 MB of live logs
 *    sitting in the directory.
 *  - It is not a name allowlist. Per-task log names are open-ended (`<task-key>.log`),
 *    so safety comes from basename + membership + realpath confinement.
 */
final class LogDirectoryListerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $logDir;

    protected function setUp(): void
    {
        $this->logDir = $this->createTemporaryDirectory('logslist');
    }

    protected function tearDown(): void
    {
        @rmdir($this->logDir . DIRECTORY_SEPARATOR . 'nested');
    }

    private function write(string $name, string $contents = 'x'): string
    {
        $path = $this->logDir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, $contents);
        return $path;
    }

    /** @return list<string> */
    private function names(): array
    {
        $names = [];
        foreach ((new LogDirectoryLister())->listIn($this->logDir) as $info) {
            $names[] = $info->name;
        }
        return $names;
    }

    /**
     * Live logs, app logs, task logs and human junk all show; archives (plain, gzipped,
     * legacy) show; everything else in the shared directory stays out.
     */
    public function testListsLiveLogsAndArchivesButNothingElse(): void
    {
        $this->write('app.log');
        $this->write('index.log');
        $this->write('system-force-plex.log');
        $this->write('probe.log');
        $this->write('app.log.20260724-041500');
        $this->write('app.log.20260803-095848.gz');
        $this->write('app.log.20260803-095848-3.gz');
        $this->write('index.log.1');
        $this->write('index.log.1.gz');
        $this->write('notes.txt');
        $this->write('config.json');
        // Shares the stamp shape but is not a rotated *log*. LogArchive is explicit
        // that the `.log` before the stamp is what makes it ours.
        $this->write('backup.20260724-041500.gz');
        mkdir($this->logDir . DIRECTORY_SEPARATOR . 'nested');

        $names = $this->names();
        sort($names);

        self::assertSame([
            'app.log',
            'app.log.20260724-041500',
            'app.log.20260803-095848-3.gz',
            'app.log.20260803-095848.gz',
            'index.log',
            'probe.log',
            'system-force-plex.log',
        ], $names);
    }

    /** Live files come first so the viewer's picker never buries app.log under archives. */
    public function testLiveLogsSortBeforeArchivesAndNewestFirstWithinEachGroup(): void
    {
        $old = $this->write('index.log');
        $new = $this->write('app.log');
        $archiveOld = $this->write('app.log.20260101-000000.gz');
        $archiveNew = $this->write('app.log.20260202-000000.gz');
        touch($old, 1000);
        touch($new, 2000);
        touch($archiveOld, 500);
        touch($archiveNew, 900);

        self::assertSame(
            ['app.log', 'index.log', 'app.log.20260202-000000.gz', 'app.log.20260101-000000.gz'],
            $this->names(),
        );
    }

    /**
     * `Config::getLogDir()` legitimately returns '' when no data dir is set, and the
     * directory can be missing on a fresh install. Neither is an error, both are "no
     * files" so the page renders its notice instead of blowing up.
     */
    /**
     * Live logs come before archives even when an archive is NEWER.
     *
     * Rotation writes the archive at the moment it happens, so the newest file in the
     * directory is routinely an archive and the live log it was cut from is older by
     * however long the rotation took. Sorting on time alone therefore puts the archive
     * at the top of the Logs page. Where the live file has to be, because it is the one
     * anyone opening that page is looking for.
     */
    public function testALiveLogOutranksAnArchiveThatIsNewerThanIt(): void
    {
        $live = $this->write('app.log');
        $archive = $this->write('app.log.20260803-095848.gz');
        touch($live, 1_000_000);
        touch($archive, 2_000_000);

        self::assertSame(['app.log', 'app.log.20260803-095848.gz'], $this->names());
    }

    public function testUnconfiguredOrMissingDirectoryListsNothing(): void
    {
        $lister = new LogDirectoryLister();

        self::assertSame([], $lister->listIn(''));
        self::assertSame([], $lister->listIn($this->logDir . DIRECTORY_SEPARATOR . 'does-not-exist'));
    }

    public function testResolveReturnsMetadataForAListedFile(): void
    {
        $this->write('app.log', 'hello');
        $this->write('app.log.20260803-095848.gz', 'gz');

        $lister = new LogDirectoryLister();

        $live = $lister->resolve($this->logDir, 'app.log');
        self::assertNotNull($live);
        self::assertSame(5, $live->sizeBytes);
        self::assertFalse($live->isArchive);
        self::assertFalse($live->isCompressed);

        $archive = $lister->resolve($this->logDir, 'app.log.20260803-095848.gz');
        self::assertNotNull($archive);
        self::assertTrue($archive->isArchive);
        self::assertTrue($archive->isCompressed);
    }

    /**
     * Anything that is not a bare basename of a listed file is refused. The traversal
     * spellings matter on both platforms. `..\` is as real as `../` on Windows.
     */
    #[DataProvider('rejectedNames')]
    public function testResolveRejectsAnythingThatIsNotABareListedBasename(string $name): void
    {
        $this->write('app.log');
        // Present in the directory but not a log. Resolve() must refuse it even though
        // it exists, because it is not something listIn() offered.
        $this->write('notes.txt');
        // A real, readable file one level up. Traversal must fail because the name is
        // rejected, not merely because the target happens not to exist.
        file_put_contents(dirname($this->logDir) . DIRECTORY_SEPARATOR . 'outside.log', 'secret');

        try {
            self::assertNull((new LogDirectoryLister())->resolve($this->logDir, $name));
        } finally {
            @unlink(dirname($this->logDir) . DIRECTORY_SEPARATOR . 'outside.log');
        }
    }

    /** @return array<string, array{string}> */
    public static function rejectedNames(): array
    {
        return [
            'empty'                => [''],
            'parent traversal'     => ['../outside.log'],
            'windows traversal'    => ['..\\outside.log'],
            'nested path'          => ['nested/app.log'],
            'absolute path'        => ['/etc/passwd'],
            'windows absolute'     => ['C:\\Windows\\win.ini'],
            'dot segment'          => ['.'],
            'unlisted but present' => ['notes.txt'],
            'not on disk'          => ['nope.log'],
        ];
    }
}
