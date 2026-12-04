<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\MediaInfo\Services\SilentShareBudget;

/**
 * The empty edge hashes one walk fills, and the shares it has stopped reading them from.
 *
 * A failed read that held the walk for {@see SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS} or
 * more spends from its share's silent-share budget. Once the budget is spent, every other empty
 * hash on that share is put off, so a share that stopped answering is not waited for once per
 * file. {@see finish()} then tries the ones put off in a random order until one is slow to fail,
 * so files that always fail slowly never keep the same others from being read.
 */
final class EdgeHashFillPass
{
    private int $filled = 0;

    private int $unreadable = 0;

    /** Built at the first slow read, because it reads the mount table. */
    private ?SilentShareBudget $shares = null;

    /** @var array<string, list<array{int, string, int, int}>> The fills put off, by share. */
    private array $putOff = [];

    public function __construct(
        private readonly EdgeHashFiller $filler,
        private readonly MonotonicClock $clock,
    ) {}

    public function fill(int $mediaFileId, string $filePath, int $fileSize, int $fileMtime): EdgeHashFill
    {
        $share = $this->shares?->holderOf($filePath);
        if ($share !== null) {
            $this->putOff[$share][] = [$mediaFileId, $filePath, $fileSize, $fileMtime];

            return EdgeHashFill::Unreadable;
        }

        $startedAt = $this->clock->now();
        $outcome = $this->filler->fill($mediaFileId, $filePath, $fileSize, $fileMtime);
        $seconds = $this->clock->now() - $startedAt;
        $this->count($outcome);
        if (self::heldTheWalk($outcome, $seconds)) {
            $this->spend($filePath, $seconds);
        }

        return $outcome;
    }

    /**
     * Tries the fills put off, and logs what the walk filled and left. Every line is below
     * warning, so none becomes an Events row.
     *
     * A file that changed since the walk stays empty here, and the next scan finds it changed.
     */
    public function finish(LoggerInterface $logger): void
    {
        foreach ($this->putOff as $share => $fills) {
            shuffle($fills);
            while (($fill = array_pop($fills)) !== null) {
                $startedAt = $this->clock->now();
                $outcome = $this->filler->fill(...$fill);
                $this->count($outcome);
                if (self::heldTheWalk($outcome, $this->clock->now() - $startedAt)) {
                    break;
                }
            }
            if ($fills !== []) {
                $logger->info(sprintf(
                    'Left the empty edge hash of %s under %s for the next scan, because reads that failed there held this one too long.',
                    CountFormatter::withNoun(count($fills), 'unchanged file', 'unchanged files'),
                    $this->shares?->spellingIn($fills[0][1], $share) ?? $share,
                ), LogChannel::LIBRARY_SCAN);
            }
        }
        $this->putOff = [];

        if ($this->filled > 0) {
            $logger->info(sprintf(
                'Filled the empty edge hash of %s.',
                CountFormatter::withNoun($this->filled, 'unchanged file', 'unchanged files'),
            ), LogChannel::LIBRARY_SCAN);
        }
        if ($this->unreadable > 0) {
            $logger->verbose(sprintf(
                '%s could not be read for an edge hash. Each is tried again at the next scan.',
                CountFormatter::withNoun($this->unreadable, 'unchanged file', 'unchanged files'),
            ), LogChannel::LIBRARY_SCAN);
        }
    }

    private function count(EdgeHashFill $outcome): void
    {
        $this->filled += $outcome === EdgeHashFill::Filled ? 1 : 0;
        $this->unreadable += $outcome === EdgeHashFill::Unreadable ? 1 : 0;
    }

    /**
     * Whether a read failed slowly. A file whose share went with it fails the stat after the
     * read, so it counts as changed here.
     */
    private static function heldTheWalk(EdgeHashFill $outcome, float $seconds): bool
    {
        return $seconds >= SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS
            && ($outcome === EdgeHashFill::Unreadable || $outcome === EdgeHashFill::Changed);
    }

    private function spend(string $filePath, float $seconds): void
    {
        $this->shares ??= new SilentShareBudget();
        $share = $this->shares->shareOf($filePath);
        $this->shares->spend($share, $seconds);
        if ($this->shares->remainingSeconds($share) <= 0.0) {
            $this->shares->giveUp($share);
        }
    }
}
