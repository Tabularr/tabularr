<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\AppDataRoot;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * The triggers whose app may have saved its webhook after Tabularr stopped waiting for it.
 *
 * Sonarr, Radarr, and Lidarr test a webhook's address before they save it, and Tabularr waits 40
 * seconds for that save. When the wait runs out, Tabularr takes back the token it sent and keeps the
 * trigger on the token the app held before, but a slow app can still finish the save afterwards, and
 * it then holds the address Tabularr asked for with a token Tabularr refuses. Tabularr cannot read the
 * token an app holds, so {@see SetupTriggers} marks the trigger here when a wait runs out, and the next
 * Update Webhooks or the next save of Setup's Automation step writes that app's webhook again,
 * whatever address it shows, and forgets the mark once the app saved in time.
 *
 * The record is a list of trigger uids in a file of the runtime folder, because losing it loses only
 * a second write of one webhook. Every change reads and writes the file under an exclusive lock, so
 * two requests that change it at once keep both changes.
 */
final readonly class UnconfirmedWebhookSaves
{
    public const string FILE_NAME = AppDataRoot::UNCONFIRMED_WEBHOOK_SAVES;

    public function __construct(private string $path) {}

    /** The record of the active data root. */
    public static function atDataRoot(): self
    {
        return new self(AppDataRoot::runtimeDir() . '/' . self::FILE_NAME);
    }

    /** Whether the app of this trigger may hold a webhook whose token Tabularr took back. */
    public function has(string $triggerUid): bool
    {
        clearstatcache(true, $this->path);
        if (!is_file($this->path)) {
            return false;
        }

        return in_array($triggerUid, self::uids((string) @file_get_contents($this->path)), true);
    }

    /**
     * Marks the trigger whose app did not save its webhook within the wait.
     *
     * @return Result<null>
     */
    public function mark(string $triggerUid): Result
    {
        return $this->change(static fn(array $uids): array => array_values(array_unique([...$uids, $triggerUid])));
    }

    /**
     * Forgets the mark once the app saved its webhook within the wait.
     *
     * @return Result<null>
     */
    public function forget(string $triggerUid): Result
    {
        if (!$this->has($triggerUid)) {
            return Result::success('No mark to forget.', LogLevel::Debug);
        }

        return $this->change(static fn(array $uids): array => array_values(array_filter($uids, static fn(string $uid): bool => $uid !== $triggerUid)));
    }

    /**
     * Reads the list, changes it, and writes it back under one exclusive lock.
     *
     * @param \Closure(list<string>): list<string> $change
     * @return Result<null>
     */
    private function change(\Closure $change): Result
    {
        $folder = dirname($this->path);
        if (!is_dir($folder) && !@mkdir($folder, 0750, true) && !is_dir($folder)) {
            return Result::fileSystemFailure('Could not create ' . LogText::path($folder) . ' for the record of the webhooks an app saved late.');
        }
        $handle = @fopen($this->path, 'c+');
        if ($handle === false) {
            return Result::fileSystemFailure('Could not open the record of the webhooks an app saved late, ' . LogText::path($this->path) . '.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return Result::fileSystemFailure('Could not lock the record of the webhooks an app saved late, ' . LogText::path($this->path) . '.');
            }
            $uids = $change(self::uids((string) stream_get_contents($handle)));
            $text = $uids === [] ? '' : (Json::encodeValue($uids) ?? '') . "\n";
            if (!ftruncate($handle, 0) || !rewind($handle) || ($text !== '' && fwrite($handle, $text) !== strlen($text))) {
                return Result::fileSystemFailure('Could not write the record of the webhooks an app saved late, ' . LogText::path($this->path) . '.');
            }

            return Result::success('Recorded the webhooks an app may have saved late.', LogLevel::Debug);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return list<string> */
    private static function uids(string $text): array
    {
        $decoded = Json::decodeArrayOrEmpty($text);

        return array_values(array_filter($decoded, static fn(mixed $uid): bool => is_string($uid) && $uid !== ''));
    }
}
