<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Core\Utils\Cast;
use App\MediaManager\HeldBackAlbums;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Sync\MediaServerFeedTitles;
use App\MediaServer\Sync\MediaServerWalkCover;

/**
 * One pass of wave 2 that a lane makes in its own process, with every value the scanning process
 * decided for it, so the lane makes the call the scanning process would have made with the same
 * scope and the same flags. See docs/LIBRARY_SCAN_CONTRACT.md "Wave 2 reads its sources side by
 * side".
 *
 * The owed reads and the first fills of a media server are the scanning process's own record, so
 * the lane gets the titles they make each connection read, already kept inside the scan's fence,
 * rather than the record itself.
 */
final readonly class WaveTwoPass
{
    /**
     * @param string $name The pass's name on the lane's row, as in `music`.
     * @param int $passesLeft This pass and the ones after it on the lane's row, the owed read pass
     *        the scanning process makes after a media manager's lane included.
     * @param bool $walksHeldWork Whether the pass walks what wave 1 held back, which owns all of
     *        the lane's unearned share of the bar.
     * @param list<string> $scopePaths The scan's paths for the pass, before the fence selects them.
     * @param bool $force A media manager's force sync, or a media server's sweeping pass.
     * @param bool $preferBulkPathLookup A media manager's force sync's lookup, decided by the scanning process.
     * @param array<string, list<string>> $pendingTitlePaths The titles each connection reads for
     *        the owed reads and the first fills, keyed by config key.
     * @param array<string, MediaServerFeedTitles> $feedTitles The change feed's titles, keyed by config key.
     * @param array<string, MediaServerWalkCover> $walkCovers The change feed's walk covers, keyed by config key.
     * @param HeldBackAlbums|null $heldBack The albums wave 1 held back, for a media manager's force sync that reads them.
     */
    public function __construct(
        public WaveTwoPassKind  $kind,
        public string           $name,
        public int              $passesLeft,
        public bool             $walksHeldWork,
        public array            $scopePaths,
        public bool             $force = false,
        public bool             $preferBulkPathLookup = false,
        public bool             $respectWatermark = true,
        public bool             $fullWalk = false,
        public MusicSectionMode $musicSections = MusicSectionMode::Include,
        public array            $pendingTitlePaths = [],
        public array            $feedTitles = [],
        public array            $walkCovers = [],
        public ?HeldBackAlbums  $heldBack = null,
    ) {}

    /** @return array<string, mixed> The pass as plain values, which {@see fromSaved()} reads back. */
    public function toSaved(): array
    {
        $pending = [];
        foreach ($this->pendingTitlePaths as $key => $paths) {
            $pending[] = [(string) $key, $paths];
        }
        $feed = [];
        foreach ($this->feedTitles as $key => $titles) {
            $feed[] = [(string) $key, $titles->toSaved()];
        }
        $covers = [];
        foreach ($this->walkCovers as $key => $cover) {
            $covers[] = [(string) $key, $cover->toSaved()];
        }

        return [
            'kind' => $this->kind->value,
            'name' => $this->name,
            'passesLeft' => $this->passesLeft,
            'walksHeldWork' => $this->walksHeldWork,
            'scopePaths' => $this->scopePaths,
            'force' => $this->force,
            'preferBulkPathLookup' => $this->preferBulkPathLookup,
            'respectWatermark' => $this->respectWatermark,
            'fullWalk' => $this->fullWalk,
            'musicSections' => $this->musicSections->name,
            'pendingTitlePaths' => $pending,
            'feedTitles' => $feed,
            'walkCovers' => $covers,
            'heldBack' => $this->heldBack?->toSaved(),
        ];
    }

    /** The pass {@see toSaved()} wrote, or null for a value of another shape. */
    public static function fromSaved(mixed $saved): ?self
    {
        $kind = is_array($saved) ? WaveTwoPassKind::tryFrom(Cast::toString($saved['kind'] ?? '')) : null;
        if (!is_array($saved) || $kind === null) {
            return null;
        }
        $pending = [];
        foreach (self::pairs($saved['pendingTitlePaths'] ?? null) as [$key, $value]) {
            $pending[$key] = Cast::toNonEmptyStringList($value);
        }
        $feed = [];
        foreach (self::pairs($saved['feedTitles'] ?? null) as [$key, $value]) {
            $feed[$key] = MediaServerFeedTitles::fromSaved($value);
        }
        $covers = [];
        foreach (self::pairs($saved['walkCovers'] ?? null) as [$key, $value]) {
            $covers[$key] = MediaServerWalkCover::fromSaved($value);
        }

        return new self(
            $kind,
            Cast::toString($saved['name'] ?? ''),
            max(1, Cast::toInt($saved['passesLeft'] ?? 1)),
            ($saved['walksHeldWork'] ?? false) === true,
            Cast::toNonEmptyStringList($saved['scopePaths'] ?? null),
            ($saved['force'] ?? false) === true,
            ($saved['preferBulkPathLookup'] ?? false) === true,
            ($saved['respectWatermark'] ?? true) === true,
            ($saved['fullWalk'] ?? false) === true,
            match (Cast::toString($saved['musicSections'] ?? '')) {
                MusicSectionMode::Only->name => MusicSectionMode::Only,
                MusicSectionMode::Exclude->name => MusicSectionMode::Exclude,
                default => MusicSectionMode::Include,
            },
            $pending,
            $feed,
            $covers,
            HeldBackAlbums::fromSaved($saved['heldBack'] ?? null),
        );
    }

    /**
     * The `[config key, value]` pairs of a saved map, which keeps a key made only of digits a
     * string.
     *
     * @return list<array{string, mixed}>
     */
    private static function pairs(mixed $saved): array
    {
        $pairs = [];
        foreach (is_array($saved) ? $saved : [] as $pair) {
            $key = is_array($pair) ? Cast::toString($pair[0] ?? '') : '';
            if (is_array($pair) && $key !== '') {
                $pairs[] = [$key, $pair[1] ?? null];
            }
        }

        return $pairs;
    }
}
