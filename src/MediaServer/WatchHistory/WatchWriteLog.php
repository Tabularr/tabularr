<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * When the app itself wrote a state, by the server's clock, for one connection.
 *
 * A server dates a written play as today's, so without this a restore would take what an earlier
 * one wrote for a play after the save. A line goes in before an item's first request and one after
 * its last, so a run that died between them is recognized too. It holds ids and times, and no name.
 */
final class WatchWriteLog
{
    /** How far a server's date may lie outside the span in which the app wrote, in seconds. */
    private const int SLACK_SECONDS = 5;

    /** How long a write that was never ended may have gone on. */
    private const int UNENDED_SECONDS = 600;

    /** @var array<string, array<int, int|null>> last second by first second, by account and item */
    private array $spans = [];

    /** @param resource $handle */
    private function __construct(private $handle) {}

    /** @return Result<self> */
    public static function open(string $path, PrivateDataFile $privateFile): Result
    {
        $privateFile->createEmpty($path);
        $known = is_file($path) ? @file_get_contents($path) : '';
        $handle = @fopen($path, 'ab');
        if ($known === false || $handle === false) {
            return Result::fileSystemFailure('The list of what was written, ' . LogText::path($path) . ', could not be opened, so nothing is written.')->withCategory(LogCategory::forClass(self::class));
        }
        $log = new self($handle);
        foreach (explode("\n", $known) as $line) {
            $row = Json::decodeValue($line, $error);
            if (is_array($row) && count($row) === 4) {
                $log->learn(Cast::toString($row[0]) . ' ' . Cast::toString($row[1]), Cast::toInt($row[2]), Cast::toIntOrNull($row[3]));
            }
        }

        return Result::successWithObject($log, '', LogLevel::Debug);
    }

    /** Says that an item is about to be written. False when it could not be noted, and then it must not be. */
    public function begin(string $accountId, WatchItem $item, int $at): bool
    {
        return $this->add($accountId, $item, $at, null);
    }

    /** Says that the write begun at `$beganAt` is over. */
    public function end(string $accountId, WatchItem $item, int $beganAt, int $at): bool
    {
        return $this->add($accountId, $item, $beganAt, $at);
    }

    /** Whether the app wrote this account's state of the item at that second of the server's. */
    public function wrote(string $accountId, WatchItem $item, ?int $at): bool
    {
        if ($at === null) {
            return false;
        }
        foreach (self::keys($item) as $key) {
            foreach ($this->spans[$accountId . ' ' . $key] ?? [] as $first => $last) {
                $until = $last === null ? $first + self::UNENDED_SECONDS : $last + self::SLACK_SECONDS;
                if ($at >= $first - self::SLACK_SECONDS && $at <= $until) {
                    return true;
                }
            }
        }

        return false;
    }

    private function add(string $accountId, WatchItem $item, int $beganAt, ?int $endedAt): bool
    {
        $lines = '';
        foreach (self::keys($item) as $key) {
            $this->learn($accountId . ' ' . $key, $beganAt, $endedAt);
            // A line begins with its line end, so one a full disk cut off takes no other with it.
            $lines .= "\n" . Json::encodeValue([$accountId, $key, $beganAt, $endedAt]);
        }

        return @fwrite($this->handle, $lines) === strlen($lines) && fflush($this->handle);
    }

    private function learn(string $key, int $beganAt, ?int $endedAt): void
    {
        $this->spans[$key][$beganAt] = $endedAt ?? $this->spans[$key][$beganAt] ?? null;
    }

    /** @return list<string> an order change keeps the id and replaces the key, and two libraries share the key */
    private static function keys(WatchItem $item): array
    {
        return ['i' . $item->remoteId, 'k' . $item->stateKey];
    }
}
