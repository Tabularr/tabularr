<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Config\SettingsRegistry;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Lifecycle\InstallShape;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\PathReachability;
use App\Library\Exclusions\SystemFolderNames;

/**
 * The Windows {@see WatchBackend}. It keeps one overlapped `ReadDirectoryChangesW` read armed
 * on each watched root, inside the background runner, and turns each completed read into
 * lines in the `inotifywait` shape that docs/FILESYSTEM_WATCHING.md defines.
 *
 * A {@see DirectoryHandleOpener} opens the roots outside this process, and `readLines()`
 * adopts each handle as its answer arrives, so the opening runs across passes and nothing
 * waits past the read timeout. A root first reads with extended information, whose entries
 * carry the kind. A root that refuses it, which every network share does, reads plainly, and
 * its lines carry `KIND_UNKNOWN`, because a stat on a silent share blocks for over a minute.
 *
 * A root that fails to open, or whose read completes with an error, ends the backend with one
 * diagnostic line naming it, and the duty's presence check decides what to watch next.
 */
final class DirectoryChangeWatch implements WatchBackend
{
    /** The most handles `WaitForMultipleObjects` takes. Later roots are polled each pass. */
    private const int MAX_WAIT_HANDLES = 64;

    /** How long one wait lasts while the opener owes answers, so each is adopted promptly. */
    private const float OPENER_SLICE_SECONDS = 0.05;

    private const int FILE_ATTRIBUTE_DIRECTORY = 0x10;

    /** The error a read may complete with when the changes overflowed its buffer. */
    private const int ERROR_NOTIFY_ENUM_DIR = 1022;

    private const int ERROR_ACCESS_DENIED = 5;

    /** The start of the name Samba gives a folder it creates and renames at once. */
    private const string SAMBA_TEMPORARY_PREFIX = '.::TMPNAME:';

    /** The inotify event each `FILE_ACTION_*` code maps to. */
    private const array EVENTS = [
        1 => 'CREATE',
        2 => 'DELETE',
        3 => 'CLOSE_WRITE',
        4 => 'MOVED_FROM',
        5 => 'MOVED_TO',
    ];

    private const int ACTION_MODIFIED = 3;

    /** The Win32 errors a person is likely to meet here, named for the log line. */
    private const array ERROR_NAMES = [
        2 => 'file not found',
        3 => 'path not found',
        5 => 'access denied',
        53 => 'network path not found',
        59 => 'unexpected network error',
        64 => 'network name no longer available',
        67 => 'network name not found',
        1326 => 'sign-in refused',
    ];

    private bool $started = false;

    private bool $failed = false;

    /** The index in `$paths` of the root the opener answers for next. */
    private int $nextAnswer = 0;

    /**
     * The roots with an armed read, keyed by their index in `$paths`.
     *
     * @var array<int, array{handle: int, extended: bool}>
     */
    private array $watched = [];

    /**
     * @param list<string> $paths Absolute library paths to watch recursively.
     * @param ?DirectoryChangeBinding $binding Null when FFI cannot reach kernel32, and the start fails.
     */
    public function __construct(
        private readonly array                   $paths,
        private readonly ?DirectoryChangeBinding $binding,
        private readonly DirectoryHandleOpener   $opener,
    ) {}

    public function name(): string
    {
        return LogChannel::READ_DIRECTORY_CHANGES;
    }

    public function watchesNewDirectories(): bool
    {
        return true;
    }

    public function hasWatchLimit(): bool
    {
        return false;
    }

    /**
     * Starts the opener for every root and returns at once. The roots are adopted by
     * `readLines()` as their handles arrive.
     *
     * @return Result<null>
     */
    public function start(): Result
    {
        if ($this->paths === []) {
            return Result::invalidArgumentFailure('No paths to watch.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        if ($this->binding === null) {
            return Result::commandFailure('Windows monitoring could not load its kernel32 binding through FFI.')->withCategory(LogCategory::forClass(self::class));
        }
        if (!$this->opener->start($this->paths)) {
            return Result::commandFailure('Windows monitoring could not start the PHP process that opens the watched folders.')->withCategory(LogCategory::forClass(self::class));
        }
        $this->started = true;

        return Result::success('Opening ' . CountFormatter::withNoun(count($this->paths), 'folder', 'folders') . ' for monitoring.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Waits up to `$timeoutSeconds` for changes and returns as soon as any arrive. A root whose
     * opener answered since the last call is armed first.
     *
     * @return array{events: list<string>, errors: list<string>}
     */
    public function readLines(float $timeoutSeconds): array
    {
        $events = [];
        $errors = [];
        if (!$this->started || $this->failed || $this->binding === null) {
            return ['events' => $events, 'errors' => $errors];
        }
        $binding = $this->binding;

        $deadline = hrtime(true) + (int) (max(0.0, $timeoutSeconds) * 1e9);
        $waitForOpener = 0.0;
        while (true) {
            if ($this->opener->isPending()) {
                $this->adopt($this->opener->answers($waitForOpener), $errors);
            }
            $this->drain($events, $errors);
            $remaining = ($deadline - hrtime(true)) / 1e9;
            if ($events !== [] || $errors !== [] || $this->failed || $remaining <= 0) {
                break;
            }

            $directories = array_slice(array_column($this->watched, 'handle'), 0, self::MAX_WAIT_HANDLES);
            $waitForOpener = 0.0;
            if ($this->opener->isPending() && $directories === []) {
                $waitForOpener = $remaining;
            } elseif ($this->opener->isPending()) {
                $binding->wait($directories, (int) ceil(min($remaining, self::OPENER_SLICE_SECONDS) * 1000));
            } elseif ($directories !== []) {
                $binding->wait($directories, (int) ceil($remaining * 1000));
            } else {
                break;
            }
        }

        return ['events' => $events, 'errors' => $errors];
    }

    public function isRunning(): bool
    {
        return $this->started && !$this->failed;
    }

    /**
     * Ends the opener and closes every root without waiting for its canceled read. An answer
     * the opener already printed but no pass adopted, such as one after a failed root, holds a
     * handle in this process, so it is read without waiting and its handle closed.
     */
    public function stop(): void
    {
        if ($this->started && $this->opener->isPending()) {
            foreach ($this->opener->answers(0.0) as $answer) {
                if ($answer['handle'] > 0) {
                    $this->binding?->close($answer['handle']);
                }
            }
        }
        $this->opener->stop();
        foreach ($this->watched as $root) {
            $this->binding?->close($root['handle']);
        }
        $this->watched = [];
        $this->started = false;
    }

    /**
     * Arms a read on each root the opener answered for, in path order. A root that did not
     * open, or whose read could not be armed, fails the backend.
     *
     * @param list<array{handle: int, error: int}> $answers
     * @param list<string> $errors
     */
    private function adopt(array $answers, array &$errors): void
    {
        foreach ($answers as $answer) {
            $index = $this->nextAnswer++;
            $path = $this->paths[$index] ?? '';
            if ($answer['handle'] <= 0) {
                $line = $this->openFailure($path, $answer['error']);
                if (!in_array($line, $errors, true)) {
                    $errors[] = $line;
                }
                $this->failed = true;
                continue;
            }
            if ($this->failed || $this->binding === null) {
                $this->binding?->close($answer['handle']);
                continue;
            }

            $extended = true;
            $error = $this->binding->arm($answer['handle'], true);
            if ($error !== 0) {
                // Network shares refuse the extended class, so the root reads without kinds.
                $extended = false;
                $error = $this->binding->arm($answer['handle'], false);
            }
            if ($error !== 0) {
                $this->binding->close($answer['handle']);
                $this->failed = true;
                $errors[] = sprintf('Could not watch %s, because Windows refused to report its changes (%s).', $path, self::errorLabel($error));
                continue;
            }
            $this->watched[$index] = ['handle' => $answer['handle'], 'extended' => $extended];
        }
    }

    /**
     * Collects every completed read, turns it into lines and arms the next read. An empty
     * read is an overflow, and a failed one ends the backend.
     *
     * @param list<string> $events
     * @param list<string> $errors
     */
    private function drain(array &$events, array &$errors): void
    {
        $binding = $this->binding;
        if ($binding === null) {
            return;
        }

        foreach ($this->watched as $index => $root) {
            $read = $binding->collect($root['handle']);
            if ($read === null) {
                continue;
            }
            $path = $this->paths[$index];
            if ($read['error'] !== 0 && $read['error'] !== self::ERROR_NOTIFY_ENUM_DIR) {
                $binding->close($root['handle']);
                unset($this->watched[$index]);
                $this->failed = true;
                $errors[] = sprintf('Stopped watching %s, because Windows ended its change reports (%s).', $path, self::errorLabel($read['error']));

                return;
            }

            if ($read['bytes'] === '') {
                $events[] = 'OVERFLOW|' . $path;
            } else {
                foreach ($this->decode($read['bytes'], $root['extended']) as [$action, $attributes, $name]) {
                    $line = $this->line($path, $root['extended'], $action, $attributes, $name);
                    if ($line !== null) {
                        $events[] = $line;
                    }
                }
            }

            $error = $binding->arm($root['handle'], $root['extended']);
            if ($error !== 0) {
                $binding->close($root['handle']);
                unset($this->watched[$index]);
                $this->failed = true;
                $errors[] = sprintf('Stopped watching %s, because Windows refused to report its changes again (%s).', $path, self::errorLabel($error));

                return;
            }
        }
    }

    /**
     * The entries of one notification buffer as action, attributes and UTF-8 name. A plain
     * entry carries no attributes, so they read 0. A malformed tail is dropped.
     *
     * @return list<array{int, int, string}>
     */
    private function decode(string $bytes, bool $extended): array
    {
        $length = strlen($bytes);
        $header = $extended ? 84 : 12;
        $entries = [];
        $offset = 0;
        while ($offset + $header <= $length) {
            /** @var array{next: int, action: int} $fields */
            $fields = unpack('Vnext/Vaction', $bytes, $offset);
            /** @var array{1: int} $size */
            $size = unpack('V', $bytes, $offset + ($extended ? 80 : 8));
            $attributes = 0;
            if ($extended) {
                /** @var array{1: int} $attributeField */
                $attributeField = unpack('V', $bytes, $offset + 56);
                $attributes = $attributeField[1];
            }
            $nameBytes = substr($bytes, $offset + $header, $size[1]);
            $entries[] = [$fields['action'], $attributes, mb_convert_encoding($nameBytes, 'UTF-8', 'UTF-16LE')];
            if ($fields['next'] <= 0) {
                break;
            }
            $offset += $fields['next'];
        }

        return $entries;
    }

    /**
     * The `<events>|<path>` line for one entry, or null for an entry that FILESYSTEM_WATCHING.md
     * "The line vocabulary" or "The Windows backend" drops: a modified directory, an unknown
     * action, the app's own temporary and trash paths, a system folder, a write probe, and Samba's
     * temporary folder names.
     */
    private function line(string $root, bool $extended, int $action, int $attributes, string $name): ?string
    {
        $event = self::EVENTS[$action] ?? null;
        if ($event === null || $name === '') {
            return null;
        }
        $isDirectory = $extended && ($attributes & self::FILE_ATTRIBUTE_DIRECTORY) !== 0;
        if ($isDirectory && $action === self::ACTION_MODIFIED) {
            return null;
        }

        $relative = PathNormalizer::toUnix($name);
        foreach (explode('/', $relative) as $segment) {
            if (str_starts_with($segment, self::SAMBA_TEMPORARY_PREFIX)) {
                return null;
            }
        }
        $path = rtrim($root, '/\\') . '/' . $relative;
        if (TempDirectoryNames::isInsideOutputTemp($relative)
            || TrashDirectoryNames::isInsideTrash($relative)
            || SystemFolderNames::isInsideSystemFolder($relative)
            || TempDirectoryNames::isWriteProbe($path)) {
            return null;
        }

        $kind = match (true) {
            !$extended => ',KIND_UNKNOWN',
            $isDirectory => ',ISDIR',
            default => '',
        };

        return $event . $kind . '|' . $path;
    }

    /** The diagnostic line for a root the opener could not open. */
    private function openFailure(string $path, int $error): string
    {
        if ($error === DirectoryHandleOpener::NOT_ANSWERED) {
            return sprintf(
                'Could not watch %s, because opening it did not finish within %d s.',
                $path,
                (int) ChildProcessDirectoryHandleOpener::PATIENCE_SECONDS,
            );
        }
        if ($error === DirectoryHandleOpener::NOT_STARTED) {
            return sprintf(
                'Could not watch the library folders, because the PHP process that opens them did not start within %d s.',
                (int) SettingsRegistry::CHILD_START_SECONDS,
            );
        }
        if ($error === DirectoryHandleOpener::ENDED) {
            return 'Could not watch ' . $path . ', because the PHP process that opens it ended without an answer.';
        }

        $line = sprintf('Could not watch %s, because Windows could not open it (%s).', $path, self::errorLabel($error));
        if ($error === self::ERROR_ACCESS_DENIED && preg_match('#^[/\\\\]{2}[^/\\\\]#', $path) === 1) {
            $shape = InstallShape::current();
            $line .= $shape === InstallShape::Service
                ? ' The Windows service runs as a built-in Windows account unless it was told otherwise, and'
                    . ' that account has no credentials for a share. Reinstall the service under an account that'
                    . ' can open it, with install-service.ps1 -ServiceAccount.'
                : ' ' . PathReachability::shareAccountAdvice($shape);
        }

        return $line;
    }

    /** A Win32 error as `error 5, access denied`, or as its number alone when unnamed. */
    private static function errorLabel(int $error): string
    {
        $name = self::ERROR_NAMES[$error] ?? null;

        return $name === null ? 'error ' . $error : 'error ' . $error . ', ' . $name;
    }
}
