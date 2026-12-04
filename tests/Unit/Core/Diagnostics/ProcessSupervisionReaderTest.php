<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\ProcessSupervisionReader;
use App\Core\Lifecycle\LifecycleSupervision;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Reading the owning systemd unit out of a cgroup file.
 *
 * The case this exists for is a real one: a scheduler found in `ssh.service` had
 * outlived every `systemctl restart` of the app, because a detached process inherits
 * the cgroup of whoever spawned it and never leaves. Distinguishing that from the
 * app's own service is the entire job.
 */
final class ProcessSupervisionReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;
    public function testAnEmptyCgroupConsultsTheSupervisorMarker(): void
    {
        $previous = getenv(LifecycleSupervision::SUPERVISED_ENV);
        try {
            putenv(LifecycleSupervision::SUPERVISED_ENV . '=1');
            self::assertSame('supervised', $this->readerFor(" \t\n")->owningUnit());
            putenv(LifecycleSupervision::SUPERVISED_ENV . '=   ');
            self::assertSame('unknown', $this->readerFor('')->owningUnit());
        } finally {
            putenv(LifecycleSupervision::SUPERVISED_ENV . ($previous === false ? '' : '=' . $previous));
        }
    }

    public function testWhitespaceAfterTheUnitDoesNotBecomePartOfItsName(): void
    {
        self::assertSame('scripts.service', $this->readerFor(" 0::/system.slice/scripts.service \t\n")->owningUnit());
    }

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        $this->tempFiles = [];
    }

    private function readerFor(string $contents): ProcessSupervisionReader
    {
        $path = $this->createTemporaryFile('cgroup', 'cgroup.tmp');
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return new ProcessSupervisionReader($path);
    }

    public function testItReadsTheUnitFromACgroupV2File(): void
    {
        $reader = $this->readerFor("0::/system.slice/scripts.service\n");

        self::assertSame('scripts.service', $reader->owningUnit());
    }

    public function testItNamesTheSessionServiceForAProcessSpawnedOverSsh(): void
    {
        // The exact reading taken from production on 2026-07-27. A scheduler here
        // survives `systemctl restart scripts` indefinitely.
        $reader = $this->readerFor("0::/system.slice/ssh.service\n");

        self::assertSame('ssh.service', $reader->owningUnit());
    }

    public function testItReadsTheUnitFromACgroupV1File(): void
    {
        $reader = $this->readerFor(
            "12:pids:/system.slice/scripts.service\n"
            . "3:memory:/system.slice/scripts.service\n"
            . "0::/system.slice/scripts.service\n",
        );

        self::assertSame('scripts.service', $reader->owningUnit());
    }

    public function testANestedScopeNamesTheInnermostOwner(): void
    {
        // A restart of the outer service still kills this, but the scope is the
        // precise owner and the more useful thing to print.
        $reader = $this->readerFor("0::/system.slice/scripts.service/run-1234.scope\n");

        self::assertSame('run-1234.scope', $reader->owningUnit());
    }

    public function testAMissingCgroupFileIsUnknownRatherThanAGuess(): void
    {
        // Windows, macOS, a container with procfs hidden. Reporting a plausible-looking
        // unit here would be worse than admitting ignorance, because the whole point of
        // the field is to be trusted when it disagrees with expectations.
        $reader = new ProcessSupervisionReader(sys_get_temp_dir() . '/definitely-not-a-cgroup-file');

        self::assertSame(ProcessSupervisionReader::UNKNOWN_UNIT, $reader->owningUnit());
    }

    public function testAnEmptyOrUnitlessCgroupIsUnknown(): void
    {
        self::assertSame(ProcessSupervisionReader::UNKNOWN_UNIT, $this->readerFor('')->owningUnit());
        self::assertSame(ProcessSupervisionReader::UNKNOWN_UNIT, $this->readerFor("0::/\n")->owningUnit());
        self::assertSame(ProcessSupervisionReader::UNKNOWN_UNIT, $this->readerFor("0::/user.slice\n")->owningUnit());
    }

    /**
     * A cgroup file holding nothing but a newline is an unreadable cgroup, not a unit
     * called "".
     *
     * That is what the file looks like on a host with cgroups mounted and this process
     * outside any unit, and the whole-file check has to see through the whitespace: an
     * emptiness test that only recognized the zero-length string would fall through to
     * the per-line scan, find no `.service` segment, and answer "unknown", which is the
     * same word, reached without ever consulting the supervisor marker that would have
     * answered properly.
     */
    public function testACgroupFileOfNothingButWhitespaceIsNotAUnit(): void
    {
        $reader = $this->readerFor("\n\n");

        self::assertSame('unknown', $reader->owningUnit());
    }

    public function testTheSessionUnitsAProcessMustNotBeLongLivedUnderAreRecognized(): void
    {
        foreach ([
            '0::/system.slice/ssh.service',
            '0::/system.slice/sshd.service',
            '0::/user.slice/user-1000.slice/user@1000.service',
            '0::/user.slice/user-1000.slice/session-42.scope',
        ] as $cgroup) {
            self::assertTrue(
                $this->readerFor($cgroup . "\n")->isInteractiveSession(),
                $cgroup . ' should be recognized as a login session.',
            );
        }
    }

    public function testAServiceManagedProcessIsNotFlagged(): void
    {
        // Crying wolf on every normal start would train the warning out of existence,
        // so the match has to be narrow.
        foreach ([
            '0::/system.slice/scripts.service',
            '0::/system.slice/scripts.service/run-9.scope',
            '0::/system.slice/php-fpm.service',
        ] as $cgroup) {
            self::assertFalse(
                $this->readerFor($cgroup . "\n")->isInteractiveSession(),
                $cgroup . ' is service-managed and must not be flagged.',
            );
        }
    }

    public function testAnUnreadableCgroupIsNotFlaggedAsASession(): void
    {
        // Every non-Linux run lands here. "I could not tell" must never be reported as
        // "you have a ghost process".
        $reader = new ProcessSupervisionReader(sys_get_temp_dir() . '/definitely-not-a-cgroup-file');

        self::assertFalse($reader->isInteractiveSession());
    }

    //  Off Linux: the supervisor's marker stands in for the cgroup

    /**
     * With no cgroup, `unit=unknown` was all the scheduler's startup line could say. On
     * Windows, always, which is precisely where the same ghost-process failure is
     * possible and nothing could report it. The supervisor exports its marker before
     * launching, and detached children inherit it, so its presence distinguishes
     * "spawned by the supervised app" from "started by hand".
     */
    public function testAMarkedProcessWithNoCgroupReportsItselfSupervised(): void
    {
        $missing = sys_get_temp_dir() . '/definitely-not-a-cgroup-file';
        $previous = getenv(LifecycleSupervision::SUPERVISED_ENV);

        try {
            putenv(LifecycleSupervision::SUPERVISED_ENV . '=1');
            self::assertSame(
                ProcessSupervisionReader::SUPERVISED_UNIT,
                (new ProcessSupervisionReader($missing))->owningUnit(),
            );

            putenv(LifecycleSupervision::SUPERVISED_ENV);
            self::assertSame(
                ProcessSupervisionReader::UNKNOWN_UNIT,
                (new ProcessSupervisionReader($missing))->owningUnit(),
                'Without the marker the honest answer is still "unknown", not a guess.',
            );
        } finally {
            if (is_string($previous)) {
                putenv(LifecycleSupervision::SUPERVISED_ENV . '=' . $previous);
            } else {
                putenv(LifecycleSupervision::SUPERVISED_ENV);
            }
        }
    }

    /**
     * A real cgroup still wins.
     *
     * The marker says who launched the process; the cgroup says what a `systemctl
     * restart` would actually kill, and only the second one answers the question this
     * class exists for. Letting the marker override it would hide exactly the ghost the
     * Linux path is there to catch. A hand-started scheduler under a supervised app.
     */
    public function testTheCgroupStillWinsWhenBothAreAvailable(): void
    {
        $previous = getenv(LifecycleSupervision::SUPERVISED_ENV);

        try {
            putenv(LifecycleSupervision::SUPERVISED_ENV . '=1');
            $reader = $this->readerFor("0::/system.slice/ssh.service\n");

            self::assertSame('ssh.service', $reader->owningUnit());
            self::assertTrue($reader->isInteractiveSession());
        } finally {
            if (is_string($previous)) {
                putenv(LifecycleSupervision::SUPERVISED_ENV . '=' . $previous);
            } else {
                putenv(LifecycleSupervision::SUPERVISED_ENV);
            }
        }
    }
}
