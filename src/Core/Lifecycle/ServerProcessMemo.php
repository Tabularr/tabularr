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
 * keeps them in a small file of the server's own, named for its process and its port, so a
 * request finds what an earlier request of the same server learned, and a new server, or one that
 * a reused process number would otherwise confuse, starts with nothing.
 *
 * Outside `php -S` it holds nothing and keeps nothing, so FrankenPHP, the CLI, and the workers
 * behave as they did. A caller keeps only an answer that would not change while the server runs,
 * such as a yes from a folder, and asks a failure again on the next request.
 */
final class ServerProcessMemo
{
    /** The folder under the system temp folder that holds each server's file. */
    public const string FOLDER = 'tabularr-php-server';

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
        $port = $_SERVER['SERVER_PORT'] ?? '';

        return new self(
            PHP_SAPI,
            rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . self::FOLDER . DIRECTORY_SEPARATOR
                . getmypid() . '-' . (is_scalar($port) ? preg_replace('/\D/', '', (string) $port) : '') . '.json',
        );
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
