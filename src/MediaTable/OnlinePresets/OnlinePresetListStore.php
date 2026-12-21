<?php

declare(strict_types=1);

namespace App\MediaTable\OnlinePresets;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Cache\CachePaths;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\Json;

/**
 * Keeps the preset website's list for a day, as one file of the cache folder that every worker reads.
 *
 * A list that cannot be read, or whose time is over, counts as none. An install that cannot write keeps none.
 * Beside the list it keeps, for each kind, what a page draws of each preset of it, which is built once from the
 * list, because building it for 1,500 styles takes seconds, {@see beside()}. That goes with the list.
 *
 * After a read of the list fails in a way that can pass, it keeps the time until which nothing asks again and
 * why, {@see pause()}, so that opening Online or Try Again in any worker asks nothing during the wait.
 */
final readonly class OnlinePresetListStore
{
    private const string FILE = AppDataRoot::ONLINE_PRESETS_CACHE;

    /** The file of what is kept beside the list for one kind, by the kind. */
    private const string BESIDE = 'online-presets-cards-%s.json';

    /** The file of the wait after a read that failed. */
    private const string PAUSE = 'online-presets-pause.json';

    /**
     * How many seconds before a wait began a request that reads it can have begun. A request reads the time when it
     * begins and then waits up to a second for its turn, {@see OnlinePresetTurn}, so the read before it can have failed
     * up to a second later, and a second more covers the rounding of both times.
     */
    private const int BEGAN_BEFORE_SECONDS = 2;

    public function __construct(
        private Config $config,
        private LoggerInterface $logger,
    ) {}

    /**
     * The kept list, while it is younger than the age given, which is a day unless the website cannot be asked.
     *
     * @return array{presets: list<OnlinePresetEntry>, read_at: int, cut: bool}|null
     */
    public function read(int $now, int $age = SettingsRegistry::ONLINE_PRESETS_LIST_TTL_SECONDS): ?array
    {
        $path = $this->path();
        $json = $path === '' || !is_file($path) ? false : @file_get_contents($path);
        $data = $json === false ? null : Json::decodeValue($json, $jsonError);
        $readAt = is_array($data) ? $data['read_at'] ?? null : null;
        if (!is_array($data) || !is_array($data['presets'] ?? null) || !is_int($readAt) || $readAt > $now || $now - $readAt >= $age) {
            return null;
        }

        return ['presets' => array_values(array_filter(array_map(OnlinePresetEntry::fromList(...), $data['presets']))), 'read_at' => $readAt, 'cut' => ($data['cut'] ?? false) === true];
    }

    /**
     * Keeps a list, and answers whether it could. Its time is when the website answered it, and `$isCut` whether
     * the website named more of it than was read.
     *
     * @param list<OnlinePresetEntry> $presets
     */
    public function write(array $presets, int $now, bool $isCut): bool
    {
        $path = $this->path();
        $json = Json::encodeValue(['read_at' => $now, 'cut' => $isCut, 'presets' => array_map(static fn(OnlinePresetEntry $entry): array => $entry->toArray(), $presets)]);
        $directory = dirname($path);
        $isKept = $path !== '' && $json !== null
            && (is_dir($directory) || @mkdir($directory, 0o775, true) || is_dir($directory))
            && @file_put_contents($path, $json, LOCK_EX) === strlen($json);
        if (!$isKept) {
            $this->logger->notice('The list of online presets could not be kept at ' . LogText::path($path) . '.', LogCategory::forClass(self::class));
        }

        return $isKept;
    }

    /** Whether a list, or what was kept beside one, is kept, however old it is. */
    public function isKept(): bool
    {
        $paths = array_filter([$this->path(), ...array_map($this->besidePath(...), OnlinePresetEntry::KINDS)], static fn(string $path): bool => $path !== '');

        return array_any($paths, static fn(string $path): bool => is_file($path));
    }

    /**
     * Keeps the wait after a read of the list that failed: why it failed, and the time until which nothing asks.
     * A wait that cannot be kept is logged, and the next request asks again.
     */
    public function pause(OnlinePresetProblem $problem, int $until): void
    {
        $path = $this->pausePath();
        $json = Json::encodeValue(['until' => $until, 'problem' => $problem->value]);
        $directory = dirname($path);
        $isKept = $path !== '' && $json !== null
            && (is_dir($directory) || @mkdir($directory, 0o775, true) || is_dir($directory))
            && @file_put_contents($path, $json, LOCK_EX) === strlen($json);
        if (!$isKept) {
            $this->logger->notice('The wait after a failed read of the online presets could not be kept at ' . LogText::path($path) . '.', LogCategory::forClass(self::class));
        }
    }

    /**
     * The wait that is not over yet, with why the read before it failed. A wait that ends further ahead than one
     * wait lasts, and the seconds a request can have begun before it, was kept by a clock that was set back since,
     * and is over.
     *
     * @return array{problem: OnlinePresetProblem, until: int}|null
     */
    public function paused(int $now): ?array
    {
        $path = $this->pausePath();
        $json = $path === '' || !is_file($path) ? false : @file_get_contents($path);
        $data = $json === false ? null : Json::decodeValue($json, $jsonError);
        $until = is_array($data) ? $data['until'] ?? null : null;
        $problem = is_array($data) && is_string($data['problem'] ?? null) ? OnlinePresetProblem::tryFrom($data['problem']) : null;
        if (!is_int($until) || $problem === null || !$problem->isPassing() || $until <= $now || $until - $now > SettingsRegistry::ONLINE_PRESETS_RETRY_SECONDS + self::BEGAN_BEFORE_SECONDS) {
            return null;
        }

        return ['problem' => $problem, 'until' => $until];
    }

    /** Deletes the kept list, what is kept beside it, and the wait, and answers whether none is left. */
    public function forget(): bool
    {
        $isGone = true;
        $beside = array_map($this->besidePath(...), OnlinePresetEntry::KINDS);
        foreach ([$this->path(), $this->pausePath(), ...$beside, ...array_map(static fn(string $path): string => $path . '.lock', $beside)] as $path) {
            if ($path === '' || !is_file($path) || @unlink($path) || !is_file($path)) {
                continue;
            }
            $this->logger->warning('The kept list of online presets could not be deleted: ' . LogText::path($path), LogCategory::forClass(self::class));
            $isGone = false;
        }

        return $isGone;
    }

    /**
     * What is kept beside the list read at the time given for one kind, as the build given made it, or what
     * `$make` makes, which is then kept for the next request. Nothing is kept while no list is.
     *
     * One request makes it at a time: a second that comes while the first makes it waits for the first and
     * reads what it kept, because it would take as long to make it again. What another build made, or what was
     * made from an earlier list, is made again, because this build may draw a preset otherwise.
     *
     * @param \Closure(): array<string, mixed> $make
     * @return array<string, mixed>
     */
    public function beside(string $kind, int $readAt, string $build, \Closure $make): array
    {
        $path = $this->besidePath($kind);
        $lock = $path === '' || !is_file($this->path()) ? false : @fopen($path . '.lock', 'c');
        if ($lock === false) {
            return $make();
        }
        try {
            flock($lock, LOCK_EX);
            $kept = $this->readBeside($path, $readAt, $build);
            if ($kept !== null) {
                return $kept;
            }
            $made = $make();
            $json = Json::encodeValue(['read_at' => $readAt, 'build' => $build, 'cards' => $made]);
            $isKept = $json !== null && @file_put_contents($path, $json, LOCK_EX) === strlen($json);
            if (!$isKept) {
                $this->logger->notice('The cards of the online presets could not be kept at ' . LogText::path($path) . '.', LogCategory::forClass(self::class));
            }
            if (!is_file($this->path())) {
                // The list went while this was made, when the setting was turned off.
                @unlink($path);
            }

            return $made;
        } finally {
            // The lock file stays, because a request that waits on it holds it open, and goes with the list.
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<string, mixed>|null */
    private function readBeside(string $path, int $readAt, string $build): ?array
    {
        $json = is_file($path) ? @file_get_contents($path) : false;
        $data = $json === false ? null : Json::decodeValue($json, $jsonError);
        if (!is_array($data) || ($data['read_at'] ?? null) !== $readAt || ($data['build'] ?? null) !== $build || !is_array($data['cards'] ?? null)) {
            return null;
        }
        $cards = [];
        foreach ($data['cards'] as $id => $card) {
            $cards[(string) $id] = $card;
        }

        return $cards;
    }

    /** The file of what is kept beside the list for a kind, or '' for a kind the list has not. */
    private function besidePath(string $kind): string
    {
        return in_array($kind, OnlinePresetEntry::KINDS, true) ? CachePaths::directory($this->config->getDataDir(), $this->config->getDbDir(), sprintf(self::BESIDE, $kind)) : '';
    }

    /** The file of the wait, or '' when the app has no data location. */
    private function pausePath(): string
    {
        return CachePaths::directory($this->config->getDataDir(), $this->config->getDbDir(), self::PAUSE);
    }

    /** The file's path, or '' when the app has no data location. */
    private function path(): string
    {
        return CachePaths::directory($this->config->getDataDir(), $this->config->getDbDir(), self::FILE);
    }
}
