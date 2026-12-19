<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\AppVersion;
use App\Core\Lifecycle\InstallShape;
use App\Core\Lifecycle\ServiceFolderAdvice;
use App\Core\Models\PathMessage;
use App\Core\Platform\HostPlatform;

/**
 * Why a configured path is out of this process's reach, which turns "Library path does
 * not exist on disk" into something a user can act on.
 *
 * Nothing in this app excludes network storage: a library path is whatever
 * {@see PathNormalizer::normalize()} produced, and `is_dir()` decides whether it is
 * usable. On Windows that one boolean collapses several different situations into one
 * dead-end message, and the difference is the answer:
 *
 * | What the user typed | What is actually wrong | What they must do |
 * |---------------------|------------------------|-------------------|
 * | `Z:\Videos\Anime`, where `Z:` is a real SMB mapping | the letter is session-bound; the share is not | use the share, offered as a one-click rewrite |
 * | `Z:\Videos\Anime`, where `Z:` is a virtual drive | the letter names nothing outside one session | run the app in that session; there is no path that helps |
 * | `Z:\Videos\Anime`, where `Z:` maps to a share that is down | the share itself is unreachable | wake it, or give the service credentials |
 * | `\\nas\media\Anime` | the share is unreachable / unauthenticated | give the service an account, or wake the NAS |
 * | `F:\Youtube\Nope`   | the folder really is missing | fix the folder name |
 *
 * The first three are one `is_dir()` answer and three different pieces of advice, which
 * is why {@see DriveLetterResolver} exists: the registry, unlike the filesystem, still
 * knows what an invisible letter was supposed to mean.
 *
 * A Windows drive letter belongs to a login session and not to the machine. A mapped
 * network drive is created inside the session that mapped it and exists nowhere else, not
 * in another user's session and above all not in the service logon session the app runs
 * under. Measured on a Windows host on 2026-08-16: as `nt authority\system`, `Z:\` and
 * `\\RaiDrive-Administrator\media` both report absent while the interactive Administrator
 * session opens both, and `F:\`, a local disk, is visible to everyone. The app cannot see
 * the path, so relaxing the check would buy a library that scans nothing. A UNC path names
 * the share rather than one session's alias for it, which is why it is the fix.
 *
 * The class is pure classification and returns no `Result`, because it answers a question
 * about a path rather than performing a fallible operation. It returns `''` when it has
 * nothing to add, so a caller can always concatenate it onto its own message.
 *
 * Callers pass a path they have already found unopenable. The Windows rules
 * ({@see classify()}) never re-probe the path itself, only the root above it, which keeps
 * an unreachable share to one network timeout. {@see diagnose()} does probe it, and
 * reaches only paths those rules did not answer, so the share still pays once and the walk
 * it performs goes upwards, toward the local mount point.
 *
 * @see \App\Config\Loading\ConfigNormalizer  the save-time rejection
 * @see \App\Config\Loading\DirectoryValidator  the boot-time warning
 * @see \App\Web\Controllers\LibraryController::validatePath()  the live hint while typing
 * @see \App\Library\Scanner\ScanScopeResolver  the reason a scan carries for a
 *      directory it had to drop, from where it lands in the task's own closing sentence
 */
final class PathReachability
{
    /**
     * The `strerror()` texts that mean the storage failed rather than the path, as glibc and
     * musl spell them. A stale NFS handle, a soft mount that timed out and a FUSE mount whose
     * daemon has gone all answer with one of these. "No such device" is a systemd automount
     * whose share would not mount, measured on Debian 13 on 2026-11-11.
     *
     * @var list<string>
     */
    private const array SHARE_FAILURE_ERRORS = [
        'No such device',
        'Stale file handle',
        'Stale NFS file handle',
        'Input/output error',
        'I/O error',
        'Remote I/O error',
        'Connection timed out',
        'Operation timed out',
        'Host is down',
        'No route to host',
        'Host is unreachable',
        'Network is unreachable',
        'Connection refused',
        'Connection reset by peer',
        'Transport endpoint is not connected',
    ];

    /**
     * The texts of {@see SHARE_FAILURE_ERRORS} that only a network filesystem gives, which is
     * what {@see isLostShareError()} reads.
     *
     * @var list<string>
     */
    private const array LOST_SHARE_ERRORS = [
        'Stale file handle',
        'Stale NFS file handle',
        'Remote I/O error',
        'Connection timed out',
        'Operation timed out',
        'Host is down',
        'No route to host',
        'Host is unreachable',
        'Network is unreachable',
        'Connection refused',
        'Connection reset by peer',
        'Transport endpoint is not connected',
    ];

    /**
     * The codes of {@see WINDOWS_SHARE_FAILURES} that a drive of the computer itself gives too,
     * such as a USB disk that was pulled out.
     *
     * @var list<int>
     */
    private const array WINDOWS_LOCAL_DEVICE_FAILURES = [21, 1167];

    /**
     * The Win32 errors that mean the storage failed rather than the path, each with the text
     * Windows gives it. Measured on Windows 11 on 2026-11-11, a share whose server dropped every
     * packet or reset every connection answered 53, and a share name the server lacks 67. A
     * gone file answers 2 or 3 and a refused account 5, and neither is here.
     *
     * @var array<int, string>
     */
    private const array WINDOWS_SHARE_FAILURES = [
        21   => 'The device is not ready',
        51   => 'Windows cannot find the network path',
        53   => 'The network path was not found',
        55   => 'The specified network resource or device is no longer available',
        59   => 'An unexpected network error occurred',
        64   => 'The specified network name is no longer available',
        67   => 'The network name cannot be found',
        121  => 'The semaphore timeout period has expired',
        1167 => 'The device is not connected',
        1222 => 'The network is not present or not started',
        1231 => 'The network location cannot be reached',
        1232 => 'The network location cannot be reached',
        1236 => 'The network connection was aborted by the local system',
        2250 => 'This network connection does not exist',
    ];

    /**
     * The Setup choice that runs the app inside the user's sign-in, spelled as the wizard and
     * the guides spell it.
     */
    public const string ACCOUNT_CHOICE = 'In My Windows Account';

    /** The errno of a permission refusal on Linux, macOS and the BSDs. */
    private const int EACCES = 13;

    /**
     * The errno macOS returns when its privacy controls refuse a read, where the mode bits
     * refuse with {@see EACCES}. Measured on macOS 27 on 2026-11-11: a network share the
     * person declined under Network Volumes fails `opendir()` and `access()` with it.
     */
    private const int EPERM = 1;

    /** The folder macOS mounts every disk and network share under, each by its own name. */
    public const string MAC_VOLUMES = '/Volumes';

    /** The sentence that follows a privacy prompt's, for the other cause of the same silence. */
    private const string SHARE_DOWN_TOO = 'A share that is not answering looks the same.';

    /** The placeholder for the folder above a missing path in a {@see PathMessage}. */
    private const string ANCESTOR = '{ancestor}';

    private function __construct() {}

    /**
     * The explanation for a path this process could not open, or `''` when there is
     * nothing to say beyond "it is not there".
     *
     * It is the string half of {@see verdict()}, kept as its own entry point because two of
     * the three callers write only a log line and have no use for a suggestion.
     *
     * `$mountsUnknown` is for a caller that cannot read the library scan's record of the shares
     * it saw mounted, as the check at the start of every process cannot, because the record is
     * in the database and that check runs before it is opened. A folder missing below one that
     * exists is then a renamed folder or a share mounted above it that is away, so the sentence
     * names both and leaves the verdict to the scan, see {@see diagnose()}.
     */
    public static function explain(string $path, bool $mountsUnknown = false): string
    {
        return self::verdict($path, $mountsUnknown)->message;
    }

    /**
     * The full finding for a path this process could not open: the sentence, plus the path
     * that would work instead when one exists.
     *
     * It probes the real filesystem and reads the real registry and the real platform. The
     * rule itself lives in {@see classify()}, which takes all three as arguments.
     * `$mountsUnknown` is as {@see explain()} describes it. `$spell` spells the folder above the
     * path that the sentence names, so the Add Library Path dialog can name it as Show Paths As
     * says, and without it the folder is spelled as the server holds it.
     *
     * @param (\Closure(string): string)|null $spell
     */
    public static function verdict(string $path, bool $mountsUnknown = false, ?\Closure $spell = null): ReachabilityVerdict
    {
        $verdict = self::platformVerdict($path);
        if ($verdict->message !== '') {
            return $verdict;
        }
        // Nothing platform-specific to say. "Does not exist on disk" is true of a folder
        // whose name is misspelled, a folder that is really a file, a folder the app is
        // not allowed to read, a mount point whose whole subtree is gone and a share that
        // answers with an error, and those five need five different things done about them.
        // So the filesystem is asked.
        $diagnosis = self::diagnosis($path, self::stateProbe(), shape: InstallShape::current(), mountsUnknown: $mountsUnknown);

        return new ReachabilityVerdict($spell === null ? $diagnosis->text() : $diagnosis->spelled($spell));
    }

    /**
     * The sentence {@see explain()} gives, with the folder above the path that it names kept
     * apart from the words, so a message about a library path can have that folder spelled as
     * the Libraries page shows it, as {@see PathMessage} describes.
     */
    public static function explanation(string $path, bool $mountsUnknown = false): PathMessage
    {
        $verdict = self::platformVerdict($path);
        if ($verdict->message !== '') {
            return PathMessage::of($verdict->message, []);
        }

        return self::diagnosis($path, self::stateProbe(), shape: InstallShape::current(), mountsUnknown: $mountsUnknown);
    }

    /** What the platform alone says about the path, from the real filesystem, registry, and platform. */
    private static function platformVerdict(string $path): ReachabilityVerdict
    {
        return self::classify(
            $path,
            static fn(string $candidate): bool => is_dir($candidate),
            static fn(string $candidate): ?MappedDrive => DriveLetterResolver::forPath($candidate),
            HostPlatform::current()->isWindows(),
            InstallShape::current(),
        );
    }

    /**
     * How the real filesystem answers {@see PathState}, for {@see diagnose()}.
     *
     * The calls are suppressed rather than checked, because each can emit a warning on a
     * path the process may not stat, and a warning is not an answer while `Missing` is.
     *
     * @return \Closure(string): PathState
     */
    private static function stateProbe(): \Closure
    {
        return static function (string $candidate): PathState {
            if (!@file_exists($candidate)) {
                if (self::refusesAccess($candidate)) {
                    return PathState::UnreadableDirectory;
                }

                return self::storageFailed($candidate) ? PathState::Unanswered : PathState::Missing;
            }
            if (!@is_dir($candidate)) {
                return PathState::File;
            }

            if (@is_readable($candidate)) {
                return PathState::Directory;
            }
            if (self::isEmptyMacMountPoint($candidate)) {
                return PathState::Missing;
            }

            return self::isPrivacyRefusal($candidate) ? PathState::PrivacyRefused : PathState::UnreadableDirectory;
        };
    }

    /**
     * Whether `$path` is a folder directly in `/Volumes` with no volume mounted on it.
     *
     * Such a folder is a mount point left behind, not a disk or a share, so it reads as
     * nothing mounted. Measured on macOS 27 on 2026-11-11: while an SMB share unmounts after
     * its server goes silent, its mount point stays for a moment as a folder of mode 0111,
     * owned by the account and group wheel, that refuses a listing with EACCES.
     */
    public static function isEmptyMacMountPoint(string $path, ?HostPlatform $platform = null): bool
    {
        return self::isEmptyMacMountPointFrom(
            $path,
            static function (string $candidate): ?int {
                $stat = @stat($candidate);

                return $stat === false ? null : (int) $stat['dev'];
            },
            $platform ?? HostPlatform::current(),
        );
    }

    /**
     * The rule of {@see isEmptyMacMountPoint()} over a supplied device lookup. A folder on
     * the same device as `/Volumes` itself has nothing mounted on it.
     *
     * @param \Closure(string): ?int $deviceOf The device a path lies on, or null when it cannot be read.
     */
    public static function isEmptyMacMountPointFrom(string $path, \Closure $deviceOf, HostPlatform $platform): bool
    {
        if ($platform !== HostPlatform::MacOs) {
            return false;
        }
        $normalized = PathNormalizer::normalize($path);
        if (self::parentOf($normalized) !== self::MAC_VOLUMES) {
            return false;
        }
        $device = $deviceOf($normalized);

        return $device !== null && $device === $deviceOf(self::MAC_VOLUMES);
    }

    /**
     * Whether Windows refuses this process at a local folder `$path`, or at a folder above it,
     * which PHP otherwise reports as a folder that does not exist.
     *
     * An account a profile folder does not let in gets false from `file_exists()`, `is_dir()`
     * and `stat()` for every folder inside it, so the refusal reads as a missing folder. Only an
     * attempt to list it tells the two apart: Windows answers error 5, access denied, where a
     * missing folder answers 2 or 3. A missing folder inside a refused one also answers 5,
     * because this account cannot look inside to see. Measured as NetworkService on Windows 11.
     *
     * It is false on every other platform, and for a UNC path, which the share answers.
     */
    public static function refusesAccess(string $path, ?HostPlatform $platform = null): bool
    {
        $path = trim($path);
        if (!($platform ?? HostPlatform::current())->isWindows() || preg_match('~^[A-Za-z]:[\\\\/]~', $path) !== 1) {
            return false;
        }

        try {
            new \FilesystemIterator($path);
            // @phpstan-ignore catch.swallowedException (the failure is the answer, read from its message)
        } catch (\UnexpectedValueException $exception) {
            return self::isAccessDeniedMessage($exception->getMessage());
        }

        return false;
    }

    /**
     * Whether a failed directory open's message carries Windows error 5, access denied. PHP
     * shortens the system's text and appends the code, as in "Access is deni (code: 5)".
     */
    public static function isAccessDeniedMessage(string $message): bool
    {
        return str_ends_with(rtrim($message), '(code: 5)');
    }

    /**
     * Whether macOS refuses this process a read of `$path` under its privacy controls, as it
     * does for a share or a folder the person has not allowed under Privacy & Security.
     *
     * It is false on every other platform, and on a Mac whose PHP has no POSIX extension,
     * because nothing else tells that refusal from a permission one.
     */
    public static function isPrivacyRefusal(string $path, ?HostPlatform $platform = null): bool
    {
        if (($platform ?? HostPlatform::current()) !== HostPlatform::MacOs || !function_exists('posix_access')) {
            return false;
        }
        if (@posix_access($path, POSIX_R_OK)) {
            return false;
        }

        return posix_get_last_error() === self::EPERM;
    }

    /**
     * The sentence for a folder macOS keeps the app out of, naming the switch that lets it in.
     * Every surface that reports such a folder on a Mac uses it.
     *
     * System Settings lists the app under Files & Folders with one switch per place, measured
     * on macOS 27: Documents, Desktop, Downloads, Network Volumes and Removable Volumes. A
     * folder under `/Volumes` is a share or a disk, which a path alone cannot tell apart.
     */
    public static function privacyAdvice(string $path, int $count = 1): string
    {
        return 'macOS has not allowed ' . AppVersion::NAME . ' to read ' . ($count === 1 ? 'it' : 'them')
            . '. In ' . SettingsPath::of('System Settings', 'Privacy & Security', 'Files & Folders') . ', open ' . AppVersion::NAME . ' and turn on '
            . self::privacySwitchFor(PathNormalizer::normalize($path)) . '.';
    }

    /** The Files & Folders switch that covers a path, as a phrase that finishes "turn on". */
    private static function privacySwitchFor(string $path): string
    {
        return self::protectedPlaceOf($path) ?? 'the place that holds this folder';
    }

    /**
     * The Files & Folders switch that guards a path on a Mac, or null for a path no switch
     * guards, such as `~/Movies` or `/Users/Shared`, which macOS reads without asking.
     */
    private static function protectedPlaceOf(string $path): ?string
    {
        if (str_starts_with($path, self::MAC_VOLUMES . '/')) {
            return 'Network Volumes for a share, or Removable Volumes for a disk';
        }
        $home = function_exists('posix_getpwuid') && function_exists('posix_geteuid')
            ? (string) (posix_getpwuid(posix_geteuid())['dir'] ?? '')
            : '';
        foreach (['Documents', 'Desktop', 'Downloads'] as $folder) {
            if ($home !== '' && PathNormalizer::isAncestorOrEqualOnDisk($home . '/' . $folder, $path)) {
                return $folder;
            }
        }

        return null;
    }

    /**
     * The sentence for a folder that gave no answer within the patience, so nothing about it
     * is known yet.
     *
     * On a Mac, the first read of a share, a disk or a protected folder waits until someone
     * answers macOS's privacy prompt on the Mac's own screen, and the read is silent until
     * then. Measured on macOS 27 on 2026-11-11: a scan waited 178 s on one, and the path
     * dialog's line stayed blank for as long. A share that stopped answering looks the same.
     */
    public static function silentMessage(string $path, float $patienceSeconds, ?HostPlatform $platform = null): string
    {
        $silence = sprintf('No answer from this folder after %d s, so it could not be checked.', (int) $patienceSeconds);
        if (self::mayWaitOnPrivacyPrompt($path, $platform)) {
            return $silence . ' ' . self::promptSentence() . NameMark::fromStars(' Choose Allow there, then *Check Again*. ') . self::SHARE_DOWN_TOO;
        }

        return $silence . NameMark::fromStars(' Its share may be asleep or not answering. *Check Again* once it is up.');
    }

    /**
     * The sentences that send a person to an unanswered privacy prompt, for a silent folder
     * that a Files & Folders switch guards on a Mac, or null for any other folder.
     *
     * A read held by that prompt is silent until someone answers it, so every surface that
     * reports a silent folder adds it. Measured on macOS 27 on 2026-11-11: a scan, the watcher
     * and a task each called a share and a Documents folder silent while the prompt was up.
     * The last sentence says a share that is down looks the same, because a prompt is only
     * one of the two causes and nothing here can tell them apart.
     */
    public static function privacyPromptHint(string $path, ?HostPlatform $platform = null): ?string
    {
        if (!self::mayWaitOnPrivacyPrompt($path, $platform)) {
            return null;
        }

        return self::promptSentence() . ' Choose Allow there. ' . self::SHARE_DOWN_TOO;
    }

    private static function promptSentence(): string
    {
        return "macOS may be asking on this Mac's screen whether " . AppVersion::NAME . ' can read it.';
    }

    private static function mayWaitOnPrivacyPrompt(string $path, ?HostPlatform $platform): bool
    {
        return ($platform ?? HostPlatform::current()) === HostPlatform::MacOs
            && self::protectedPlaceOf(PathNormalizer::normalize($path)) !== null;
    }

    /**
     * Whether opening `$path` fails because its storage failed rather than because nothing
     * is there.
     *
     * `file_exists()` answers false for both, and only the error behind it tells them apart.
     * A thread-safe PHP, which FrankenPHP is, resolves the path itself first and reports any
     * failure there as ENOENT, so a stale handle reaches `opendir()`'s warning as "No such
     * file or directory". `posix_access()` hands the path to `access()` as it is and keeps the
     * real error. `opendir()` is the fallback where there is no POSIX extension.
     *
     * A scan asks it of a file it is about to mark missing, because a Mac's SMB client answers
     * `stat()` from its cache for a while after the server goes silent and then fails each
     * file with "Operation timed out", measured on macOS 27 on 2026-11-11.
     *
     * PHP on Windows reports every failed open as "No such file or directory", so Windows asks
     * {@see Win32PathError} for the real error and falls back to the text when FFI cannot.
     */
    public static function storageFailed(string $path): bool
    {
        if (HostPlatform::current()->isWindows()) {
            $code = Win32PathError::codeOf($path);
            if ($code !== null) {
                return isset(self::WINDOWS_SHARE_FAILURES[$code]);
            }
        }

        if (function_exists('posix_access')) {
            if (@posix_access($path, POSIX_F_OK)) {
                return false;
            }

            return self::isStorageFailure(posix_strerror(posix_get_last_error()));
        }

        error_clear_last();
        $handle = @opendir($path);
        if ($handle !== false) {
            closedir($handle);

            return false;
        }

        return self::isStorageFailure((string) (error_get_last()['message'] ?? ''));
    }

    /**
     * Whether an error's text reports a failed storage, alone as `posix_strerror()` gives it
     * or at the end of a PHP warning such as
     * "opendir(/media/Music): Failed to open directory: Stale file handle". A Windows error
     * counts by its text, or by the "(code: 53)" PHP puts
     * after the text in some warnings.
     */
    public static function isStorageFailure(string $warning): bool
    {
        $warning = rtrim($warning);
        if (preg_match('/\(code: (\d+)\)$/', $warning, $match) === 1) {
            return isset(self::WINDOWS_SHARE_FAILURES[(int) $match[1]]);
        }
        foreach (self::SHARE_FAILURE_ERRORS as $error) {
            if (str_ends_with($warning, $error)) {
                return true;
            }
        }
        // Windows follows some of these with advice, such as 1231's "For information about
        // network troubleshooting, see Windows Help.", so the text is looked for anywhere.
        foreach (self::WINDOWS_SHARE_FAILURES as $error) {
            if (str_contains($warning, $error)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an error's text says that the server of a share stopped answering, rather than a
     * disk that failed on its own. A copy's failure wraps the PHP warning in its own words and
     * names its file, so the text counts only where the system's words stand, which is at the
     * end of the message, after a colon or an errno, because a file or a folder can itself be
     * named "Host is down". "Input/output error" and "No such device" are left out, because a
     * disk of the computer itself gives them too.
     */
    public static function isLostShareError(string $message): bool
    {
        $errors = self::LOST_SHARE_ERRORS;
        foreach (self::WINDOWS_SHARE_FAILURES as $code => $error) {
            if (!in_array($code, self::WINDOWS_LOCAL_DEVICE_FAILURES, true)) {
                $errors[] = $error;
            }
        }
        $anyError = implode('|', array_map(static fn(string $error): string => preg_quote($error, '/'), $errors));

        // Windows ends its text with a full stop and its code, and the copy closes the bracket
        // it put the system's words in.
        return preg_match('/(?:^|: |errno=\d+ )(?:' . $anyError . ')\.?(?: \(code: \d+\))?\)*\s*$/', $message) === 1;
    }

    /**
     * The rule, over a supplied directory probe and platform, with no drive resolution.
     *
     * It is separate from {@see explain()} because neither branch can be arranged honestly
     * from inside PHPUnit. A test on the development host would freeze that host's own
     * mount table, and the case that matters, the service logon session where the drive is
     * absent, is one a developer's shell can never enter. Here both answers are pinned.
     *
     * @param \Closure(string): bool $isDirectory Whether a path opens as a directory.
     * @param bool $windowsHost Whether this process runs on Windows.
     */
    public static function describe(string $path, \Closure $isDirectory, bool $windowsHost): string
    {
        return self::classify($path, $isDirectory, static fn(string $candidate): ?MappedDrive => null, $windowsHost)->message;
    }

    /**
     * The whole rule, over a supplied filesystem, registry and platform.
     *
     * `$windowsHost` picks which half runs, because every form below is a Windows spelling
     * and a Windows spelling means something else on a POSIX host: `Z:/Videos` is an
     * ordinary relative path there and `//nas/media` an ordinary absolute one. Explaining
     * either as a mount would be fiction, and so would saying nothing, because a settings
     * bundle travels between platforms and a deployment does hold the other platform's
     * config. {@see classifyWindowsSpellingOnPosix()} says what the path means on this
     * machine.
     *
     * @param \Closure(string): bool $isDirectory Whether a path opens as a directory.
     * @param \Closure(string): ?MappedDrive $resolveDrive What a drive letter maps to,
     *        or null when nothing on this machine records it.
     * @param bool $windowsHost Whether this process runs on Windows.
     * @param ?InstallShape $shape How this install runs, which decides whether the advice
     *        names running in the user's own account as a way out.
     */
    public static function classify(
        string        $path,
        \Closure      $isDirectory,
        \Closure      $resolveDrive,
        bool          $windowsHost,
        ?InstallShape $shape = null,
    ): ReachabilityVerdict {
        $normalized = PathNormalizer::normalize($path);

        if (!$windowsHost) {
            return self::classifyWindowsSpellingOnPosix($normalized);
        }

        // UNC first: `//server/share/…` also matches nothing in the drive pattern, but
        // saying so explicitly keeps the two branches from depending on each other.
        if (preg_match('#^//([^/]+)/([^/]+)#', $normalized, $unc) === 1) {
            return $isDirectory('//' . $unc[1] . '/' . $unc[2])
                ? new ReachabilityVerdict()
                : new ReachabilityVerdict(self::shareMessage('\\\\' . $unc[1] . '\\' . $unc[2], $shape));
        }

        if (preg_match('#^([A-Za-z]:)(?:/|$)#', $normalized, $drive) !== 1) {
            return new ReachabilityVerdict();
        }

        // The trailing slash matters. `is_dir('Z:')` asks about the current directory on
        // drive Z, which is a different question and answers false for a drive that is
        // mounted.
        $root = strtoupper($drive[1]);
        if ($isDirectory($root . '/')) {
            return new ReachabilityVerdict();
        }

        return self::explainInvisibleDrive($path, $root, $isDirectory, $resolveDrive, $shape);
    }

    /**
     * The drive letter a path names when that whole drive does not open here, such as `Z:`,
     * or null for a path on a drive that opens, a share, or a POSIX path.
     *
     * It probes the drive's root and never the path, so a dead share costs nothing.
     */
    public static function invisibleDrive(string $path): ?string
    {
        return self::invisibleDriveFrom(
            $path,
            static fn(string $candidate): bool => is_dir($candidate),
            HostPlatform::current()->isWindows(),
        );
    }

    /**
     * The rule behind {@see invisibleDrive()}, over a supplied directory probe and platform.
     *
     * @param \Closure(string): bool $isDirectory Whether a path opens as a directory.
     */
    public static function invisibleDriveFrom(string $path, \Closure $isDirectory, bool $windowsHost): ?string
    {
        if (!$windowsHost || preg_match('#^([A-Za-z]:)(?:/|$)#', PathNormalizer::normalize($path), $drive) !== 1) {
            return null;
        }
        $root = strtoupper($drive[1]);

        return $isDirectory($root . '/') ? null : $root;
    }

    /**
     * A Windows-shaped path on a machine that is not Windows.
     *
     * A database or a copy of the libraries written on Windows can run on Debian, with library paths spelled
     * `Z:/Videos/Anime` or `//RaiDrive-Administrator/media/…`. Reporting those as not on
     * disk is true and useless: the drive letter is not missing there, it is not a drive
     * letter there, and no amount of mounting will make it one.
     *
     * Neither branch claims to know what the user meant. Both state what the path means on
     * this machine, which is the fact that makes the config look wrong to its owner. The
     * share branch needs no filesystem probe, for the same reason the drive branch does
     * not: `//server/share` on Linux is `/server/share`, and saying so is true whether or
     * not it exists, since `is_dir()` upstream would not have called this if it did.
     */
    private static function classifyWindowsSpellingOnPosix(string $normalized): ReachabilityVerdict
    {
        if (preg_match('#^([A-Za-z]):(?:/|$)#', $normalized, $drive) === 1) {
            return new ReachabilityVerdict(
                'This is a Windows path: ' . strtoupper($drive[1]) . ': is a drive letter, and this machine '
                . 'is not Windows, so there is no such drive to mount. The configuration was written on a '
                . 'Windows host. Point the library at wherever the files live on this machine instead.',
            );
        }

        if (preg_match('#^//([^/]+)/([^/]+)#', $normalized, $unc) === 1) {
            return new ReachabilityVerdict(
                'This looks like a Windows network share (\\\\' . $unc[1] . '\\' . $unc[2] . '), but on this '
                . 'machine it names the local folder /' . $unc[1] . '/' . $unc[2] . ', which is not '
                . 'there. A share has to be mounted here first, and the library pointed at the mount point.',
            );
        }

        return new ReachabilityVerdict();
    }

    /**
     * The three endings for a drive letter this process cannot see. They differ by what the
     * machine knows the letter to be, and they need opposite advice.
     *
     * @param \Closure(string): bool $isDirectory
     * @param \Closure(string): ?MappedDrive $resolveDrive
     */
    private static function explainInvisibleDrive(
        string        $path,
        string        $root,
        \Closure      $isDirectory,
        \Closure      $resolveDrive,
        ?InstallShape $shape,
    ): ReachabilityVerdict {
        $mapping = $resolveDrive($path);
        if ($mapping === null) {
            // Nothing on this machine records the letter as a network mapping. It is
            // either a virtual drive whose UNC name is as session-bound as the letter,
            // such as RaiDrive, rclone or the Google Drive client, or it is not mounted
            // here. Both end at the same advice, and neither has a path to offer.
            return new ReachabilityVerdict(self::driveMessage($root, $shape));
        }

        $share = PathNormalizer::normalize($mapping->remotePath);
        if (!$isDirectory($share)) {
            // Said even with no button attached, because it names the host the user has
            // to wake or authenticate against, which an invisible drive letter does not.
            return new ReachabilityVerdict(self::unreachableMappingMessage($root, $mapping->remotePath, $shape));
        }

        return new ReachabilityVerdict(
            self::rewritableMessage($root, $mapping->remotePath),
            $mapping->rewrite($path),
        );
    }

    /**
     * The sentence asserts a service only on a service install. A developer running the app
     * from a shell, and the Desktop shape, get a drive letter that is not mounted, so for them
     * it states the rule without claiming a service that is not there.
     */
    private static function driveMessage(string $drive, ?InstallShape $shape): string
    {
        $lead = 'Drive ' . $drive . ' is not visible to ' . AppVersion::NAME . ' at all, meaning the whole drive '
            . 'rather than this folder. A Windows drive letter belongs to the login session that mapped it';
        if ($shape === InstallShape::Service) {
            return $lead . ', and ' . AppVersion::NAME . ' runs here as a Windows service, outside your sign-in. '
                . 'Point the library at the share itself instead, in UNC form: \\\\server\\share\\folder, '
                . 'or run Setup again and choose ' . NameMark::of(self::ACCOUNT_CHOICE) . '.';
        }

        return $lead . ', so a mapped network drive is invisible to a Windows service. Point the library at '
            . 'the share itself instead, in UNC form: \\\\server\\share\\folder.';
    }

    /**
     * The good ending. The letter is a real network mapping and the share behind it is open
     * from here, so there is a working path to offer rather than advice to follow.
     */
    private static function rewritableMessage(string $drive, string $share): string
    {
        return 'Drive ' . $drive . ' is not visible to ' . AppVersion::NAME . '. A drive letter belongs to '
            . 'the login session that mapped it, and Tabularr does not share that session. On this '
            . 'machine ' . $drive . ' is ' . $share . ', which ' . AppVersion::NAME . ' can open. Use the '
            . 'network path instead.';
    }

    /**
     * The letter resolves and the share behind it is no more reachable than the letter was,
     * so naming it is all this can do.
     */
    private static function unreachableMappingMessage(string $drive, string $share, ?InstallShape $shape): string
    {
        $message = 'Drive ' . $drive . ' is ' . $share . ' on this machine, but ' . AppVersion::NAME . ' cannot '
            . 'open that share either. ' . self::shareAccountAdvice($shape);
        if ($shape === InstallShape::Service) {
            $message .= ' Or run Setup again and choose ' . NameMark::of(self::ACCOUNT_CHOICE) . ', which opens the share as you.';
        }

        return $message;
    }

    private static function shareMessage(string $share, ?InstallShape $shape): string
    {
        return 'The network share ' . $share . ' is not reachable from ' . AppVersion::NAME . '. '
            . self::shareAccountAdvice($shape);
    }

    /**
     * What to check about the account that opens a share, said for the process asking.
     *
     * Only the Windows service runs as a built-in account, which has no credentials for a
     * share beyond the machine's own. The Desktop shape runs as the signed-in user, and a process with no shape, such as a
     * `bin/library-scan.php` run from a shell, runs as whoever started it.
     */
    public static function shareAccountAdvice(?InstallShape $shape): string
    {
        return match ($shape) {
            InstallShape::Service => 'The Windows service runs as a built-in Windows account unless it was '
                . 'told otherwise, and that account has no credentials for a share. Reinstall the service '
                . 'under an account that can open it, or check that the share is online.',
            InstallShape::Desktop => AppVersion::NAME . ' runs under your Windows account here. Check that the '
                . 'share is online and that your account can open it in File Explorer.',
            null => 'Check that the share is online and that the account running ' . AppVersion::NAME
                . ' can open it.',
        };
    }

    /**
     * What the filesystem itself says about a path no platform rule explained.
     *
     * The five answers below are the ones `is_dir() === false` flattens into one, and they
     * call for five unrelated fixes: rename the folder, point at a folder rather than a
     * file, fix permissions, mount the drive, bring the share back.
     *
     * This probes the path, unlike {@see classify()}, which probes only the root above it
     * so an unreachable share costs one network timeout instead of several. Ordering
     * preserves that restraint: a Windows share or drive letter is answered by `classify()`
     * and never reaches here. What reaches here is a POSIX path, where the walk goes
     * upwards toward the local mount point rather than further into whatever is not
     * responding.
     *
     * @param \Closure(string): PathState $state How the filesystem answers for one path.
     * @param ?HostPlatform $platform The host the path belongs to, the running one when null.
     * @param ?InstallShape $shape How this Windows install is supervised, which picks the advice
     *        for a folder that refuses the app.
     * @param bool $mountsUnknown Whether the caller cannot read the scan's record of the shares
     *        it saw mounted, so a folder missing below one that exists is not called renamed,
     *        because a share mounted on the folder above and then unmounted leaves the same
     *        shape, see {@see explain()}.
     */
    public static function diagnose(string $path, \Closure $state, ?HostPlatform $platform = null, ?InstallShape $shape = null, bool $mountsUnknown = false): string
    {
        return self::diagnosis($path, $state, $platform, $shape, $mountsUnknown)->text();
    }

    /**
     * The sentence {@see diagnose()} gives, with the folder above the path that it names kept
     * apart from the words as `{ancestor}`.
     *
     * @param \Closure(string): PathState $state
     */
    private static function diagnosis(string $path, \Closure $state, ?HostPlatform $platform = null, ?InstallShape $shape = null, bool $mountsUnknown = false): PathMessage
    {
        $ancestor = '';
        $template = self::diagnosisTemplate($path, $state, $platform, $shape, $mountsUnknown, $ancestor);

        return PathMessage::of($template, $ancestor === '' ? [] : [self::ANCESTOR => $ancestor]);
    }

    /**
     * The sentence of {@see diagnosis()} with `{ancestor}` in place of the folder above, which
     * it writes to `$ancestor` when the sentence names that folder.
     *
     * @param \Closure(string): PathState $state
     */
    private static function diagnosisTemplate(string $path, \Closure $state, ?HostPlatform $platform, ?InstallShape $shape, bool $mountsUnknown, string &$ancestor): string
    {
        $normalized = PathNormalizer::normalize($path);

        switch ($state($normalized)) {
            case PathState::Directory:
                // Openable after all. The caller's own probe and this one disagreeing is
                // a race, such as a mount that came back, rather than a fault.
                return '';
            case PathState::File:
                return 'That path is a file, not a folder. A library path has to name the folder the '
                    . 'files sit in.';
            case PathState::UnreadableDirectory:
                // On the Windows service a local folder that refuses it has one fix, and it is
                // Setup's, so the sentence names it rather than the general advice.
                $serviceAdvice = ServiceFolderAdvice::forPath($normalized, $shape);
                if ($serviceAdvice !== '') {
                    return 'Windows does not let ' . AppVersion::NAME . ' open this folder or a folder above it. ' . $serviceAdvice;
                }

                return 'The folder is there, but ' . AppVersion::NAME . ' is not allowed to read it. Check its '
                    . 'permissions and which account Tabularr runs as.';
            case PathState::PrivacyRefused:
                return 'The folder is there, but ' . self::privacyAdvice($normalized);
            case PathState::Unanswered:
                return self::unansweredMessage();
            case PathState::Missing:
                break;
        }

        $existingAncestor = self::deepestExistingAncestor($normalized, $state);
        $parent = self::parentOf($normalized);
        // The folder is kept apart from the words, and PathMessage shows it with the slash the
        // path's own root calls for, through PathNormalizer::forDisplay, because a message
        // quoting `C:/Windows/Temp` to a user who typed `C:\Windows\Temp` reads as a different
        // path.
        $ancestor = $existingAncestor;
        $shownAncestor = self::ANCESTOR;
        if ($existingAncestor === '') {
            return 'No part of that path exists on this machine, not even the top of it. The drive or '
                . 'share it lives on is not mounted here.';
        }
        $ancestorState = $state($existingAncestor);
        if ($ancestorState === PathState::Unanswered) {
            return self::unansweredMessage();
        }
        if ($ancestorState === PathState::PrivacyRefused) {
            return AppVersion::NAME . ' cannot look inside ' . $shownAncestor . ', which is above it. '
                . self::privacyAdvice($existingAncestor);
        }

        // A missing entry beneath a directory this account cannot read is not a missing
        // folder, it is a folder the account is not allowed to look for. A directory it
        // cannot traverse answers `is_dir()` with false for every child, existing or not,
        // so both branches below would explain the wrong thing: one blames a name, the
        // other blames an unmounted drive, and the fix for the install is neither.
        //
        // Measured on 2026-09-01 with media owned by a share account at mode 0750 and the
        // app running as a uid that owns none of it, which is the NAS shape: the scan
        // reported "probably renamed, moved, or misspelled" about a folder sitting right
        // there. The fix for that install is two environment variables, and the message
        // has to point at them.
        //
        // The test is against the deepest existing ancestor rather than against the
        // parent. The walk stops at the first thing it can see, so with /media unreadable
        // and a library path of /media/Movies/Action the parent, /media/Movies, is itself
        // unprobeable and reads as Missing, the ancestor is /media, and the parent branch
        // never runs. Checking only the parent fixes one depth and leaves every deeper
        // library path with the same wrong advice.
        if ($ancestorState === PathState::UnreadableDirectory) {
            return AppVersion::NAME . ' is not allowed to read ' . $shownAncestor . ', which is above it, '
                . 'so it cannot tell whether that folder exists. Check the ownership and '
                . 'permissions of ' . $shownAncestor . ', and which account Tabularr runs as. '
                . 'In a container, that is PUID/PGID or the user it was started with.';
        }

        // A Mac mounts each disk and share as its own folder under /Volumes and removes the
        // folder when it goes, so a missing name there is an unmounted volume, never a typo
        // in a folder that exists.
        if ($existingAncestor === self::MAC_VOLUMES && ($platform ?? HostPlatform::current()) === HostPlatform::MacOs) {
            $volume = explode('/', substr($normalized, strlen(self::MAC_VOLUMES) + 1))[0];

            return 'Nothing named ' . $volume . ' is mounted in ' . self::MAC_VOLUMES . ', where a Mac puts a '
                . 'network share or a disk while it is connected. Connect the share in Finder with Go → Connect '
                . 'to Server, or plug the disk in.';
        }

        if ($existingAncestor === $parent && $mountsUnknown) {
            // A share mounted on the folder above by hand and then unmounted leaves that folder
            // empty on the disk below, and only the scan's record of the mounts it saw tells
            // that from a renamed folder.
            return 'The folder does not exist, though the folder above it (' . $shownAncestor . ') does. '
                . 'Either the folder was renamed, moved, or misspelled, or a share mounted on '
                . $shownAncestor . ' is not mounted now, and the next library scan of it says which.';
        }
        if ($existingAncestor === $parent) {
            // One level out is solid ground: the folder itself is the only thing missing,
            // which is a name rather than a mount.
            return 'The folder does not exist, though the folder above it (' . $shownAncestor . ') does. '
                . 'Check the name. It was probably renamed, moved, or misspelled.';
        }

        return 'The folder does not exist. The deepest part of that path that does exist is '
            . $shownAncestor . ', so everything below that is missing. That is usually a drive or network '
            . 'share that is not mounted here.';
    }

    /**
     * The folder above `$path` this account is not allowed to open, or null when nothing above
     * it refuses. A file under such a folder answers `is_file()` with false and is there all
     * the same.
     */
    public static function blockingFolder(string $path): ?string
    {
        return self::blockingFolderFrom($path, self::stateProbe(), self::accessDeniedProbe());
    }

    /**
     * The rule behind {@see blockingFolder()}, over a supplied filesystem, because a folder
     * this account cannot open cannot be arranged portably and root opens one anyway.
     *
     * @param \Closure(string): PathState $state
     * @param \Closure(string): ?bool $accessDenied Whether opening the path was refused for
     *        permission, or null on a platform that cannot tell. The deepest folder that
     *        exists is then the one that refuses only when it cannot be read.
     */
    public static function blockingFolderFrom(string $path, \Closure $state, \Closure $accessDenied): ?string
    {
        $normalized = PathNormalizer::normalize($path);
        $denied = $accessDenied($normalized);
        if ($denied === false) {
            return null;
        }

        $ancestor = self::deepestExistingAncestor($normalized, $state);
        if ($ancestor === '') {
            return null;
        }
        if ($denied === null && !in_array($state($ancestor), [PathState::UnreadableDirectory, PathState::PrivacyRefused], true)) {
            return null;
        }

        return $ancestor;
    }

    /**
     * Whether `access()` refuses a path for permission, through the POSIX extension, which
     * keeps the real error where a thread-safe PHP reports every failure as ENOENT. On a Mac
     * a privacy refusal counts too.
     *
     * @return \Closure(string): ?bool
     */
    private static function accessDeniedProbe(): \Closure
    {
        return static function (string $candidate): ?bool {
            if (!function_exists('posix_access')) {
                return null;
            }
            if (@posix_access($candidate, POSIX_F_OK)) {
                return false;
            }

            $errno = posix_get_last_error();

            return $errno === self::EACCES
                || ($errno === self::EPERM && HostPlatform::current() === HostPlatform::MacOs);
        };
    }

    /**
     * The sentence for a folder whose storage answered with an error. "Does not exist" would
     * send the reader looking for a deleted folder that is still on the share.
     */
    public static function unansweredMessage(): string
    {
        return 'Its share did not answer, so the folder could not be opened. The folder may still '
            . 'be there. Check that the share is mounted here and that its server is up.';
    }

    /**
     * The longest prefix of `$path` that exists, or `''` when even its top does not.
     *
     * Walks upwards a segment at a time. Where it stops is the finding: the parent means
     * one folder is missing, anything higher means a subtree is, and nothing at all means
     * the storage is absent rather than the folder.
     *
     * @param \Closure(string): PathState $state
     */
    private static function deepestExistingAncestor(string $path, \Closure $state): string
    {
        $candidate = self::parentOf($path);
        while ($candidate !== '') {
            if ($state($candidate) !== PathState::Missing) {
                return $candidate;
            }
            $next = self::parentOf($candidate);
            if ($next === $candidate) {
                break;
            }
            $candidate = $next;
        }

        return '';
    }

    /**
     * The parent of a normalized path, or `''` at the top.
     *
     * It is not `dirname()`, which answers `.` for a bare relative segment and would turn
     * the walk into a probe of the working directory.
     */
    private static function parentOf(string $path): string
    {
        $trimmed = rtrim($path, '/');
        $cut = strrpos($trimmed, '/');
        if ($cut === false) {
            return '';
        }

        // `/media` becomes `/` and not `''`, because the root is a real directory and a
        // real answer.
        return $cut === 0 ? '/' : substr($trimmed, 0, $cut);
    }
}
