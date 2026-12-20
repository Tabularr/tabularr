<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Lifecycle\InstallShape;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\MappedDrive;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use App\Core\Utils\PathState;
use App\Core\Utils\SettingsPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The sentences {@see PathReachability} exists to produce, asserted whole.
 *
 * Why a golden here, when the house rule says never to assert log text
 *
 * A log line is a byproduct; these strings are the product. This class performs no
 * operation and returns no data. It returns a sentence, and every caller
 * ({@see \App\Config\Loading\ConfigNormalizer}, {@see \App\Config\Loading\DirectoryValidator},
 * {@see \App\Web\Controllers\LibraryController::validatePath()},
 * {@see \App\Library\Scanner\ScanScopeResolver}) puts it in front of an operator as
 * the whole of the help they get. So the wording is the return value, and a test that
 * checks only a fragment of it is a test of part of the return value.
 *
 * {@see PathReachabilityTest} pins the *routing*, which branch a given mount table and
 * platform reach, and which paths get probed on the way. This file pins what each branch
 * then says. The two are separate because a fragment assertion is the right tool for
 * "this branch was taken" and the wrong one for "the operator was told what to do":
 * mutation testing over the original suite could delete
 *
 *  - "in UNC form: \\server\share\folder" from the invisible-drive advice,
 *  - "or check that the share is online" from both service account sentences,
 *  - "in a container, that is PUID/PGID or the user it was started with" from the
 *    unreadable-ancestor sentence. The one the 2026-09-01 container work added
 *    specifically so an operator would be pointed at two environment variables,
 *
 * with the whole suite green, because every one of those clauses sits past the fragment
 * the routing test looks for. 74 of this class's 81 surviving mutants were of that shape.
 *
 * The interpolation order matters as much as the clauses. `Concat` swaps two operands of
 * a `.`, so `'Drive ' . $drive . ' is ' . $share` can become a sentence that names the
 * share where the drive belongs. Still containing every substring a fragment assertion
 * looks for, and telling the operator to go and fix the wrong thing.
 *
 *  Deliberately brittle. Rewording one of these means editing the expectation here, and
 * that edit is the review: it is the moment someone notices a clause has gone.
 */
final class PathReachabilityMessageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return \Closure(string): bool */
    private function probe(string ...$existing): \Closure
    {
        return static fn(string $candidate): bool => in_array($candidate, $existing, true);
    }

    /** @return \Closure(string): ?MappedDrive */
    private function resolver(?MappedDrive $mapping): \Closure
    {
        return static fn(string $path): ?MappedDrive => $mapping;
    }

    /** @param array<string, PathState> $states @return \Closure(string): PathState */
    private function states(array $states): \Closure
    {
        return static fn(string $path): PathState => $states[$path] ?? PathState::Missing;
    }

    //  The Windows verdicts

    /**
     * The letter names nothing this machine records: no path to offer, so the whole of
     * the help is the advice, and the UNC example is the actionable half of it.
     */
    public function testTheInvisibleDriveSentenceIsWholeAndNamesTheDrive(): void
    {
        $verdict = PathReachability::classify(
            'Z:/Videos/Anime',
            $this->probe(),
            $this->resolver(null),
            true,
        );

        self::assertSame(
            'Drive Z: is not visible to Tabularr at all, meaning the whole drive '
            . 'rather than this folder. A Windows drive letter belongs to the login session that '
            . 'mapped it, so a mapped network drive is invisible to a Windows service. Point the '
            . 'library at the share itself instead, in UNC form: \\\\server\\share\\folder.',
            $verdict->message,
        );
        self::assertSame('', $verdict->suggestion);
    }

    /**
     * On a service install the sentence says the app runs as one, and names both ways out: the
     * share's own path, or Setup's choice that runs the app inside the user's sign-in.
     */
    public function testTheInvisibleDriveSentenceOnAServiceNamesBothWaysOut(): void
    {
        $verdict = PathReachability::classify(
            'Z:/Videos/Anime',
            $this->probe(),
            $this->resolver(null),
            true,
            InstallShape::Service,
        );

        self::assertSame(
            'Drive Z: is not visible to Tabularr at all, meaning the whole drive '
            . 'rather than this folder. A Windows drive letter belongs to the login session that '
            . 'mapped it, and Tabularr runs here as a Windows service, outside your sign-in. Point '
            . 'the library at the share itself instead, in UNC form: \\\\server\\share\\folder, or '
            . NameMark::fromStars('run Setup again and choose *In My Windows Account*.'),
            $verdict->message,
        );
    }

    /** The Desktop shape runs inside the sign-in, so it is told the generic rule. */
    public function testTheInvisibleDriveSentenceOffAServiceNamesNoSetupChoice(): void
    {
        $verdict = PathReachability::classify('Z:/Videos/Anime', $this->probe(), $this->resolver(null), true, InstallShape::Desktop);

        self::assertStringNotContainsString(NameMark::fromStars('*In My Windows Account*'), $verdict->message);
        self::assertStringEndsWith('in UNC form: \\\\server\\share\\folder.', $verdict->message);
    }

    /** A mapped share the service cannot open either is opened as the user by the other shape. */
    public function testTheUnreachableMappingSentenceOnAServiceAddsTheOtherShape(): void
    {
        $verdict = PathReachability::classify(
            'Z:/Videos/Anime',
            $this->probe(),
            $this->resolver(new MappedDrive('Z:', '\\\\nas-01\\media', 'Microsoft Windows Network')),
            true,
            InstallShape::Service,
        );

        self::assertStringEndsWith(
            'under an account that can open it, or check that the share is online. Or run Setup '
            . NameMark::fromStars('again and choose *In My Windows Account*, which opens the share as you.'),
            $verdict->message,
        );
    }

    /** @return iterable<string, array{string, bool, list<string>, ?string}> */
    public static function invisibleDriveCases(): iterable
    {
        yield 'a drive that does not open' => ['X:/Movies', true, [], 'X:'];
        yield 'a backslash spelling' => ['x:\\Movies', true, [], 'X:'];
        yield 'a drive that opens' => ['X:/Movies', true, ['X:/'], null];
        yield 'a share' => ['//nas/media/Movies', true, [], null];
        yield 'a POSIX path' => ['/media/Movies', true, [], null];
        yield 'a drive spelling on a POSIX host' => ['X:/Movies', false, [], null];
    }

    /** @param list<string> $existing */
    #[DataProvider('invisibleDriveCases')]
    public function testTheInvisibleDriveIsTheLetterWhoseRootDoesNotOpen(string $path, bool $windows, array $existing, ?string $expected): void
    {
        self::assertSame($expected, PathReachability::invisibleDriveFrom($path, $this->probe(...$existing), $windows));
    }

    /**
     * The good ending. Both interpolations are the drive, then the share, in that order:
     * a sentence that says "on this machine \\nas\media is Z:" has swapped the fault and
     * the fix, and reads as an instruction to go and remap the drive.
     */
    public function testTheRewritableSentenceIsWholeAndPutsTheDriveBeforeTheShare(): void
    {
        $verdict = PathReachability::classify(
            'Z:/Videos/Anime',
            $this->probe('//192.168.1.4/downloads'),
            $this->resolver(new MappedDrive('Z:', '\\\\192.168.1.4\\downloads', 'Microsoft Windows Network')),
            true,
        );

        self::assertSame(
            'Drive Z: is not visible to Tabularr. A drive letter belongs to '
            . 'the login session that mapped it, and Tabularr does not share that session. On this '
            . 'machine Z: is \\\\192.168.1.4\\downloads, which Tabularr can open. Use the '
            . 'network path instead.',
            $verdict->message,
        );
        self::assertSame('\\\\192.168.1.4\\downloads\\Videos\\Anime', $verdict->suggestion);
    }

    /** The letter resolves and the share is down: name it, offer nothing. */
    public function testTheUnreachableMappingSentenceIsWholeAndKeepsBothHalvesOfTheFix(): void
    {
        $verdict = PathReachability::classify(
            'Z:/Videos/Anime',
            $this->probe(),
            $this->resolver(new MappedDrive('Z:', '\\\\nas-01\\media', 'Microsoft Windows Network')),
            true,
            InstallShape::Service,
        );

        self::assertSame(
            'Drive Z: is \\\\nas-01\\media on this machine, but Tabularr cannot '
            . 'open that share either. The Windows service runs as a built-in Windows account unless '
            . 'it was told otherwise, and that account has no credentials for a share. Reinstall the '
            . 'service under an account that can open it, or check that the share is online. Or run Setup '
            . NameMark::fromStars('again and choose *In My Windows Account*, which opens the share as you.'),
            $verdict->message,
        );
        self::assertSame('', $verdict->suggestion);
    }

    /** A UNC path typed directly: the share is the subject and the only thing named. */
    public function testTheUnreachableShareSentenceIsWhole(): void
    {
        $verdict = PathReachability::classify(
            '//nas/media/Anime',
            $this->probe(),
            $this->resolver(null),
            true,
            InstallShape::Service,
        );

        self::assertSame(
            'The network share \\\\nas\\media is not reachable from Tabularr. The Windows '
            . 'service runs as a built-in Windows account unless it was told otherwise, and that '
            . 'account has no credentials for a share. Reinstall the service under an account that '
            . 'can open it, or check that the share is online.',
            $verdict->message,
        );
    }

    /**
     * Only the service runs as a built-in account. A Desktop install runs as the signed-in user, and a
     * scan run from a shell has no install shape and runs as whoever started it.
     *
     * @return iterable<string, array{?InstallShape, string, string}>
     */
    public static function nonServiceShapes(): iterable
    {
        yield 'Desktop, a typed share' => [
            InstallShape::Desktop,
            '//nas/media/Anime',
            'The network share \\\\nas\\media is not reachable from Tabularr. Tabularr runs under your Windows '
            . 'account here. Check that the share is online and that your account can open it in File Explorer.',
        ];
        yield 'no shape, a typed share' => [
            null,
            '//nas/media/Anime',
            'The network share \\\\nas\\media is not reachable from Tabularr. Check that the share is online and '
            . 'that the account running Tabularr can open it.',
        ];
        yield 'no shape, a mapped letter' => [
            null,
            'Z:/Videos/Anime',
            'Drive Z: is \\\\nas-01\\media on this machine, but Tabularr cannot open that share either. Check '
            . 'that the share is online and that the account running Tabularr can open it.',
        ];
    }

    #[DataProvider('nonServiceShapes')]
    public function testOnlyTheServiceIsToldAboutItsBuiltInAccount(?InstallShape $shape, string $path, string $message): void
    {
        $verdict = PathReachability::classify(
            $path,
            $this->probe(),
            $this->resolver(new MappedDrive('Z:', '\\\\nas-01\\media', 'Microsoft Windows Network')),
            true,
            $shape,
        );

        self::assertSame($message, $verdict->message);
    }

    //  The POSIX verdicts: a Windows-spelled config on a Linux host

    public function testTheWindowsDriveOnPosixSentenceIsWholeAndUppercasesTheLetter(): void
    {
        self::assertSame(
            'This is a Windows path: Z: is a drive letter, and this machine '
            . 'is not Windows, so there is no such drive to mount. The configuration was written on a '
            . 'Windows host. Point the library at wherever the files live on this machine instead.',
            PathReachability::describe('z:/Videos/Anime', $this->probe(), false),
        );
    }

    /**
     *  The share and the folder are DIFFERENT components of the same path, and the
     * sentence quotes both: `\\server\share` in Windows spelling, then `/server/share`
     * as the local folder it actually names here. Swapping or duplicating either index
     * produces a sentence that is still fluent and still wrong. `\\media\media` names a
     * host that does not exist, and the operator goes looking for it.
     */
    public function testTheWindowsShareOnPosixSentenceQuotesTheHostAndTheShareInBothSpellings(): void
    {
        self::assertSame(
            'This looks like a Windows network share (\\\\RaiDrive-Administrator\\media), but on this '
            . 'machine it names the local folder /RaiDrive-Administrator/media, which is not '
            . 'there. A share has to be mounted here first, and the library pointed at the mount point.',
            PathReachability::describe('//RaiDrive-Administrator/media/Anime', $this->probe(), false),
        );
    }

    //  The filesystem verdicts

    public function testThePathIsAFileSentenceIsWhole(): void
    {
        self::assertSame(
            'That path is a file, not a folder. A library path has to name the folder the '
            . 'files sit in.',
            PathReachability::diagnose('/mnt/media/movie.mkv', $this->states([
                '/mnt/media/movie.mkv' => PathState::File,
            ])),
        );
    }

    public function testTheUnreadableDirectorySentenceIsWhole(): void
    {
        self::assertSame(
            'The folder is there, but Tabularr is not allowed to read it. Check its '
            . 'permissions and which account Tabularr runs as.',
            PathReachability::diagnose('/mnt/media/Anime', $this->states([
                '/mnt/media/Anime' => PathState::UnreadableDirectory,
            ])),
        );
    }

    /**
     * A share macOS keeps the app out of has the right mode bits, so the sentence names the
     * Files & Folders switches rather than the permissions. Measured on macOS 27 with a share
     * declined at its Network Volumes prompt.
     */
    public function testAPrivacyRefusedShareNamesTheFilesAndFoldersSwitch(): void
    {
        self::assertSame(
            'The folder is there, but macOS has not allowed Tabularr to read it. In ' . SettingsPath::of('System Settings', 'Privacy & Security', 'Files & Folders') . ', open Tabularr and turn on Network Volumes for a '
            . 'share, or Removable Volumes for a disk.',
            PathReachability::diagnose('/Volumes/Media', $this->states([
                '/Volumes/Media' => PathState::PrivacyRefused,
            ]), HostPlatform::MacOs),
        );
    }

    /** A folder missing beneath a refused share cannot be looked for, which the sentence says. */
    public function testAFolderBeneathAPrivacyRefusedShareNamesTheShare(): void
    {
        self::assertSame(
            'Tabularr cannot look inside /Volumes/Media, which is above it. macOS has not allowed '
            . 'Tabularr to read it. In ' . SettingsPath::of('System Settings', 'Privacy & Security', 'Files & Folders') . ', open '
            . 'Tabularr and turn on Network Volumes for a share, or Removable Volumes for a disk.',
            PathReachability::diagnose('/Volumes/Media/Movies', $this->states([
                '/Volumes/Media' => PathState::PrivacyRefused,
                '/Volumes' => PathState::Directory,
            ]), HostPlatform::MacOs),
        );
    }

    /**
     * A Mac removes a volume's folder from /Volumes when it unmounts, so a missing name there is
     * an unmounted share or disk. Master said it was probably misspelled, measured on macOS 27.
     */
    public function testAMissingVolumeOnAMacIsAnUnmountedShareNotAMisspelling(): void
    {
        $expected = 'Nothing named Media is mounted in /Volumes, where a Mac puts a network share or a '
            . 'disk while it is connected. Connect the share in Finder with Go → Connect to Server, or '
            . 'plug the disk in.';
        $states = $this->states(['/Volumes' => PathState::Directory]);

        self::assertSame($expected, PathReachability::diagnose('/Volumes/Media', $states, HostPlatform::MacOs));
        self::assertSame($expected, PathReachability::diagnose('/Volumes/Media/Movies/Action', $states, HostPlatform::MacOs));
    }

    /** /Volumes means nothing special on Linux, where the name advice still applies. */
    public function testAMissingFolderUnderVolumesOnLinuxKeepsTheNameAdvice(): void
    {
        self::assertSame(
            'The folder does not exist, though the folder above it (/Volumes) does. Check the name. '
            . 'It was probably renamed, moved, or misspelled.',
            PathReachability::diagnose('/Volumes/Media', $this->states([
                '/Volumes' => PathState::Directory,
            ]), HostPlatform::Linux),
        );
    }

    /**
     * A folder whose share answers with an error, such as a stale handle, is not a missing
     * folder. The sentence says the share did not answer, so nobody looks for a deletion.
     */
    public function testTheShareDidNotAnswerSentenceIsWhole(): void
    {
        self::assertSame(
            'Its share did not answer, so the folder could not be opened. The folder may still '
            . 'be there. Check that the share is mounted here and that its server is up.',
            PathReachability::diagnose('/srv/library/media/Traps/Music', $this->states([
                '/srv/library/media/Traps/Music' => PathState::Unanswered,
            ])),
        );
    }

    /** The same sentence when the first thing the walk upwards meets is a share that failed. */
    public function testAShareThatFailedAboveTheFolderIsNotCalledAMissingFolder(): void
    {
        $message = PathReachability::diagnose('/srv/library/media/Traps/Music', $this->states([
            '/srv/library/media/Traps' => PathState::Unanswered,
        ]));

        self::assertStringStartsWith('Its share did not answer', $message);
        self::assertStringNotContainsString('does not exist', $message);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function filesystemWarnings(): iterable
    {
        yield 'a stale NFS handle' => ['opendir(/srv/library/media/Traps/Music): Failed to open directory: Stale file handle', true];
        yield 'a stale NFS handle from posix_strerror()' => ['Stale file handle', true];
        yield 'an absent folder from posix_strerror()' => ['No such file or directory', false];
        yield 'the older glibc spelling' => ['opendir(/x): Failed to open directory: Stale NFS file handle', true];
        yield 'a soft mount that timed out' => ['opendir(/x): Failed to open directory: Input/output error', true];
        yield 'a FUSE mount whose daemon has gone' => ['opendir(/x): Failed to open directory: Transport endpoint is not connected', true];
        yield 'a host that is down' => ['opendir(/x): Failed to open directory: Host is down', true];
        yield 'a folder that is really absent' => ['opendir(/x): Failed to open directory: No such file or directory', false];
        yield 'a folder Tabularr may not read' => ['opendir(/x): Failed to open directory: Permission denied', false];
        yield 'a systemd automount whose share did not mount' => ['opendir(/x): Failed to open directory: No such device', true];
        yield 'no warning at all' => ['', false];
        yield 'a Windows server that does not answer' => ['The network path was not found.', true];
        yield 'a Windows share the server lacks' => ['The network name cannot be found.', true];
        yield 'a Windows error followed by advice' => [
            'The network location cannot be reached. For information about network troubleshooting, see Windows Help.',
            true,
        ];
        yield 'a Windows error by its code' => ['rename(//nas/a,//nas/b): The network path was not found (code: 53)', true];
        yield 'a Windows absent folder by its code' => ['rename(C:/a,C:/b): The system cannot find the path specified (code: 3)', false];
        yield 'a Windows refused account by its code' => ['mkdir(): Access is denied (code: 5)', false];
    }

    /** @return iterable<string, array{string, string}> */
    public static function win32Spellings(): iterable
    {
        yield 'a share' => ['//nas/media/Films/a.mkv', '\\\\?\\UNC\\nas\\media\\Films\\a.mkv'];
        yield 'a share past MAX_PATH' => ['//./UNC/nas/media/a.mkv', '\\\\?\\UNC\\nas\\media\\a.mkv'];
        yield 'a long drive path' => ['//?/C:/Media/a.mkv', '\\\\?\\C:\\Media\\a.mkv'];
        yield 'a drive' => ['D:/Media/a.mkv', '\\\\?\\D:\\Media\\a.mkv'];
        yield 'a relative path' => ['Media/a.mkv', 'Media\\a.mkv'];
    }

    /** Win32 is asked in the spelling it opens past `MAX_PATH`, however PHP spelled the path. */
    #[\PHPUnit\Framework\Attributes\DataProvider('win32Spellings')]
    public function testWin32IsAskedInItsLongSpelling(string $path, string $native): void
    {
        self::assertSame($native, \App\Core\Utils\Win32PathError::nativePath($path));
    }

    /**
     * On Windows a host that does not resolve is storage that failed, which PHP's warning
     * cannot say, and a folder that is not there is not. Measured on Windows 11 on 2026-11-11,
     * `GetFileAttributesW` answered 53 and 3, while PHP said "No such file or directory" to both.
     * Windows 10 answers the missing host 67.
     */
    public function testWindowsToldAMissingHostFromAMissingFolder(): void
    {
        if (!\App\Core\Platform\HostPlatform::current()->isWindows() || !extension_loaded('ffi')) {
            self::markTestSkipped('Only Windows with FFI reads a Win32 error.');
        }

        self::assertContains(\App\Core\Utils\Win32PathError::codeOf('//nosuchhost.invalid/share/a.mkv'), [53, 67]);
        self::assertTrue(PathReachability::storageFailed('//nosuchhost.invalid/share/a.mkv'));
        self::assertFalse(PathReachability::storageFailed(sys_get_temp_dir() . '/no-such-folder-' . getmypid() . '/a.mkv'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('filesystemWarnings')]
    public function testAStorageFailureIsToldApartFromAnAbsentFolder(string $warning, bool $storageFailed): void
    {
        self::assertSame($storageFailed, PathReachability::isStorageFailure($warning));
    }

    public function testTheNothingExistsSentenceIsWhole(): void
    {
        self::assertSame(
            'No part of that path exists on this machine, not even the top of it. The drive or '
            . 'share it lives on is not mounted here.',
            PathReachability::diagnose('/mnt/media/Movies', $this->states([])),
        );
    }

    /**
     *  The container sentence. Its last clause is the fix. Two environment variables.
     * and it was added because the previous wording sent an operator hunting for a typo
     * in a folder that was sitting right there. The ancestor is named twice on purpose:
     * once as what cannot be read, once as what to go and chown.
     */
    public function testTheUnreadableAncestorSentenceIsWholeAndNamesTheAncestorTwice(): void
    {
        self::assertSame(
            'Tabularr is not allowed to read /media, which is above it, '
            . 'so it cannot tell whether that folder exists. Check the ownership and '
            . 'permissions of /media, and which account Tabularr runs as. '
            . 'In a container, that is PUID/PGID or the user it was started with.',
            PathReachability::diagnose('/media/Movies/Action', $this->states([
                '/media' => PathState::UnreadableDirectory,
                '/'      => PathState::Directory,
            ])),
        );
    }

    public function testTheMissingFolderUnderAnExistingParentSentenceIsWhole(): void
    {
        self::assertSame(
            'The folder does not exist, though the folder above it (/mnt/media) does. '
            . 'Check the name. It was probably renamed, moved, or misspelled.',
            PathReachability::diagnose('/mnt/media/Anime', $this->states([
                '/mnt/media' => PathState::Directory,
            ])),
        );
    }

    public function testTheMissingSubtreeSentenceIsWhole(): void
    {
        self::assertSame(
            'The folder does not exist. The deepest part of that path that does exist is '
            . '/mnt, so everything below that is missing. That is usually a drive or network '
            . 'share that is not mounted here.',
            PathReachability::diagnose('/mnt/media/Movies/Anime', $this->states([
                '/mnt' => PathState::Directory,
                '/'    => PathState::Directory,
            ])),
        );
    }

    /**
     * The ancestor is shown with the slash its own root calls for. A Windows path
     * quoted back with forward slashes reads as a different path to whoever typed it.
     * This is the one filesystem branch that reaches {@see \App\Core\Utils\PathNormalizer::forDisplay()},
     * and it reaches it three times across two sentences.
     */
    public function testTheAncestorIsQuotedInTheSpellingItsOwnRootCallsFor(): void
    {
        self::assertSame(
            'The folder does not exist, though the folder above it (C:\\Media) does. '
            . 'Check the name. It was probably renamed, moved, or misspelled.',
            PathReachability::diagnose('C:/Media/Anime', $this->states([
                'C:/Media' => PathState::Directory,
            ])),
        );
    }

    //  The pattern anchors and the upward walk

    /**
     *  The drive-letter patterns are anchored, in all three copies of them
     * ({@see PathReachability::classify()}, its POSIX twin, and
     * {@see \App\Core\Utils\DriveLetterResolver::letterOf()}). Unanchored, the colon in
     * an ordinary POSIX path is enough: `/srv/Season 1/A:B/file` matches `([A-Za-z]):/`
     * in the middle, and a Linux library path gets explained as an unmounted Windows
     * drive. The one message whose advice is "there is nothing you can do here".
     *
     * @param non-empty-string $path
     */
    #[DataProvider('midPathColonProvider')]
    public function testAColonInTheMiddleOfAPathIsNotADriveLetter(string $path): void
    {
        self::assertSame(
            '',
            PathReachability::describe($path, $this->probe(), true),
            'Anchored on Windows: a colon that is not at the start names no drive.',
        );
        self::assertSame(
            '',
            PathReachability::describe($path, $this->probe(), false),
            'And anchored on POSIX, where the same string is an ordinary relative path.',
        );
    }

    /** @return iterable<string, array{string}> */
    public static function midPathColonProvider(): iterable
    {
        yield 'a colon inside a directory name'   => ['/srv/media/A:/Anime'];
        yield 'a relative path with a colon'      => ['media/Z:/Anime'];
        yield 'a colon at the end of a segment'   => ['/srv/media/Season 1/X:'];
    }

    //  verdict(): the entry point that reads the real filesystem
    //
    // Everything above drives `classify()` / `describe()` / `diagnose()` with a supplied
    // probe, which is the point of those signatures. `verdict()` is the one method that
    // supplies the real one. The `stateProbe()` closure that turns `file_exists` /
    // `is_dir` / `is_readable` into a PathState. And nothing reached it, so the four-way
    // classification could be inverted at any of its three tests with the suite green.
    // These use a real scratch directory, because that is the collaborator under test.

    private function scratchRoot(): string
    {
        return $this->createTemporaryDirectory('reachability');
    }

    /**
     *  A real directory that opens is not explained. The caller only asks about paths it
     * has already found unopenable, so an answer here means the two probes disagreed. A
     * mount that came back between them. And inventing a sentence for that would be
     * worse than silence.
     */
    public function testARealDirectoryThatOpensGetsNoExplanation(): void
    {
        $verdict = PathReachability::verdict($this->scratchRoot());

        self::assertSame('', $verdict->message);
        self::assertSame('', $verdict->suggestion);
    }

    /**  A real file is told apart from a real directory, through the real probe. */
    public function testARealFileIsReportedAsAFileRatherThanAMissingFolder(): void
    {
        $root = $this->scratchRoot();
        $file = $root . '/movie.mkv';
        file_put_contents($file, 'x');

        self::assertStringContainsString('is a file, not a folder', PathReachability::explain($file));
    }

    /**
     *  A missing folder under a real parent is a name problem, and the parent is named.
     * which is the assertion that proves `stateProbe()` answered `Directory` for the
     * parent and `Missing` for the child, rather than one answer for both.
     */
    public function testAMissingFolderUnderARealParentNamesThatParent(): void
    {
        $root = $this->scratchRoot();

        $message = PathReachability::explain($root . '/no-such-folder');

        self::assertStringContainsString('the folder above it (', $message);
        self::assertStringContainsString(PathNormalizer::forDisplay($root), $message);
        self::assertStringContainsString('Check the name', $message);
    }

    /**
     *  And a missing *subtree* is reported as storage rather than as a name: two levels
     * of absence below a real directory is the "a drive is not mounted" ending, and it is
     * the branch the parent-vs-ancestor comparison decides.
     */
    public function testAMissingSubtreeUnderARealParentIsReportedAsStorage(): void
    {
        $root = $this->scratchRoot();

        $message = PathReachability::explain($root . '/gone/deeper');

        self::assertStringContainsString('deepest part of that path that does exist is', $message);
        self::assertStringContainsString(PathNormalizer::forDisplay($root), $message);
        self::assertStringNotContainsString('Check the name', $message);
    }

    /**
     * `verdict()` and `explain()` are the same finding, one carrying the suggestion. Two
     * of the three callers only ever log the sentence, which is why both exist. And why
     * they must not be allowed to drift.
     */
    public function testExplainIsTheMessageHalfOfVerdict(): void
    {
        $root = $this->scratchRoot();

        foreach ([$root, $root . '/no-such-folder', 'Z:/no-such-folder-9d1f'] as $path) {
            self::assertSame(
                PathReachability::verdict($path)->message,
                PathReachability::explain($path),
                'explain() must stay the message half of verdict(), for ' . $path,
            );
        }
    }

    /**
     * The upward walk visits each ancestor exactly once and stops at the root, whether or
     * not the caller typed a trailing slash.
     *
     *  This does NOT kill the `UnwrapTrim` mutant on `parentOf()`'s `rtrim($path, '/')`,
     * and nothing can: that `rtrim` is equivalent by construction. Both call sites
     * hand `parentOf()` either a `PathNormalizer::normalize()` output, which has already
     * stripped every trailing slash, `'/'` included, since it normalizes the bare root to
     * `''`. Or a previous `parentOf()` return, which cannot end in a slash except at the
     * root. At the root the two versions diverge (`''` with the trim, `'/'` without) and
     * {@see PathReachability::deepestExistingAncestor()}'s `$next === $candidate` guard
     * absorbs the difference: both stop after probing `/` once and both answer `''`.
     * Recorded here rather than chased.
     */
    public function testTheWalkVisitsEachAncestorOnceWhateverTheCallerTyped(): void
    {
        $asked = [];
        PathReachability::diagnose('/mnt/media/Anime/', static function (string $path) use (&$asked): PathState {
            $asked[] = $path;

            return PathState::Missing;
        });

        self::assertSame(['/mnt/media/Anime', '/mnt/media', '/mnt', '/'], $asked);
    }

    /**
     * A silent folder under /Volumes on a Mac may be a privacy prompt nobody has answered,
     * so the line says where to answer it before it says the share may be down.
     */
    public function testASilentShareOnAMacNamesThePromptOnTheMacsScreen(): void
    {
        $message = PathReachability::silentMessage('/Volumes/Media/Movies', 3.0, HostPlatform::MacOs);

        self::assertStringStartsWith('No answer from this folder after 3 s, so it could not be checked.', $message);
        self::assertStringContainsString("macOS may be asking on this Mac's screen whether Tabularr can read it", $message);
        self::assertStringContainsString(NameMark::fromStars('Choose Allow there, then *Check Again*.'), $message);
        self::assertStringEndsWith(' A share that is not answering looks the same.', $message);
    }

    /**
     * The prompt sentence every silent-folder surface shares. It is null wherever no Files &
     * Folders switch guards the folder, so those surfaces read as before.
     */
    public function testThePromptHintNamesTheMacsScreenOnlyForAGuardedFolderOnAMac(): void
    {
        self::assertSame(
            "macOS may be asking on this Mac's screen whether Tabularr can read it. Choose Allow there."
            . ' A share that is not answering looks the same.',
            PathReachability::privacyPromptHint('/Volumes/share1/Films', HostPlatform::MacOs),
        );
        self::assertNull(PathReachability::privacyPromptHint('/Users/Shared/Films', HostPlatform::MacOs));
        self::assertNull(PathReachability::privacyPromptHint('/Volumes/share1/Films', HostPlatform::Linux));
        self::assertNull(PathReachability::privacyPromptHint('D:/Films', HostPlatform::Windows));
    }

    /** No prompt guards a folder elsewhere on a Mac or anywhere on Linux, so neither names one. */
    public function testASilentFolderNoPromptGuardsSaysItsShareMayBeDown(): void
    {
        foreach ([['/Users/Shared/Media', HostPlatform::MacOs], ['/Volumes/Media', HostPlatform::Linux]] as [$path, $platform]) {
            $message = PathReachability::silentMessage($path, 3.0, $platform);

            self::assertStringNotContainsString('macOS', $message, $path);
            self::assertStringEndsWith(NameMark::fromStars('Its share may be asleep or not answering. *Check Again* once it is up.'), $message, $path);
        }
    }

    /**
     * A folder in /Volumes on the device /Volumes itself lies on has no volume mounted on it.
     * Measured on macOS 27: a share's mount point stays like that for a moment as it unmounts.
     */
    public function testAFolderInVolumesOnItsOwnDeviceIsAnEmptyMountPoint(): void
    {
        $devices = ['/Volumes' => 16777233, '/Volumes/Media' => 16777233, '/Volumes/Backup' => 805306369];
        $deviceOf = static fn(string $path): ?int => $devices[$path] ?? null;

        self::assertTrue(PathReachability::isEmptyMacMountPointFrom('/Volumes/Media', $deviceOf, HostPlatform::MacOs));
        self::assertFalse(PathReachability::isEmptyMacMountPointFrom('/Volumes/Backup', $deviceOf, HostPlatform::MacOs), 'a mounted volume');
        self::assertFalse(PathReachability::isEmptyMacMountPointFrom('/Volumes/Gone', $deviceOf, HostPlatform::MacOs), 'nothing there');
        self::assertFalse(PathReachability::isEmptyMacMountPointFrom('/Volumes/Media', $deviceOf, HostPlatform::Linux), 'not a Mac');
    }

    /** Only a folder directly in /Volumes is a mount point; a folder beneath one is not. */
    public function testAFolderBeneathAVolumeIsNotAMountPoint(): void
    {
        $deviceOf = static fn(string $path): int => 16777233;

        self::assertFalse(PathReachability::isEmptyMacMountPointFrom('/Volumes/Media/Movies', $deviceOf, HostPlatform::MacOs));
        self::assertFalse(PathReachability::isEmptyMacMountPointFrom('/Volumes', $deviceOf, HostPlatform::MacOs));
        self::assertFalse(PathReachability::isEmptyMacMountPointFrom('/Users/Shared/Media', $deviceOf, HostPlatform::MacOs));
    }
}
