<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\AppDataRoot;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;

/**
 * The long reads of a library file that a page waits for, such as the subtitles of a video, its
 * waveform, and the speech in its sound, so a task that moves the file on Windows can end them.
 *
 * A read runs inside {@see during()}, which writes the file's path into a folder of the runtime
 * directory and holds a lock beside it while the read runs. {@see letGoOf()} runs in the process that
 * moves the file: it leaves a stop mark beside each read of that file, which the read's own program
 * watch finds, and waits for the lock. The system releases a lock when its holder dies, so a read
 * whose process was killed holds nobody up.
 *
 * Only Windows refuses to move a file that is being read, so nothing is written anywhere else.
 */
readonly class PageReads
{
    /** The folder inside the runtime directory. */
    public const string FOLDER = AppDataRoot::PAGE_READS_FOLDER;

    /** How long a move waits for a read to end, in milliseconds. */
    private const int WAIT_MS = 5000;

    private const int POLL_MS = 25;

    private const string PATH_SUFFIX = '.path';
    private const string LOCK_SUFFIX = AppDataRoot::LOCK_SUFFIX;
    private const string STOP_SUFFIX = '.stop';

    /** @param string|null $runtimeDir the runtime directory, or null for the data root's own */
    public function __construct(
        private LoggerInterface $logger,
        private ?HostPlatform   $host = null,
        private ?string         $runtimeDir = null,
    ) {}

    /**
     * Runs `$read`, which reads `$path`, and hands it a question to ask while its program runs:
     * whether a task wants to move the file now. A read that hears yes ends its program.
     *
     * @template T
     * @param \Closure(\Closure(): bool): T $read
     * @return T
     */
    public function during(string $path, \Closure $read): mixed
    {
        $entry = $this->isWindows() ? $this->open($path) : null;
        if ($entry === null) {
            return $read(static fn(): bool => false);
        }
        ['name' => $name, 'lock' => $lock] = $entry;
        try {
            return $read(static function () use ($name): bool {
                clearstatcache(true, $name . self::STOP_SUFFIX);

                return is_file($name . self::STOP_SUFFIX);
            });
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            self::remove($name);
        }
    }

    /** Ends the reads of this file, or of every file inside this folder, and waits until they let go of it. */
    public function letGoOf(string $path): void
    {
        if (!$this->isWindows()) {
            return;
        }
        $asked = $this->ask($path);
        $deadline = hrtime(true) + self::WAIT_MS * 1_000_000;
        while ($asked !== []) {
            foreach (array_keys($asked) as $name) {
                if (self::hasEnded($name)) {
                    $this->logger->debug('A page\'s read of ' . LogText::path($asked[$name]) . ' ended, so the file can be moved.', LogCategory::forClass(self::class));
                    unset($asked[$name]);
                }
            }
            if ($asked === [] || hrtime(true) > $deadline) {
                break;
            }
            usleep(self::POLL_MS * 1000);
        }
        foreach ($asked as $read) {
            $this->logger->notice('A page still reads ' . LogText::path($read) . ', so Windows may refuse to move it.', LogCategory::forClass(self::class));
        }
    }

    /**
     * Leaves a stop mark beside each read of this file, or of a file inside this folder.
     *
     * @return array<string, string> the path each of them reads, by the name of its files
     */
    private function ask(string $path): array
    {
        $asked = [];
        foreach ((array) glob($this->folder() . '/*' . self::PATH_SUFFIX) as $file) {
            $read = (string) @file_get_contents((string) $file);
            if ($read === '' || !PathNormalizer::isAncestorOrEqualOnDisk($path, $read)) {
                continue;
            }
            $name = substr((string) $file, 0, -strlen(self::PATH_SUFFIX));
            @touch($name . self::STOP_SUFFIX);
            $asked[$name] = $read;
        }

        return $asked;
    }

    /** @return array{name: string, lock: resource}|null null when the runtime directory takes no file, which is no reason to read nothing */
    private function open(string $path): ?array
    {
        $folder = $this->folder();
        if (!is_dir($folder)) {
            @mkdir($folder, 0775, true);
        }
        $name = $folder . '/' . getmypid() . '-' . bin2hex(random_bytes(6));
        (new PrivateDataFile())->createEmpty($name . self::LOCK_SUFFIX);
        $lock = @fopen($name . self::LOCK_SUFFIX, 'ce');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return null;
        }
        // The path is written once the lock is held, so a move never takes a read that starts for one that ended.
        if (@file_put_contents($name . self::PATH_SUFFIX, PathNormalizer::normalize($path)) === false) {
            fclose($lock);
            self::remove($name);

            return null;
        }

        return ['name' => $name, 'lock' => $lock];
    }

    /** Whether no process holds the lock of this read. What an ended read left behind goes with the answer. */
    private static function hasEnded(string $name): bool
    {
        $lock = @fopen($name . self::LOCK_SUFFIX, 'ce');
        if ($lock !== false) {
            $free = flock($lock, LOCK_EX | LOCK_NB);
            fclose($lock);
            if (!$free) {
                return false;
            }
        }
        self::remove($name);

        return true;
    }

    private static function remove(string $name): void
    {
        foreach ([self::PATH_SUFFIX, self::STOP_SUFFIX, self::LOCK_SUFFIX] as $suffix) {
            @unlink($name . $suffix);
        }
    }

    private function folder(): string
    {
        return rtrim($this->runtimeDir ?? AppDataRoot::runtimeDir(), '/\\') . '/' . self::FOLDER;
    }

    private function isWindows(): bool
    {
        return ($this->host ?? HostPlatform::current())->isWindows();
    }
}
