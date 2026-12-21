<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\AppDataRoot;
use Closure;

/**
 * Holds one {@see MetadataProviderRateLimiter} per provider type for this process.
 *
 * The container shares this instance, so a provider's client and its connection test take
 * turns from the same limiter, and two providers never share one. With a turn folder, which the
 * container gives under the runtime folder, each provider type's limiter shares its schedule with
 * the other processes of this Tabularr through a file of its own there.
 */
final class MetadataProviderRateLimiters
{
    /** The folder under the runtime folder that holds the turn files. */
    public const string TURN_FOLDER = AppDataRoot::METADATA_PROVIDER_TURNS_FOLDER;

    /** @var array<string, MetadataProviderRateLimiter> */
    private array $limiters = [];

    /** @var Closure(): int */
    private readonly Closure $now;

    /** @var Closure(int): void */
    private readonly Closure $sleep;

    /**
     * Both seams are optional, so PHP-DI builds the real pair and a test spends no time.
     *
     * @param (callable(): int)|null $now Monotonic microseconds.
     * @param (callable(int): void)|null $sleep Sleeps for the given number of microseconds.
     * @param string|null $turnFolder The folder of the turn files the processes share, or null to keep
     *        each limiter's schedule in this process alone.
     */
    public function __construct(?callable $now = null, ?callable $sleep = null, private readonly ?string $turnFolder = null)
    {
        $this->now = $now !== null
            ? Closure::fromCallable($now)
            : static fn(): int => intdiv(hrtime(true), 1_000);
        $this->sleep = $sleep !== null
            ? Closure::fromCallable($sleep)
            : static function (int $microseconds): void {
                usleep($microseconds);
            };
    }

    /** The limiter of one provider type, made on its first turn. */
    public function for(string $type): MetadataProviderRateLimiter
    {
        return $this->limiters[$type] ??= new MetadataProviderRateLimiter($this->now, $this->sleep, $this->turnFile($type));
    }

    /** The turn file of a provider type, named after the type with only letters, digits, and dashes, or null without a folder. */
    private function turnFile(string $type): ?string
    {
        if ($this->turnFolder === null) {
            return null;
        }
        if (!is_dir($this->turnFolder)) {
            @mkdir($this->turnFolder, 0700, true);
        }

        return $this->turnFolder . '/' . preg_replace('/[^A-Za-z0-9-]/', '-', $type) . '.turn';
    }
}
