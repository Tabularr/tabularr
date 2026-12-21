<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Config\AppDataRoot;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * The record that a start moved Tabularr to the port a person set in `server.port`, kept until the
 * webhooks that Setup's Automation step added in other apps follow it.
 *
 * `bin/provision.php` writes it when config.json names another port than the last Caddyfile
 * served. It keeps every port Tabularr served before, because a webhook can still call any of
 * them when the port changed twice before anyone moved the webhooks, and a port changed back to one
 * of them leaves that one off. It also keeps the connections a move already reached, so the offer
 * on Settings, Status names only the apps that are left without asking any app, and a later port
 * change forgets them, because each then calls a former port again. Settings, Status reads it through
 * {@see \App\Web\Setup\SetupWebhookPortMove}, which offers to move the webhooks and clears the
 * record once every app answered. It sits in the runtime folder, because losing it loses an offer
 * and nothing else.
 */
final class PortChangeNotice
{
    public const string FILE_NAME = AppDataRoot::PORT_CHANGED;

    public function __construct(private readonly string $path) {}

    /** The record of the active data root. */
    public static function atDataRoot(): self
    {
        return new self(AppDataRoot::runtimeDir() . '/' . self::FILE_NAME);
    }

    /**
     * Records that Tabularr serves `$to` now, where the last start served `$from`.
     *
     * @return Result<null>
     */
    public function record(int $from, int $to, DateTimeImmutable $at): Result
    {
        $former = $this->read()['from'] ?? [];
        $former[] = $from;
        $former = array_values(array_unique(array_filter($former, static fn(int $port): bool => $port !== $to)));
        sort($former);
        if ($former === []) {
            return $this->clear();
        }
        $folder = dirname($this->path);
        if (!is_dir($folder) && !@mkdir($folder, 0750, true) && !is_dir($folder)) {
            return Result::fileSystemFailure('Could not create ' . LogText::path($folder) . ' for the record of the port change.');
        }
        $written = $this->write(['from' => $former, 'to' => $to, 'at' => $at->format(DateTimeInterface::ATOM), 'reached' => []]);

        return $written->isFailure() ? $written : Result::success('Recorded that Tabularr serves port ' . $to . ' now.', LogLevel::Debug);
    }

    /**
     * Adds the connections whose webhook a move found on the port Tabularr serves now, or moved to
     * it, to the record, which does nothing when no port change waits.
     *
     * @param list<string> $connectionKeys
     * @return Result<null>
     */
    public function markReached(array $connectionKeys): Result
    {
        $record = $this->read();
        if ($record === null || $connectionKeys === []) {
            return Result::success('No reached app to record.', LogLevel::Debug);
        }
        $record['reached'] = array_values(array_unique([...$record['reached'], ...$connectionKeys]));
        $written = $this->write($record);

        return $written->isFailure() ? $written : Result::success('Recorded the apps whose webhooks follow the port.', LogLevel::Debug);
    }

    /**
     * Writes the record into its folder, which the caller made.
     *
     * @param array{from: list<int>, to: int, at: string, reached: list<string>} $record
     * @return Result<null>
     */
    private function write(array $record): Result
    {
        $text = Json::encodeValue($record) ?? '';
        // A write cut short leaves a file that reads as no record, which costs the offer and nothing else.
        if ($text === '' || @file_put_contents($this->path, $text . "\n", LOCK_EX) === false) {
            return Result::fileSystemFailure('Could not write the record of the port change ' . LogText::path($this->path) . '.');
        }

        return Result::success();
    }

    /**
     * The ports Tabularr served before, the port it serves now, when it moved, and the keys of the
     * connections a move already reached, or null when no port change waits.
     *
     * @return array{from: non-empty-list<int>, to: int, at: string, reached: list<string>}|null
     */
    public function read(): ?array
    {
        clearstatcache(true, $this->path);
        if (!is_file($this->path)) {
            return null;
        }
        $fields = Json::decodeObjectOrEmpty((string) @file_get_contents($this->path));
        $from = $fields['from'] ?? null;
        $to = $fields['to'] ?? null;
        $at = $fields['at'] ?? null;
        if (!is_array($from) || $from === [] || !is_int($to) || !self::isPort($to) || !is_string($at)) {
            return null;
        }
        $ports = [];
        foreach ($from as $port) {
            if (!is_int($port) || !self::isPort($port)) {
                return null;
            }
            $ports[] = $port;
        }

        $reached = $fields['reached'] ?? [];

        return ['from' => $ports, 'to' => $to, 'at' => $at, 'reached' => is_array($reached) ? array_values(array_filter($reached, is_string(...))) : []];
    }

    /**
     * Removes the record, once the webhooks followed the port.
     *
     * @return Result<null>
     */
    public function clear(): Result
    {
        clearstatcache(true, $this->path);
        if (is_file($this->path) && !@unlink($this->path)) {
            return Result::fileSystemFailure('Could not remove the record of the port change ' . LogText::path($this->path) . '.');
        }

        return Result::success('No port change waits.', LogLevel::Debug);
    }

    private static function isPort(int $port): bool
    {
        return $port >= 1 && $port <= 65535;
    }
}
