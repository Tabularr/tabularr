<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Lifecycle\InstallShape;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\MappedDrive;
use App\Core\Utils\PathReachability;
use App\Core\Utils\PathState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The mount table and the platform are arguments to {@see PathReachability::describe()},
 * so every branch is pinned here rather than frozen to whatever the development host
 * happens to have mounted. The branch that matters most is one no PHPUnit process can
 * enter: a service logon session, where the drive is simply absent.
 */
final class PathReachabilityTest extends TestCase
{
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    /**
     * A probe that answers true for the listed directories and records everything it was
     * asked about.
     *
     * @param list<string> $existing
     * @param list<string> $asked Receives, in order, every path the rule probed.
     * @return \Closure(string): bool
     */
    private function probe(array $existing, array &$asked): \Closure
    {
        return static function (string $candidate) use ($existing, &$asked): bool {
            $asked[] = $candidate;

            return in_array($candidate, $existing, true);
        };
    }

    public function testAMappedDriveThatThisProcessCannotSeeIsNamedAsTheWholeProblem(): void
    {
        $asked = [];
        $explanation = PathReachability::describe('Z:/Videos/Anime', $this->probe([], $asked), true);

        self::assertStringContainsString('Drive Z:', $explanation);
        self::assertStringContainsString('login session', $explanation);
        self::assertStringContainsString('\\\\server\\share\\folder', $explanation);
    }

    public function testABackslashSpelledDrivePathIsNormalizedBeforeItIsClassified(): void
    {
        $asked = [];
        $explanation = PathReachability::describe('Z:\\Videos\\Anime', $this->probe([], $asked), true);

        self::assertStringContainsString('Drive Z:', $explanation);
    }

    /** The drive letter is reported the way Windows writes it, not the way it was typed. */
    public function testTheDriveLetterIsUppercasedInTheMessage(): void
    {
        $asked = [];
        $explanation = PathReachability::describe('z:/videos', $this->probe([], $asked), true);

        self::assertStringContainsString('Drive Z:', $explanation);
        self::assertStringNotContainsString('Drive z:', $explanation);
    }

    /**
     *  `is_dir('Z:')` asks about the *current directory on drive Z*, which answers false
     * for a drive that is mounted perfectly well. The trailing slash is what makes the
     * probe mean "the drive root", and getting it wrong would blame a mapped drive for
     * every missing folder on a local disk.
     */
    public function testTheDriveRootIsProbedWithATrailingSlash(): void
    {
        $asked = [];
        PathReachability::describe('Z:/Videos/Anime', $this->probe([], $asked), true);

        self::assertSame(['Z:/'], $asked);
    }

    public function testAVisibleDriveWithAMissingFolderGetsNoExtraExplanation(): void
    {
        $asked = [];
        $explanation = PathReachability::describe('F:/Youtube/Gone', $this->probe(['F:/'], $asked), true);

        self::assertSame('', $explanation);
    }

    public function testTheDriveRootItselfIsClassifiedLikeAnyPathOnIt(): void
    {
        $asked = [];
        $explanation = PathReachability::describe('Z:\\', $this->probe([], $asked), true);

        self::assertStringContainsString('Drive Z:', $explanation);
    }

    public function testAnUnreachableShareIsReportedAsTheShareNotTheFolder(): void
    {
        $asked = [];
        $explanation = PathReachability::describe('//nas/media/Anime', $this->probe([], $asked), true);

        self::assertStringContainsString('\\\\nas\\media', $explanation);
        // describe() carries no install shape, so it names no Windows service.
        self::assertStringNotContainsString('Windows service', $explanation);
        self::assertStringNotContainsString('Anime', $explanation);
    }

    public function testARawUncSpellingReachesTheSameVerdict(): void
    {
        $asked = [];
        $explanation = PathReachability::describe('\\\\nas\\media\\Anime', $this->probe([], $asked), true);

        self::assertStringContainsString('\\\\nas\\media', $explanation);
    }

    public function testAReachableShareWithAMissingFolderGetsNoExtraExplanation(): void
    {
        $asked = [];
        $explanation = PathReachability::describe('//nas/media/Gone', $this->probe(['//nas/media'], $asked), true);

        self::assertSame('', $explanation);
    }

    /**
     * Every probe costs a network timeout on a share that is down, so the rule must ask
     * about the share root and nothing else. Never re-probing the path the caller has
     * already found unopenable.
     */
    public function testOnlyTheShareRootIsEverProbed(): void
    {
        $asked = [];
        PathReachability::describe('//nas/media/Anime/Season 1', $this->probe([], $asked), true);

        self::assertSame(['//nas/media'], $asked);
    }

    public function testAPosixPathOnWindowsIsLeftUnexplained(): void
    {
        $asked = [];
        $explanation = PathReachability::describe('/mnt/media/Anime', $this->probe([], $asked), true);

        self::assertSame('', $explanation);
        self::assertSame([], $asked);
    }

    /**
     *  A Windows spelling on a POSIX host is explained as what it means HERE.
     *
     * This used to assert `''`, on the reasoning that `Z:/Videos` is a relative path in a
     * directory called `Z:` on Linux and `//nas/media` an ordinary absolute one, so
     * calling either a mount would be fiction. The premise is right and the conclusion
     * was wrong: saying nothing is also a claim, and the situation is real. A settings
     * bundle carries library paths between platforms, and the Debian VM ran a config.json
     * written on Windows, every path of which the scan reported as "not on disk". That is
     * true and useless. `Z:` is not a missing drive there; it is not a drive at all, and
     * no amount of mounting will make it one.
     *
     * Neither message guesses at intent. Both state what the path resolves to on this
     * machine, which is the fact that makes the config look wrong to the person who
     * wrote it.
     */
    #[DataProvider('windowsSpellings')]
    public function testAWindowsSpellingOffWindowsIsExplainedAsWhatItMeansHere(string $path, string $expected): void
    {
        $asked = [];

        self::assertStringContainsString($expected, PathReachability::describe($path, $this->probe([], $asked), false));
        // Still no probing: both answers are decided by the shape of the path alone, so
        // the share that is down costs nothing here either.
        self::assertSame([], $asked);
    }

    /** @return array<string, array{string, string}> */
    public static function windowsSpellings(): array
    {
        return [
            'drive letter' => ['Z:/Videos/Anime', 'Z: is a drive letter, and this machine is not Windows'],
            'unc share'    => ['//nas/media/Anime', 'names the local folder /nas/media'],
        ];
    }

    /**
     * A path with no Windows spelling about it gets nothing from the platform rule. The
     * ordinary POSIX case, left for the filesystem diagnosis to answer.
     */
    public function testAnOrdinaryPosixPathIsLeftToTheFilesystemDiagnosis(): void
    {
        $asked = [];

        self::assertSame('', PathReachability::describe('/mnt/media/Anime', $this->probe([], $asked), false));
        self::assertSame([], $asked);
    }

    //  classify(): the same rule, plus what the registry knows
    //
    // describe() above is classify() with the resolver switched off, which is why those
    // cases still read as they did. These pin the three endings a drive letter can have
    // once the machine can be asked what the letter was supposed to mean.

    /**
     * A resolver that answers with one mapping for any path, or with nothing.
     *
     * @return \Closure(string): ?MappedDrive
     */
    private function resolver(?MappedDrive $mapping): \Closure
    {
        return static fn(string $path): ?MappedDrive => $mapping;
    }

    /**
     *  The good ending: a session-bound letter whose share is open from here. The
     * message names the real target and the verdict carries the path that would work,
     * which is what the settings dialog turns into a one-click fix.
     */
    public function testAMappedDriveWhoseShareIsReachableOffersThatShareAsTheFix(): void
    {
        $asked = [];
        $verdict = PathReachability::classify(
            'Z:/Videos/Anime',
            $this->probe(['//192.168.1.4/downloads'], $asked),
            $this->resolver(new MappedDrive('Z:', '\\\\192.168.1.4\\downloads', 'Microsoft Windows Network')),
            true,
        );

        self::assertTrue($verdict->hasSuggestion());
        self::assertSame('\\\\192.168.1.4\\downloads\\Videos\\Anime', $verdict->suggestion);
        self::assertStringContainsString('\\\\192.168.1.4\\downloads', $verdict->message);
        self::assertStringContainsString('Use the network path instead', $verdict->message);
    }

    /**
     *  The RaiDrive ending. Nothing records the letter, so there is no path to offer.
     * and offering one would be worse than useless, since a virtual drive's own UNC name
     * is exactly as session-bound as the letter was.
     */
    public function testAnUnresolvableDriveKeepsTheAdviceAndOffersNoPath(): void
    {
        $asked = [];
        $verdict = PathReachability::classify(
            'Z:/Videos/Anime',
            $this->probe([], $asked),
            $this->resolver(null),
            true,
        );

        self::assertFalse($verdict->hasSuggestion());
        self::assertSame('', $verdict->suggestion);
        self::assertStringContainsString('Drive Z:', $verdict->message);
        self::assertStringContainsString('login session', $verdict->message);
    }

    /**
     * The letter resolves but the share is down: name the host, which is the one fact
     * the user needs and "drive Z: is invisible" never gave them. And offer nothing,
     * because the suggestion would fail exactly as the typed path did.
     */
    public function testAMappedDriveWhoseShareIsAlsoUnreachableNamesItWithoutOfferingIt(): void
    {
        $asked = [];
        $verdict = PathReachability::classify(
            'Z:/Videos/Anime',
            $this->probe([], $asked),
            $this->resolver(new MappedDrive('Z:', '\\\\nas-01\\media', 'Microsoft Windows Network')),
            true,
            \App\Core\Lifecycle\InstallShape::Service,
        );

        self::assertFalse($verdict->hasSuggestion());
        self::assertStringContainsString('\\\\nas-01\\media', $verdict->message);
        self::assertStringContainsString('built-in Windows account', $verdict->message);
    }

    /**
     * Only the share ROOT is probed, never the rewritten path. A share that is down
     * costs a network timeout per probe, and the deep path would add a second one to
     * answer a question the root already settled.
     */
    public function testTheShareRootIsProbedButTheRewrittenPathNeverIs(): void
    {
        $asked = [];
        PathReachability::classify(
            'Z:/Videos/Anime',
            $this->probe(['//192.168.1.4/downloads'], $asked),
            $this->resolver(new MappedDrive('Z:', '\\\\192.168.1.4\\downloads', 'Microsoft Windows Network')),
            true,
        );

        self::assertSame(['Z:/', '//192.168.1.4/downloads'], $asked);
    }

    /**
     * A visible drive is settled by the filesystem alone. Resolving it would spawn
     * `reg.exe` to answer a question nobody asked. This is the ordinary case on every
     * healthy install, and it must stay free.
     */
    public function testAVisibleDriveIsNeverResolved(): void
    {
        $asked = [];
        $resolved = false;
        $verdict = PathReachability::classify(
            'F:/Youtube/Gone',
            $this->probe(['F:/'], $asked),
            static function (string $path) use (&$resolved): ?MappedDrive {
                $resolved = true;

                return null;
            },
            true,
        );

        self::assertSame('', $verdict->message);
        self::assertFalse($resolved);
    }

    /** An unreachable UNC path has no letter to resolve, so the registry is left alone. */
    public function testAnUnreachableShareIsNeverResolved(): void
    {
        $asked = [];
        $resolved = false;
        $verdict = PathReachability::classify(
            '//nas/media/Anime',
            $this->probe([], $asked),
            static function (string $path) use (&$resolved): ?MappedDrive {
                $resolved = true;

                return null;
            },
            true,
        );

        self::assertStringContainsString('\\\\nas\\media', $verdict->message);
        self::assertFalse($resolved);
    }

    //  diagnose(): what the filesystem says when no platform rule applies
    //
    // `is_dir() === false` is one answer to four different situations, and they need four
    // unrelated fixes: rename the folder, point at a folder rather than a file, fix
    // permissions, mount the drive. The app could always tell them apart and never asked.

    /**
     * A probe with a fixed answer per path; anything unlisted is Missing.
     *
     * Pinned rather than real because the interesting states cannot be arranged portably
     * from a test. An unreadable directory needs a non-root user and a filesystem that
     * enforces it, and CI is neither reliably.
     *
     * @param array<string, PathState> $states
     * @return \Closure(string): PathState
     */
    private function states(array $states): \Closure
    {
        return static fn(string $path): PathState => $states[$path] ?? PathState::Missing;
    }

    public function testAPathThatIsAFileSaysSo(): void
    {
        $message = PathReachability::diagnose('/mnt/media/movie.mkv', $this->states([
            '/mnt/media/movie.mkv' => PathState::File,
        ]));

        self::assertStringContainsString('is a file, not a folder', $message);
    }

    public function testADirectoryTheProcessMayNotReadSaysSo(): void
    {
        $message = PathReachability::diagnose('/mnt/media/Movies', $this->states([
            '/mnt/media/Movies' => PathState::UnreadableDirectory,
        ]));

        self::assertStringContainsString('not allowed to read it', $message);
        self::assertStringContainsString('which account', $message);
    }

    /**
     * On the Windows service a local folder that refuses the app names Setup, because PHP cannot
     * tell whether such a folder exists and Setup's grant is the fix either way.
     */
    public function testAFolderThatRefusesTheServiceNamesSetup(): void
    {
        $message = PathReachability::diagnose('C:/Users/owner/Videos/Movies', $this->states([
            'C:/Users/owner/Videos/Movies' => PathState::UnreadableDirectory,
        ]), shape: InstallShape::Service);

        self::assertStringStartsWith('Windows does not let Tabularr open this folder or a folder above it.', $message);
        self::assertStringContainsString('Run Setup again', $message);
    }

    /** A share that refuses the service keeps the general advice, because Setup grants nothing there. */
    public function testAShareThatRefusesTheServiceKeepsTheGeneralAdvice(): void
    {
        $message = PathReachability::diagnose('/mnt/media/Movies', $this->states([
            '/mnt/media/Movies' => PathState::UnreadableDirectory,
        ]), shape: InstallShape::Service);

        self::assertStringNotContainsString('Setup', $message);
        self::assertStringContainsString('which account', $message);
    }

    /**
     * Windows answers error 5 to an account it keeps out, where PHP's own checks say the folder
     * is not there. These are the messages measured as NetworkService on Windows 11.
     */
    public function testOnlyAnAccessDeniedOpenCountsAsARefusal(): void
    {
        self::assertTrue(PathReachability::isAccessDeniedMessage(
            'FilesystemIterator::__construct(C:\\Users\\lab\\Videos\\S53Lib): Access is deni (code: 5)',
        ));
        self::assertFalse(PathReachability::isAccessDeniedMessage(
            'FilesystemIterator::__construct(C:\\Media\\S53Missing): The system cannot find the file specifi (code: 2)',
        ));
        self::assertFalse(PathReachability::isAccessDeniedMessage(
            'FilesystemIterator::__construct(Q:\\S53): The system cannot find the path specifi (code: 3)',
        ));
        self::assertFalse(PathReachability::isAccessDeniedMessage('opendir(/srv): Permission denied (code: 50)'));
    }

    /** Only a local Windows folder is asked, so a share or another platform never waits on a listing. */
    public function testARefusalIsOnlyAskedOfALocalWindowsFolder(): void
    {
        $missing = $this->createTemporaryDirectory('refusal') . '/gone';

        self::assertFalse(PathReachability::refusesAccess('C:/Users/owner/Videos', HostPlatform::Linux));
        self::assertFalse(PathReachability::refusesAccess('\\\\nas\\media', HostPlatform::Windows));
        self::assertFalse(PathReachability::refusesAccess('/mnt/media', HostPlatform::Windows));
        self::assertFalse(PathReachability::refusesAccess($missing), 'A folder that is not there is not a refusal.');
        self::assertFalse(PathReachability::refusesAccess(dirname($missing)), 'A folder that opens is not a refusal.');
    }

    /**
     * The parent existing is the difference between a typo and a dead mount, and it is
     * the whole reason the walk goes upwards rather than stopping at the first `false`.
     */
    public function testAMissingFolderUnderAnExistingParentIsANameProblem(): void
    {
        $message = PathReachability::diagnose('/mnt/media/Movei', $this->states([
            '/mnt/media' => PathState::Directory,
            '/mnt'       => PathState::Directory,
            '/'          => PathState::Directory,
        ]));

        self::assertStringContainsString('the folder above it (/mnt/media) does', $message);
        self::assertStringContainsString('Check the name', $message);
    }

    /**
     *  The same shape, one permission bit different, and the opposite advice.
     *
     * A directory the app cannot traverse answers `is_dir()` with false for every child,
     * existing or not. So the walk finds the parent, sees it "exists", and the name branch
     * above blames a typo for an ownership problem. Measured for real: a container running
     * as a uid that owned none of the media (mode 0750, a share account's files. The
     * normal NAS state) reported *"probably renamed, moved, or misspelled"* about a folder
     * that was sitting right there, on the one screen an operator goes to when a scan finds
     * nothing.
     *
     * The two cases are indistinguishable from the child's own probe, which is exactly why
     * the parent's state is consulted rather than assumed.
     */
    public function testAMissingFolderUnderAnUnreadableParentIsAPermissionProblem(): void
    {
        $message = PathReachability::diagnose('/media/Movies', $this->states([
            '/media' => PathState::UnreadableDirectory,
            '/'      => PathState::Directory,
        ]));

        self::assertStringContainsString('not allowed to read /media', $message);
        self::assertStringContainsString('which account Tabularr runs as', $message);
        self::assertStringContainsString('PUID/PGID', $message);
        self::assertStringNotContainsString(
            'misspelled',
            $message,
            'The folder may well exist; an account that cannot traverse its parent has no '
            . 'way of knowing, and sending the operator to look for a typo is the one '
            . 'answer that is certainly unhelpful.',
        );
    }

    /**
     *  The same fault two levels down, which the first version of this fix did not cover.
     *
     * An unreadable directory hides its whole subtree, not just its immediate children: with
     * /media at mode 0750 and a library path of /media/Movies/Action, the PARENT
     * (/media/Movies) is itself unprobeable and answers Missing, so the upward walk runs
     * past it and stops at /media. A check written against the parent therefore fixed
     * exactly one depth. And a library path two or more levels inside a share, which is
     * the normal shape, still got told its drive was not mounted.
     *
     * Both depths have the same cause and the same fix, so both get the same sentence.
     */
    public function testAnUnreadableAncestorSeveralLevelsUpIsStillAPermissionProblem(): void
    {
        $message = PathReachability::diagnose('/media/Movies/Action', $this->states([
            '/media' => PathState::UnreadableDirectory,
            '/'      => PathState::Directory,
        ]));

        self::assertStringContainsString('not allowed to read /media', $message);
        self::assertStringContainsString('PUID/PGID', $message);
        self::assertStringNotContainsString(
            'not mounted here',
            $message,
            'A subtree hidden by one unreadable directory is not a missing mount, and the '
            . 'operator sent to check their mounts has been sent away from the fix.',
        );
        self::assertStringNotContainsString('misspelled', $message);
    }

    /** A whole subtree gone reads as storage, not as a name. */
    public function testAMissingSubtreeNamesTheDeepestPartThatExists(): void
    {
        $message = PathReachability::diagnose('/mnt/media/Movies/Anime', $this->states([
            '/mnt' => PathState::Directory,
            '/'    => PathState::Directory,
        ]));

        self::assertStringContainsString('deepest part of that path that does exist is /mnt', $message);
        self::assertStringContainsString('not mounted here', $message);
    }

    /** Nothing at all, not even the root. The storage itself is absent. */
    public function testAPathWithNoExistingPartAtAllSaysThat(): void
    {
        $message = PathReachability::diagnose('/mnt/media/Movies', $this->states([]));

        self::assertStringContainsString('No part of that path exists', $message);
    }

    /**
     * A path that opens after all gets nothing. The caller only asks about paths it has
     * already found unopenable, so this is a mount that came back between the two probes
     *. A race, not a fault, and inventing a sentence for it would be worse than silence.
     */
    public function testAPathThatOpensAfterAllIsNotExplained(): void
    {
        $message = PathReachability::diagnose('/mnt/media/Movies', $this->states([
            '/mnt/media/Movies' => PathState::Directory,
        ]));

        self::assertSame('', $message);
    }

    /** The walk stops at the root instead of running off the top of the path. */
    public function testTheWalkTerminatesAtTheRoot(): void
    {
        $asked = [];
        PathReachability::diagnose('/a/b/c', static function (string $path) use (&$asked): PathState {
            $asked[] = $path;

            return PathState::Missing;
        });

        self::assertSame(['/a/b/c', '/a/b', '/a', '/'], $asked);
    }

    //  blockingFolder(): the folder that refuses, above a file that does not stat

    /**
     * A refusal for permission names the deepest folder that exists, which is the one this
     * account cannot open.
     */
    public function testAPermissionRefusalNamesTheDeepestFolderThatExists(): void
    {
        $folder = PathReachability::blockingFolderFrom(
            '/media/Movies/Locked (2020)/Locked (2020).mkv',
            $this->states(['/media/Movies/Locked (2020)' => PathState::Directory, '/media/Movies' => PathState::Directory]),
            static fn(string $path): bool => true,
        );

        self::assertSame('/media/Movies/Locked (2020)', $folder);
    }

    /** A path that is missing, not refused, has no blocking folder, so it reads as gone. */
    public function testAMissingFileHasNoBlockingFolder(): void
    {
        self::assertNull(PathReachability::blockingFolderFrom(
            '/media/Movies/Gone.mkv',
            $this->states(['/media/Movies' => PathState::Directory]),
            static fn(string $path): bool => false,
        ));
    }

    /** Without the error, only a folder that cannot be read counts as refusing. */
    public function testWithoutTheErrorOnlyAnUnreadableFolderRefuses(): void
    {
        $unknown = static fn(string $path): ?bool => null;

        self::assertSame(
            ['/media/Locked', null],
            [
                PathReachability::blockingFolderFrom('/media/Locked/a.mkv', $this->states(['/media/Locked' => PathState::UnreadableDirectory]), $unknown),
                PathReachability::blockingFolderFrom('/media/Open/a.mkv', $this->states(['/media/Open' => PathState::Directory]), $unknown),
            ],
        );
    }

    /** On a real POSIX filesystem, a file in a folder of mode 000 is blocked by that folder. */
    public function testARealFolderOfModeZeroBlocksTheFilesInIt(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_geteuid') || posix_geteuid() === 0) {
            self::markTestSkipped('Needs POSIX permissions and an account that is not root; the lab runs this on Linux.');
        }
        $root = $this->createTemporaryDirectory('blocking-folder');
        mkdir($root . '/Locked', 0o777, true);
        file_put_contents($root . '/Locked/a.mkv', 'x');
        chmod($root . '/Locked', 0);
        try {
            self::assertSame([false, $root . '/Locked'], [is_file($root . '/Locked/a.mkv'), PathReachability::blockingFolder($root . '/Locked/a.mkv')]);
            self::assertNull(PathReachability::blockingFolder($root . '/missing.mkv'));
        } finally {
            chmod($root . '/Locked', 0o777);
        }
    }

    /**
     * The words of a lost share count only as what the system said, at the end of a message,
     * because a failure's message names its file, and a file or a folder can be called "Host is
     * down" or "Connection refused" itself.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function messagesReadForALostShare(): iterable
    {
        yield 'the words of the system alone' => ['Host is down', true];
        yield 'a write PHP reports with its errno' => ['write failed at offset 0 of /mnt/share/.tmp/a.mkv (fwrite(): Write of 3000 bytes failed with errno=112 Host is down)', true];
        yield 'an open PHP reports after the path' => ['could not open /mnt/share/.tmp/a.mkv for writing (fopen(/mnt/share/.tmp/a.mkv): Failed to open stream: No route to host)', true];
        yield 'a folder the system refused' => ['the system refused it: Stale file handle', true];
        yield 'Windows, with its code' => ['write failed at offset 0 of Z:/a.mkv (fwrite(): Write of 3000 bytes failed with errno=22 The specified network name is no longer available. (code: 64))', true];
        yield 'a file named for the words, on a disk that failed' => ['write failed at offset 0 of /media/Host is down (2020)/.tmp/Host is down.mkv (fwrite(): Write of 3000 bytes failed with errno=5 Input/output error)', false];
        yield 'a source named for the words, on a full disk' => ['read failed at offset 0 of /media/Connection refused/Connection refused.mkv (fread(): Read of 8192 bytes failed with errno=28 No space left on device)', false];
        yield 'a parent folder named for the words that refused the folder' => ['the system refused C:/media/No route to host/Season 01: Permission denied', false];
        yield 'a folder named for the Windows words' => ['the system refused C:/media/The network path was not found/Season 01: Permission denied', false];
        yield 'a local device Windows lost' => ['write failed at offset 0 of E:/a.mkv (fwrite(): Write of 3000 bytes failed with errno=22 The device is not ready. (code: 21))', false];
    }

    #[DataProvider('messagesReadForALostShare')]
    public function testOnlyTheSystemsOwnWordsSayThatAShareStoppedAnswering(string $message, bool $lostShare): void
    {
        self::assertSame($lostShare, PathReachability::isLostShareError($message));
    }
}
