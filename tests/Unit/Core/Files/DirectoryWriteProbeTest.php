<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\WriteProbeResult;
use App\Core\Files\WriteProbeStatus;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The probe is the one thing in this feature that touches a real filesystem, so its test
 * does too.
 *
 * Making a directory genuinely unwritable is platform-specific, and the mechanism that works
 * on one host does nothing on the other. `chmod(…, 0555)` is ignored on Windows, where
 * permissions are ACLs, and a deny ACE is what bites there. So the test that needs an
 * unwritable directory builds one with whichever lever this platform has, asserts that the
 * lever bit before asserting anything about the subject, and skips with a reason when the
 * platform offers neither. A probe test that passed because nothing was ever refused would be
 * the exact failure this whole feature exists to prevent.
 */
final class DirectoryWriteProbeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAWritableDirectoryProbesWritable(): void
    {
        $result = (new DirectoryWriteProbe())->probe($this->createTemporaryDirectory('probe'));

        self::assertSame(WriteProbeStatus::Writable, $result->status);
        self::assertTrue($result->isWritable());
        self::assertSame('', $result->detail, 'A success has nothing to explain.');
    }

    /** The probe cleans up after itself, or a library fills with the evidence that it ran. */
    public function testTheProbeFileIsGoneAfterwards(): void
    {
        $directory = $this->createTemporaryDirectory('probe');

        (new DirectoryWriteProbe())->probe($directory);

        self::assertSame(
            [],
            array_values(array_diff((array) scandir($directory), ['.', '..'])),
            'The probe left a file behind.',
        );
    }

    /**
     * A probe whose process was killed before its delete leaves its file. The next probe of the folder
     * removes such a file once it is an hour old, and leaves a probe that may still run and every
     * other name, a folder a person called `.write-probe-x` among them.
     */
    public function testTheNextProbeRemovesTheFileAKilledProbeLeft(): void
    {
        $directory = $this->createTemporaryDirectory('probe');
        $stale = $directory . '/.write-probe-4242-0a1b2c3d';
        $fresh = $directory . '/.write-probe-4243-0a1b2c3e';
        $named = $directory . '/.write-probe-x';
        foreach ([$stale, $fresh] as $file) {
            file_put_contents($file, '');
        }
        touch($stale, time() - 7200);
        mkdir($named);
        touch($named, time() - 7200);

        (new DirectoryWriteProbe())->probe($directory);

        self::assertFileDoesNotExist($stale);
        self::assertFileExists($fresh);
        self::assertDirectoryExists($named);
    }

    /** Two probes at once never meet on a name, because the name carries the pid and random bytes. */
    public function testTwoProbesOfOneDirectoryDoNotCollide(): void
    {
        $directory = $this->createTemporaryDirectory('probe');
        $probe = new DirectoryWriteProbe();

        self::assertTrue($probe->probe($directory)->isWritable());
        self::assertTrue($probe->probe($directory)->isWritable());
    }

    /**
     * A missing directory is its own answer, not a refusal.
     *
     * The fix differs. A directory that is not there is created or pointed elsewhere, and one
     * that refuses a write is a permissions problem, so reporting the first as the second
     * sends the reader to the wrong place.
     */
    public function testAMissingDirectoryProbesMissing(): void
    {
        $result = (new DirectoryWriteProbe())->probe($this->createTemporaryDirectory('probe') . '/not-there');

        self::assertSame(WriteProbeStatus::Missing, $result->status);
        self::assertFalse($result->isWritable());
    }

    /**
     * A folder Windows keeps this account out of reads as missing to PHP. The probe records a
     * refusal instead, because the fix is a permission rather than a mount.
     */
    public function testAFolderWindowsRefusesProbesNotWritableWithTheReason(): void
    {
        $refused = $this->createTemporaryDirectory('probe') . '/refused';
        $probe = new class ($refused) extends DirectoryWriteProbe {
            public function __construct(private readonly string $refused) {}

            #[\Override]
            public function refusesAccess(string $directory): bool
            {
                return $directory === $this->refused;
            }
        };

        $result = $probe->probe($refused);

        self::assertSame(WriteProbeStatus::NotWritable, $result->status);
        self::assertSame(DirectoryWriteProbe::REFUSED_DETAIL, $result->detail);
        self::assertSame(WriteProbeStatus::Missing, $probe->probe($refused . '-other')->status);
    }

    /** An empty path is nothing to probe, and answering Writable for it would be a lie. */
    public function testAnEmptyPathProbesMissing(): void
    {
        self::assertSame(WriteProbeStatus::Missing, (new DirectoryWriteProbe())->probe('')->status);
    }

    /** A file where a directory should be is not writable, and is reported as missing rather than refused. */
    public function testAFileInPlaceOfADirectoryProbesMissing(): void
    {
        $path = $this->createTemporaryDirectory('probe') . '/a-file';
        file_put_contents($path, 'not a directory');

        self::assertSame(WriteProbeStatus::Missing, (new DirectoryWriteProbe())->probe($path)->status);
    }

    /**
     * The measurement this whole feature turns on, against a directory the operating system
     * really does refuse.
     */
    public function testAnUnwritableDirectoryProbesNotWritable(): void
    {
        $directory = $this->makeUnwritableDirectory();

        $result = (new DirectoryWriteProbe())->probe($directory);

        self::assertSame(WriteProbeStatus::NotWritable, $result->status);
        self::assertFalse($result->isWritable());
        self::assertNotSame('', $result->detail, "The operating system's own reason is the useful half.");
    }

    /**
     * A filesystem that takes bytes and gives different ones back is refused rather than
     * accepted.
     *
     * It is provoked through the one seam on the class, because no lever on a healthy
     * development host produces it. It is a real shape on a badly locked network mount, and
     * it is the reason the probe reads back at all rather than trusting a successful write.
     */
    public function testBytesThatComeBackWrongAreNotWritable(): void
    {
        $probe = new class extends DirectoryWriteProbe {
            protected function readBack(string $path): string
            {
                return 'something else entirely';
            }
        };

        $result = $probe->probe($this->createTemporaryDirectory('probe'));

        self::assertSame(WriteProbeStatus::NotWritable, $result->status);
        self::assertSame('wrote and read different bytes', $result->detail);
    }

    /**
     * Asked for ownership, a file another uid owns is NotOwned, as on a squashed NFS export,
     * and a probe that does not ask stays Writable on the same directory.
     */
    public function testAFileAnotherAccountOwnsIsNotOwnedOnlyWhenOwnershipIsAsked(): void
    {
        $probe = new class extends DirectoryWriteProbe {
            protected function foreignOwner(string $path): int
            {
                return 1500;
            }
        };
        $directory = $this->createTemporaryDirectory('probe');

        $owned = $probe->probe($directory, requireOwnership: true);
        self::assertSame(WriteProbeStatus::NotOwned, $owned->status);
        self::assertFalse($owned->isWritable());
        self::assertStringStartsWith('a file Tabularr creates there belongs to uid 1500, and Tabularr runs as uid ', $owned->detail);
        self::assertSame([], glob($directory . '/.*probe*') ?: [], 'The probe file is removed either way.');

        self::assertSame(WriteProbeStatus::Writable, $probe->probe($directory)->status);
    }

    /** A file this process owns, which is every file on a healthy host, is not foreign. */
    public function testThisProcesssOwnFileIsNotForeign(): void
    {
        $file = $this->createTemporaryDirectory('probe') . '/own';
        file_put_contents($file, '');

        self::assertNull(\App\Core\Files\ProcessOwner::foreignOwner($file));
        self::assertSame(
            WriteProbeStatus::Writable,
            (new DirectoryWriteProbe())->probe(dirname($file), requireOwnership: true)->status,
        );
    }

    /** A read-back that fails outright is refused too, and carries the reason it failed. */
    public function testAFileThatCannotBeReadBackIsNotWritable(): void
    {
        $probe = new class extends DirectoryWriteProbe {
            protected function readBack(string $path): string|false
            {
                return false;
            }
        };

        self::assertSame(
            WriteProbeStatus::NotWritable,
            $probe->probe($this->createTemporaryDirectory('probe'))->status,
        );
    }

    /**
     * A folder that takes the probe's file and refuses its delete is not writable, because every
     * task that replaces a file deletes one. A share that grants create and not delete does this.
     */
    public function testAFileThatStaysAfterItsDeleteIsNotWritable(): void
    {
        $directory = $this->createTemporaryDirectory('probe');
        $probe = new class extends DirectoryWriteProbe {
            protected function remove(string $path): bool
            {
                return !file_exists($path);
            }
        };

        $result = $probe->probe($directory, requireOwnership: true);

        self::assertSame(WriteProbeStatus::NotWritable, $result->status);
        self::assertFalse($result->isWritable());
        self::assertSame(DirectoryWriteProbe::UNDELETABLE_DETAIL, $result->detail);
        self::assertCount(1, glob($directory . '/.write-probe-*') ?: [], 'The refused delete left the file the probe wrote.');
    }

    /**
     * The hour-old file that answers is one this account wrote, which its name says. A file
     * another account or another computer left says nothing about this account's deletes,
     * because a share can let each account delete only its own files, and a Linux mount can show
     * every file as one owner.
     */
    public function testAnHourOldProbeFileAnotherAccountLeftDoesNotAnswerForThisOne(): void
    {
        $directory = $this->createTemporaryDirectory('probe');
        $others = [$directory . '/.write-probe-4242-0a1b2c3d', $directory . '/.write-probe-4242-0a1b2c3d-00000000'];
        foreach ($others as $other) {
            file_put_contents($other, '');
            touch($other, time() - 7200);
        }
        $probe = new class extends DirectoryWriteProbe {
            /** @var list<string> */
            public array $refused = [];

            protected function remove(string $path): bool
            {
                return in_array(basename($path), $this->refused, true) ? false : parent::remove($path);
            }
        };
        $probe->refused = array_map(basename(...), $others);

        $result = $probe->probe($directory);

        self::assertSame(WriteProbeStatus::Writable, $result->status, (string) $result->detail);
        self::assertSame(
            ['.write-probe-4242-0a1b2c3d', '.write-probe-4242-0a1b2c3d-00000000'],
            array_map(basename(...), glob($directory . '/.write-probe-*') ?: []),
            'Only the files of the other account stay.',
        );
    }

    /**
     * The file this account left and could not delete answers once it is an hour old, without
     * a new file, so a recheck every 10 minutes does not fill the folder with them.
     */
    public function testThisAccountsOwnHourOldFileAnswersWithoutANewFile(): void
    {
        $directory = $this->createTemporaryDirectory('probe');
        $probe = new class extends DirectoryWriteProbe {
            protected function remove(string $path): bool
            {
                return !file_exists($path);
            }
        };
        self::assertTrue($probe->probe($directory)->refusesDelete());
        $left = glob($directory . '/.write-probe-*') ?: [];
        self::assertCount(1, $left);
        touch($left[0], time() - 7200);

        $result = $probe->probe($directory);

        self::assertTrue($result->refusesDelete());
        self::assertSame($left, glob($directory . '/.write-probe-*') ?: [], 'No new probe file was written.');
    }

    /**
     * A delete that another program delays for a moment, as an indexer or a virus scanner that
     * holds a new file open does, is not a refusal, so the folder stays writable.
     */
    public function testADeleteRefusedOnceAndAllowedOnTheNextTryIsWritable(): void
    {
        $directory = $this->createTemporaryDirectory('probe');
        $probe = new class extends DirectoryWriteProbe {
            public int $tries = 0;

            protected function remove(string $path): bool
            {
                return ++$this->tries > 1 && parent::remove($path);
            }
        };

        $result = $probe->probe($directory);

        self::assertSame(WriteProbeStatus::Writable, $result->status, (string) $result->detail);
        self::assertSame([], glob($directory . '/.write-probe-*') ?: []);
    }

    /**
     * A folder that took the file and failed a later step still takes new files, which is what
     * the tool path check asks about, and so does a folder that refuses the delete.
     */
    public function testEveryAnswerSaysWhetherTheFolderTookANewFile(): void
    {
        $directory = $this->createTemporaryDirectory('probe');
        $unreadable = new class extends DirectoryWriteProbe {
            protected function readBack(string $path): string|false
            {
                return false;
            }
        };
        $undeletable = new class extends DirectoryWriteProbe {
            protected function remove(string $path): bool
            {
                return !file_exists($path);
            }
        };

        self::assertTrue((new DirectoryWriteProbe())->probe($directory)->takesNewFiles());
        self::assertTrue($unreadable->probe($directory)->takesNewFiles());
        self::assertTrue($undeletable->probe($directory)->takesNewFiles());
        self::assertFalse((new DirectoryWriteProbe())->probe($directory . '/missing')->takesNewFiles());
        self::assertFalse(WriteProbeResult::notWritable('Permission denied', 1)->takesNewFiles());
    }

    /** Once the folder allows deletes again, the hour-old file goes and the folder is writable. */
    public function testAnHourOldProbeFileThatDeletesLeavesTheFolderWritable(): void
    {
        $directory = $this->createTemporaryDirectory('probe');
        $stale = $directory . '/.write-probe-4242-0a1b2c3d';
        file_put_contents($stale, '');
        touch($stale, time() - 7200);

        $result = (new DirectoryWriteProbe())->probe($directory);

        self::assertSame(WriteProbeStatus::Writable, $result->status);
        self::assertSame([], glob($directory . '/.write-probe-*') ?: []);
    }

    /** A step that failed keeps its own reason when its file also refuses the delete. */
    public function testAFailedStepKeepsItsReasonWhenTheDeleteIsRefusedToo(): void
    {
        $probe = new class extends DirectoryWriteProbe {
            protected function readBack(string $path): string
            {
                return 'something else entirely';
            }

            protected function remove(string $path): bool
            {
                return !file_exists($path);
            }
        };

        $result = $probe->probe($this->createTemporaryDirectory('probe'));

        self::assertSame(WriteProbeStatus::NotWritable, $result->status);
        self::assertSame('wrote and read different bytes', $result->detail);
    }

    /**
     * A directory this platform refuses writes into, or a skip naming the lever that did not
     * work.
     *
     * The assertion on the precondition is the point. Both levers are tried, and the test
     * proceeds only once a plain `fopen` into the directory has actually been refused.
     */
    private function makeUnwritableDirectory(): string
    {
        $directory = $this->createTemporaryDirectory('probe-denied');

        if (DIRECTORY_SEPARATOR === '\\') {
            // icacls is how a Windows directory is made unwritable. chmod() sets the
            // read-only attribute there, which governs files and not directories, so the
            // POSIX lever below does nothing on this host.
            $account = getenv('USERNAME');
            if (!is_string($account) || $account === '') {
                self::markTestSkipped('No USERNAME to deny, so no unwritable directory can be built here.');
            }
            exec(
                'icacls ' . escapeshellarg($directory) . ' /deny ' . escapeshellarg($account . ':(WD,AD)') . ' 2>&1',
                $output,
                $exitCode,
            );
            if ($exitCode !== 0) {
                self::markTestSkipped('icacls could not deny writes here: ' . implode(' ', $output));
            }
        } else {
            chmod($directory, 0555);
        }

        $handle = @fopen($directory . DIRECTORY_SEPARATOR . 'canary', 'wb');
        if ($handle !== false) {
            fclose($handle);
            $this->restoreWritability($directory);
            self::markTestSkipped('This platform still allowed a write, so there is nothing to measure.');
        }

        $this->deniedDirectory = $directory;

        return $directory;
    }

    /** The directory this test denied, so the teardown can give it back. */
    private ?string $deniedDirectory = null;

    protected function tearDown(): void
    {
        if ($this->deniedDirectory !== null) {
            $this->restoreWritability($this->deniedDirectory);
            $this->deniedDirectory = null;
        }

        parent::tearDown();
    }

    /**
     * Gives the directory back, so the temporary-directory cleanup can remove it.
     *
     * Without this the deny ACE outlives the test and the directory is left on disk, which
     * the leak report would report on every later run.
     */
    private function restoreWritability(string $directory): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $account = getenv('USERNAME');
            if (is_string($account) && $account !== '') {
                exec('icacls ' . escapeshellarg($directory) . ' /remove:d ' . escapeshellarg($account) . ' 2>&1');
            }

            return;
        }

        chmod($directory, 0755);
    }
}
