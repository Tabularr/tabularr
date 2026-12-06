<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

use App\Core\Utils\Json;

/**
 * Answers that a `php -S` server keeps from one of its requests to the next, as a FrankenPHP worker
 * keeps them in its statics.
 *
 * A FrankenPHP worker boots once and keeps every static for its life, so an answer that costs a
 * write or a process, such as whether a folder takes files or which Windows this is, is asked once
 * per worker. `php -S` runs every request from scratch in one long-lived process, so the same
 * answers were asked again on every request, which cost about a second a page on Windows. This
 * keeps them in a small file of the server's own, named for its process, its port, and the time it
 * started, so a request finds what an earlier request of the same server learned, and a new server
 * starts with nothing even when the system gives it an old server's process ID on the same port.
 * The preview launcher hands each server it starts that time in {@see STARTED_ENV}, and a server
 * on Linux started some other way reads its own start from `/proc/self/stat`.
 *
 * Outside `php -S` it holds nothing and keeps nothing, so FrankenPHP, the CLI, and the workers
 * behave as they did. A caller keeps only an answer that would not change while the server runs,
 * such as a yes from a folder, and asks a failure again on the next request.
 */
final class ServerProcessMemo
{
    /** The folder under the system temp folder that holds each server's file. */
    public const string FOLDER = 'tabularr-php-server';

    /** The environment variable that holds the time the preview launcher started this server. */
    public const string STARTED_ENV = 'TABULARR_PHP_SERVER_STARTED';

    /** How old a file of a server that is gone must be before a new server deletes it. */
    private const int STALE_SECONDS = 86400;

    /** @var array<string, string>|null What the file held, read once per request. */
    private ?array $values = null;

    public function __construct(
        private readonly string $sapi,
        private readonly string $file,
    ) {}

    /** The memo of the server this request runs in, or one that keeps nothing outside `php -S`. */
    public static function forThisProcess(): self
    {
        if (PHP_SAPI !== 'cli-server') {
            return new self(PHP_SAPI, '');
        }
        $port = $_SERVER['SERVER_PORT'] ?? '';

        return new self(
            PHP_SAPI,
            self::fileFor(sys_get_temp_dir(), (int) getmypid(), is_scalar($port) ? (string) $port : '', self::startOfThisServer()),
        );
    }

    /**
     * The file of the server with this process ID and port that started at the given time, under
     * the temp folder. Each part keeps only its letters and digits, so a handed value cannot name
     * a file outside the folder, and a server whose start is unknown is named by its process and port.
     */
    public static function fileFor(string $tempFolder, int $processId, string $port, string $started): string
    {
        $started = (string) preg_replace('/[^0-9A-Za-z]/', '', $started);

        return rtrim($tempFolder, '/\\') . DIRECTORY_SEPARATOR . self::FOLDER . DIRECTORY_SEPARATOR
            . $processId . '-' . preg_replace('/\D/', '', $port) . ($started !== '' ? '-' . $started : '') . '.json';
    }

    /** The value a launcher hands a server it starts at the given time: the time in whole microseconds. */
    public static function startStamp(float $now): string
    {
        return sprintf('%.0f', $now * 1_000_000);
    }

    /**
     * The time this server started, as its launcher handed it, or as Linux keeps it for the
     * process, or an empty string where neither tells.
     */
    private static function startOfThisServer(): string
    {
        $handed = getenv(self::STARTED_ENV);
        if (is_string($handed) && trim($handed) !== '') {
            return $handed;
        }
        $stat = is_readable('/proc/self/stat') ? @file_get_contents('/proc/self/stat') : false;
        if (!is_string($stat) || !str_contains($stat, ')')) {
            return '';
        }
        // The fields after the name in parentheses start at the third, and the start is the 22nd.
        $fields = explode(' ', trim(substr($stat, (int) strrpos($stat, ')') + 1)));

        return $fields[19] ?? '';
    }

    /** Whether this process is a `php -S` server, the one kind of process that keeps answers here. */
    public function isActive(): bool
    {
        return $this->sapi === 'cli-server';
    }

    /** The answer an earlier request of this server kept under the key, or null. */
    public function get(string $key): ?string
    {
        if (!$this->isActive()) {
            return null;
        }

        return $this->read()[$key] ?? null;
    }

    /** Keeps an answer for the later requests of this server. A file that cannot be written keeps nothing, and the next request asks again. */
    public function put(string $key, string $value): void
    {
        if (!$this->isActive()) {
            return;
        }
        $values = $this->read();
        if (($values[$key] ?? null) === $value) {
            return;
        }
        $values[$key] = $value;
        $this->values = $values;
        $folder = dirname($this->file);
        if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
            return;
        }
        if (!is_file($this->file)) {
            $this->removeStale($folder);
        }
        $encoded = Json::encodeStored($values);
        if ($encoded !== null) {
            @file_put_contents($this->file, $encoded, LOCK_EX);
        }
    }

    /** @return array<string, string> */
    private function read(): array
    {
        if ($this->values !== null) {
            return $this->values;
        }
        $this->values = [];
        $raw = is_file($this->file) ? @file_get_contents($this->file) : false;
        $decoded = is_string($raw) ? Json::decodeStored($raw, $error) : null;
        if (is_array($decoded)) {
            foreach ($decoded as $key => $value) {
                if (is_string($key) && is_string($value)) {
                    $this->values[$key] = $value;
                }
            }
        }

        return $this->values;
    }

    /** Deletes the files of servers that stopped a day or more ago, so the folder does not grow. */
    private function removeStale(string $folder): void
    {
        foreach (glob($folder . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
            $changed = @filemtime($file);
            if ($file !== $this->file && $changed !== false && $changed < time() - self::STALE_SECONDS) {
                @unlink($file);
            }
        }
    }
}
