<?php

declare(strict_types=1);

namespace App\Library\Watch;

/**
 * The FFI binding to `kernel32` for watching, and the only class that calls it for that.
 * A handle is declared `intptr_t`, so every handle crosses into PHP as an int, because a
 * `void *` handle cast to an integer dereferenced it and killed the process with 0xC0000005
 * on 2026-10-25. The opener child's script lives here too, because it is the other half of
 * the same binding.
 *
 * A close cancels the read and never waits for it, because a wait after `CancelIoEx` blocked
 * 17.2 s on a share that stopped answering. The read's `OVERLAPPED` and buffer stay allocated
 * until the kernel completes the canceled read, since it writes into both until then.
 *
 * Every call is `@`-suppressed and caught, for the reason {@see \App\Core\Utils\ProcessUtils}
 * gives: the CLI bootstrap's error handler exits on a warning before a catch can run.
 */
final class Kernel32DirectoryChanges implements DirectoryChangeBinding
{
    /**
     * The child that opens each root and duplicates its handle into the parent. `$argv[1]`
     * is the parent's pid, and each later argument is a root as `CreateFileW` takes it,
     * UTF-8 encoded. It prints `<handle> 0` or `-1 <error>` per root, in order, and waits
     * 200 ms before it exits, because Windows can drop a socket write still in flight when
     * the writer exits. The open asks for list access with every share mode, and for backup
     * semantics and overlapped reads, which a directory handle needs to be watched.
     */
    public const string OPENER_SCRIPT = '$k = FFI::cdef("typedef intptr_t HANDLE;'
        . ' HANDLE CreateFileW(const void *n, uint32_t a, uint32_t s, void *sa, uint32_t d, uint32_t f, HANDLE t);'
        . ' HANDLE OpenProcess(uint32_t a, int i, uint32_t p);'
        . ' int DuplicateHandle(HANDLE sp, HANDLE s, HANDLE dp, HANDLE *d, uint32_t a, int i, uint32_t o);'
        . ' HANDLE GetCurrentProcess(void); uint32_t GetLastError(void);'
        . ' int MultiByteToWideChar(uint32_t cp, uint32_t f, const char *s, int n, void *w, int wn);", "kernel32.dll");'
        . ' $parent = $k->OpenProcess(0x40, 0, (int) $argv[1]);'
        . ' $parentError = $parent === 0 ? $k->GetLastError() : 0;'
        . ' foreach (array_slice($argv, 2) as $p) {'
        . ' $n = $k->MultiByteToWideChar(65001, 0, $p, -1, null, 0);'
        . ' $w = $k->new("uint16_t[" . max(1, $n) . "]");'
        . ' $k->MultiByteToWideChar(65001, 0, $p, -1, $w, $n);'
        . ' $h = $k->CreateFileW($w, 1, 7, null, 3, 0x42000000, 0);'
        . ' if ($h === -1) { $line = "-1 " . $k->GetLastError(); }'
        . ' elseif ($parent === 0) { $line = "-1 " . $parentError; }'
        . ' else { $out = $k->new("HANDLE");'
        . ' $line = $k->DuplicateHandle($k->GetCurrentProcess(), $h, $parent, FFI::addr($out), 0, 0, 3) !== 0'
        . ' ? $out->cdata . " 0" : "-1 " . $k->GetLastError(); }'
        . ' if (@fwrite(STDOUT, $line . "\n") === false) { exit(1); }'
        . ' }'
        . ' usleep(200000);';

    /** The declarations every watch call needs. */
    private const string DECLARATIONS = 'typedef intptr_t HANDLE;
        typedef struct { uintptr_t Internal; uintptr_t InternalHigh; uint32_t Offset; uint32_t OffsetHigh; HANDLE hEvent; } OVERLAPPED;
        HANDLE CreateEventW(void *attributes, int manualReset, int initialState, const void *name);
        int ResetEvent(HANDLE event);
        int ReadDirectoryChangesW(HANDLE directory, void *buffer, uint32_t length, int subtree, uint32_t filter, uint32_t *returned, OVERLAPPED *overlapped, void *routine);
        int GetOverlappedResult(HANDLE file, OVERLAPPED *overlapped, uint32_t *transferred, int wait);
        uint32_t WaitForMultipleObjects(uint32_t count, const HANDLE *handles, int waitAll, uint32_t milliseconds);
        int CancelIoEx(HANDLE file, OVERLAPPED *overlapped);
        int CloseHandle(HANDLE object);
        uint32_t GetLastError(void);';

    /**
     * The extended read, bound on its own because Windows before 10 version 1709 lacks it.
     * The `OVERLAPPED` is a `void *` here, because a struct declared in another scope is a
     * different type to FFI.
     */
    private const string EXTENDED_DECLARATION = 'typedef intptr_t HANDLE;
        int ReadDirectoryChangesExW(HANDLE directory, void *buffer, uint32_t length, int subtree, uint32_t filter, uint32_t *returned, void *overlapped, void *routine, int informationClass);';

    /** The largest buffer a read on a network path accepts. */
    private const int BUFFER_BYTES = 65536;

    /** File and folder names, size and last write, under the whole subtree. */
    private const int NOTIFY_FILTER = 0x1 | 0x2 | 0x8 | 0x10;

    private const int READ_DIRECTORY_NOTIFY_EXTENDED_INFORMATION = 2;

    /** The `OVERLAPPED.Internal` status of a read still in flight. */
    private const int STATUS_PENDING = 0x103;

    /** The error an arm reports when the binding itself failed, ERROR_GEN_FAILURE. */
    private const int ERROR_GEN_FAILURE = 31;

    private static self|false|null $shared = null;

    /**
     * The read state of each armed directory, keyed by handle.
     *
     * @var array<int, array{event: int, overlapped: \FFI\CData, buffer: \FFI\CData}>
     */
    private array $reads = [];

    /**
     * Canceled reads whose memory the kernel may still write into, kept until each completes.
     *
     * @var list<array{event: int, overlapped: \FFI\CData, buffer: \FFI\CData}>
     */
    private array $canceled = [];

    private function __construct(
        private readonly \FFI $kernel32,
        private readonly ?\FFI $extended,
    ) {}

    /**
     * The binding for this process, loaded once, or null when FFI cannot reach `kernel32`.
     * FFI may be missing, disabled, or limited to preload outside the CLI.
     */
    public static function shared(): ?self
    {
        if (self::$shared === null) {
            self::$shared = self::load() ?? false;
        }

        return self::$shared === false ? null : self::$shared;
    }

    private static function load(): ?self
    {
        if (!extension_loaded('ffi') || !class_exists(\FFI::class)) {
            return null;
        }

        try {
            $kernel32 = @\FFI::cdef(self::DECLARATIONS, 'kernel32.dll');
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A process whose FFI cannot reach kernel32 cannot watch, which the capability reports.
            return null;
        }

        try {
            $extended = @\FFI::cdef(self::EXTENDED_DECLARATION, 'kernel32.dll');
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // Every read then uses ReadDirectoryChangesW and carries no kind.
            $extended = null;
        }

        return new self($kernel32, $extended);
    }

    #[\Override]
    public function arm(int $directory, bool $extended): int
    {
        $this->releaseCompleted();
        try {
            $read = $this->reads[$directory] ?? $this->allocate();
            if ($read === null) {
                return self::ERROR_GEN_FAILURE;
            }
            $this->reads[$directory] = $read;
            $kernel32 = $this->kernel32;
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in load())
            @$kernel32->ResetEvent($read['event']);
            \FFI::memset(\FFI::addr($read['overlapped']), 0, \FFI::sizeof($read['overlapped']));
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            $read['overlapped']->hEvent = $read['event'];

            if ($extended && $this->extended !== null) {
                $binding = $this->extended;
                // @phpstan-ignore method.notFound (bound dynamically by the cdef in load())
                $ok = @$binding->ReadDirectoryChangesExW(
                    $directory,
                    $read['buffer'],
                    self::BUFFER_BYTES,
                    1,
                    self::NOTIFY_FILTER,
                    null,
                    \FFI::addr($read['overlapped']),
                    null,
                    self::READ_DIRECTORY_NOTIFY_EXTENDED_INFORMATION,
                );
            } elseif ($extended) {
                return self::ERROR_INVALID_FUNCTION;
            } else {
                // @phpstan-ignore method.notFound (bound dynamically by the cdef in load())
                $ok = @$kernel32->ReadDirectoryChangesW(
                    $directory,
                    $read['buffer'],
                    self::BUFFER_BYTES,
                    1,
                    self::NOTIFY_FILTER,
                    null,
                    \FFI::addr($read['overlapped']),
                    null,
                );
            }

            return $ok !== 0 ? 0 : $this->lastError();
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // The binding failed rather than the directory, and the backend ends on the error.
            return self::ERROR_GEN_FAILURE;
        }
    }

    #[\Override]
    public function wait(array $directories, int $milliseconds): void
    {
        $events = [];
        foreach (array_slice($directories, 0, 64) as $directory) {
            if (isset($this->reads[$directory])) {
                $events[] = $this->reads[$directory]['event'];
            }
        }
        if ($events === []) {
            usleep(max(0, $milliseconds) * 1000);

            return;
        }

        try {
            $kernel32 = $this->kernel32;
            $handles = $kernel32->new('HANDLE[' . count($events) . ']');
            foreach ($events as $index => $event) {
                // @phpstan-ignore offsetAccess.nonOffsetAccessible (FFI\CData is indexable)
                $handles[$index] = $event;
            }
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in load())
            @$kernel32->WaitForMultipleObjects(count($events), $handles, 0, max(0, $milliseconds));
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A failed wait returns at once, and the caller collects each read itself.
        }
    }

    #[\Override]
    public function collect(int $directory): ?array
    {
        $read = $this->reads[$directory] ?? null;
        if ($read === null) {
            return ['bytes' => '', 'error' => self::ERROR_GEN_FAILURE];
        }

        try {
            // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
            if ($read['overlapped']->Internal === self::STATUS_PENDING) {
                return null;
            }
            $kernel32 = $this->kernel32;
            $transferred = $kernel32->new('uint32_t');
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in load())
            $ok = @$kernel32->GetOverlappedResult($directory, \FFI::addr($read['overlapped']), \FFI::addr($transferred), 0);
            if ($ok === 0) {
                return ['bytes' => '', 'error' => $this->lastError()];
            }
            // @phpstan-ignore property.notFound (a scalar FFI\CData exposes its value as cdata)
            $bytes = $transferred->cdata;
            $bytes = is_int($bytes) ? $bytes : 0;

            return ['bytes' => $bytes > 0 ? \FFI::string($read['buffer'], $bytes) : '', 'error' => 0];
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            return ['bytes' => '', 'error' => self::ERROR_GEN_FAILURE];
        }
    }

    #[\Override]
    public function close(int $directory): void
    {
        $read = $this->reads[$directory] ?? null;
        unset($this->reads[$directory]);
        try {
            $kernel32 = $this->kernel32;
            if ($read !== null) {
                // @phpstan-ignore method.notFound (bound dynamically by the cdef in load())
                @$kernel32->CancelIoEx($directory, \FFI::addr($read['overlapped']));
                $this->canceled[] = $read;
            }
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in load())
            @$kernel32->CloseHandle($directory);
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A handle that cannot be closed is released when the process exits.
        }
        $this->releaseCompleted();
    }

    /**
     * A fresh event, `OVERLAPPED` and buffer for one directory, or null when no event could
     * be created.
     *
     * @return array{event: int, overlapped: \FFI\CData, buffer: \FFI\CData}|null
     */
    private function allocate(): ?array
    {
        $kernel32 = $this->kernel32;
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in load())
        $event = @$kernel32->CreateEventW(null, 1, 0, null);
        if (!is_int($event) || $event === 0) {
            return null;
        }

        return [
            'event' => $event,
            'overlapped' => $kernel32->new('OVERLAPPED'),
            'buffer' => $kernel32->new('char[' . self::BUFFER_BYTES . ']'),
        ];
    }

    /** Frees each canceled read the kernel has completed, and closes its event. */
    private function releaseCompleted(): void
    {
        if ($this->canceled === []) {
            return;
        }

        $pending = [];
        foreach ($this->canceled as $read) {
            try {
                // @phpstan-ignore property.notFound (a struct FFI\CData exposes its fields)
                if ($read['overlapped']->Internal === self::STATUS_PENDING) {
                    $pending[] = $read;
                    continue;
                }
                $kernel32 = $this->kernel32;
                // @phpstan-ignore method.notFound (bound dynamically by the cdef in load())
                @$kernel32->CloseHandle($read['event']);
                // @phpstan-ignore catch.swallowedException
            } catch (\Throwable) {
                // An event that cannot be closed is released when the process exits.
            }
        }
        $this->canceled = $pending;
    }

    private function lastError(): int
    {
        $kernel32 = $this->kernel32;
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in load())
        $error = @$kernel32->GetLastError();

        return is_int($error) ? $error : self::ERROR_GEN_FAILURE;
    }
}
