<?php

declare(strict_types=1);

namespace App\Web\Api\HeldCalls;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Files\FolderListing;
use App\Core\Files\PrivateDataFile;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * The calls of other apps that wait until Tabularr can take them, a file each in
 * `runtime/held-calls`, named so that the oldest sorts first.
 *
 * A call is kept as it arrived, its token included, because it is checked when it is taken up, as
 * any call is. So a file is readable by the service account alone and is deleted as soon as its
 * call was taken up. They are files rather than rows because a call waits exactly when the
 * database takes no writes.
 *
 * @phpstan-type HeldCall array{server: array<string, mixed>, query: array<string, mixed>, post: array<string, mixed>, headers: array<string, mixed>|null, body: string}
 */
final readonly class HeldCallStore
{
    /** How often a call is tried before it is given up. */
    public const int TRIES = 3;

    /** @param ?string $folder The folder, `runtime/held-calls` by default. */
    public function __construct(
        private ?string $folder = null,
        private PrivateDataFile $private = new PrivateDataFile(),
    ) {}

    /**
     * Keeps a call and says whether it did. It keeps none past
     * {@see SettingsRegistry::HELD_CALLS_MAX} calls or
     * {@see SettingsRegistry::HELD_CALLS_MAX_BYTES} bytes, because anybody who reaches Tabularr can
     * send one.
     *
     * @param HeldCall $call
     */
    public function keep(array $call): bool
    {
        $text = Json::encodeValue([...$call, 'body' => base64_encode($call['body'])]);
        if ($text === null) {
            return false;
        }
        $folder = $this->folder();
        if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
            return false;
        }
        $waiting = $this->names();
        $bytes = array_sum(array_map(static fn(string $name): int => (int) @filesize($folder . '/' . $name), $waiting));
        if (count($waiting) >= SettingsRegistry::HELD_CALLS_MAX || $bytes + strlen($text) > SettingsRegistry::HELD_CALLS_MAX_BYTES) {
            return false;
        }
        // Written under a name the reader passes by and then renamed, so a half-written call is never read.
        $name = sprintf('%020d-%s', (int) (microtime(true) * 1_000_000), bin2hex(random_bytes(6)));
        $partial = $folder . '/' . $name . '.part';
        $this->private->createEmpty($partial);
        if (@file_put_contents($partial, $text) === strlen($text) && @rename($partial, $folder . '/' . $name . '.0.json')) {
            return true;
        }
        @unlink($partial);

        return false;
    }

    /** @return list<string> the names of the calls that wait, the oldest first */
    public function names(): array
    {
        $found = @FolderListing::scan($this->folder());

        return array_values(array_filter($found === false ? [] : $found, static fn(string $name): bool => preg_match('/^\d{20}-[0-9a-f]{12}\.\d\.json$/', $name) === 1));
    }

    /**
     * Takes a call to try it, and counts the try in the file's name first, so a call that ends the
     * process that takes it up is given up after {@see TRIES} tries too.
     *
     * @return array{name: string, tries: int, call: HeldCall}|null null when the file is gone or unreadable
     */
    public function take(string $name): ?array
    {
        $tries = (int) substr($name, -6, 1) + 1;
        $taken = substr($name, 0, -6) . $tries . '.json';
        if (!@rename($this->folder() . '/' . $name, $this->folder() . '/' . $taken)) {
            return null;
        }
        $fields = Json::decodeObjectOrEmpty((string) @file_get_contents($this->folder() . '/' . $taken));
        $body = base64_decode(Cast::toString($fields['body'] ?? ''), true);
        if (!is_array($fields['server'] ?? null) || $body === false) {
            $this->forget($taken);

            return null;
        }

        return ['name' => $taken, 'tries' => $tries, 'call' => [
            'server' => Cast::toStringKeyedArray($fields['server']),
            'query' => Cast::toStringKeyedArray($fields['query'] ?? []),
            'post' => Cast::toStringKeyedArray($fields['post'] ?? []),
            'headers' => is_array($fields['headers'] ?? null) ? Cast::toStringKeyedArray($fields['headers']) : null,
            'body' => $body,
        ]];
    }

    public function forget(string $name): void
    {
        @unlink($this->folder() . '/' . $name);
    }

    private function folder(): string
    {
        return $this->folder ?? AppDataRoot::runtimeDir() . '/' . AppDataRoot::HELD_CALLS_FOLDER;
    }
}
