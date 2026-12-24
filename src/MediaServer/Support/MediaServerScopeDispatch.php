<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Core\Utils\CountFormatter;
use App\MediaServer\Repositories\MediaServerTargetRepository;

/**
 * Divides a scope into stored ids to fetch and paths eligible for a fallback walk.
 * Ids are fetched when that is estimated cheaper than walking their libraries, see
 * {@see MediaServerScopeCost}. The pipeline locates small movie and series batches before
 * accepting a plain pass's fallback. Targeted work precedes a walk so the library sweep
 * checks the walk's later stamp.
 * @phpstan-import-type MediaServerInScopeTitle from MediaServerTargetRepository
 */
final class MediaServerScopeDispatch
{
    /** The app tracks nothing under this scope for this connection, so the pass does nothing. */
    public const string STRATEGY_NONE = 'none';
    /** Every in-scope title resolved, so each is fetched by id and nothing is walked. */
    public const string STRATEGY_TARGETED = 'targeted';
    /** Nothing targetable, or a walk is cheaper. The pipeline may locate before accepting the fallback. */
    public const string STRATEGY_WALK = 'walk';
    /** Stored ids to fetch and unresolved paths for the pipeline to locate or walk. */
    public const string STRATEGY_SPLIT = 'split';

    /**
     * @param array<int, MediaServerInScopeTitle> $targeted
     * @param list<string> $fallbackPaths
     */
    private function __construct(
        public readonly array  $targeted,
        public readonly array  $fallbackPaths,
        public readonly int    $inScopeCount,
        public readonly int    $resolvedCount,
        public readonly int    $unresolvedCount,
        public readonly int    $targetedItemCount,
        public readonly string $strategy,
        public readonly string $reason,
        public readonly ?int   $targetedEstimateMs = null,
        public readonly ?int   $walkEstimateMs = null,
    ) {}

    /**
     * @param array<int, MediaServerInScopeTitle> $inScope keyed by media_title_id
     * @param list<string> $targetableTypes the `library_type` values this service can fetch
     *        directly, being `movie` and `series` on both services. Music is excluded because
     *        the targeted hierarchical branch maps a leaf to its album rather than its
     *        artist.
     * @param MediaServerScopeCost $cost fetches the resolved titles by id only when their
     *        estimated cost is below that of walking their libraries, and never past its
     *        item ceiling
     * @param list<string> $scopePaths the pass's original scope, used verbatim whenever the
     *        walk cannot be safely narrowed
     */
    public static function decide(array $inScope, array $targetableTypes, MediaServerScopeCost $cost, array $scopePaths): self
    {
        if ($inScope === []) {
            return new self([], [], 0, 0, 0, 0, self::STRATEGY_NONE, 'no tracked title under this scope');
        }

        $resolved = [];
        $unresolved = [];
        $itemCount = 0;
        $libraryIds = [];
        foreach ($inScope as $mediaTitleId => $title) {
            if (self::isTargetable($title, $targetableTypes)) {
                $resolved[$mediaTitleId] = $title;
                $itemCount += count($title['remote_items']);
                foreach ($title['remote_items'] as $item) {
                    if ($item['remote_library_id'] !== null) {
                        $libraryIds[$item['remote_library_id']] = true;
                    }
                }
            } else {
                $unresolved[$mediaTitleId] = $title;
            }
        }
        $resolvedCount = count($resolved);
        $unresolvedCount = count($unresolved);
        $inScopeCount = count($inScope);

        if ($resolved === []) {
            return new self(
                [],
                $scopePaths,
                $inScopeCount,
                0,
                $unresolvedCount,
                0,
                self::STRATEGY_WALK,
                self::describeWhyNothingResolved($unresolved, $targetableTypes),
            );
        }

        if ($itemCount > $cost->maxTargetedItems) {
            return new self(
                [],
                $scopePaths,
                $inScopeCount,
                $resolvedCount,
                $unresolvedCount,
                0,
                self::STRATEGY_WALK,
                sprintf(
                    '%s remote items across %s resolved titles exceed the targeted ceiling of %s',
                    CountFormatter::format($itemCount),
                    CountFormatter::format($resolvedCount),
                    CountFormatter::format($cost->maxTargetedItems),
                ),
            );
        }

        // A library of unknown size adds nothing to the walk estimate. With no size known at
        // all the walk cannot be priced, and the fetch stays bounded by the ceiling above.
        // Opening a library takes at least one request, so each costs at least one fetched item.
        $sizes = $cost->libraryFiles(array_map(strval(...), array_keys($libraryIds)));
        $files = array_sum($sizes);
        $targetedMs = intdiv($itemCount * $cost->targetedItemMicroseconds, 1000);
        $walkMs = $sizes === [] ? null : intdiv($files * $cost->walkFileMicroseconds + count($sizes) * $cost->targetedItemMicroseconds, 1000);
        if ($walkMs !== null && $targetedMs >= $walkMs) {
            return new self(
                [],
                $scopePaths,
                $inScopeCount,
                $resolvedCount,
                $unresolvedCount,
                0,
                self::STRATEGY_WALK,
                sprintf(
                    'fetching %s remote items by ID costs more than walking the %s files of their %s',
                    CountFormatter::format($itemCount),
                    CountFormatter::format($files),
                    CountFormatter::withNoun(count($sizes), 'library', 'libraries'),
                ),
                $targetedMs,
                $walkMs,
            );
        }

        if ($unresolved === []) {
            return new self(
                $resolved,
                [],
                $inScopeCount,
                $resolvedCount,
                0,
                $itemCount,
                self::STRATEGY_TARGETED,
                'every in-scope title has a stored remote ID',
                $targetedMs,
                $walkMs,
            );
        }

        // Narrowing is sound only when every unresolved title contributes a path. One
        // without a canonical `title_path` cannot be located, and dropping it would walk a
        // scope that excludes it, so the whole walk falls back to the original scope.
        // Failing toward too much walking is recoverable, and failing toward too little
        // means a title never gets decorated and nothing says so.
        $narrowed = [];
        foreach ($unresolved as $title) {
            $path = $title['title_path'];
            if ($path === null || trim($path) === '') {
                return new self(
                    $resolved,
                    $scopePaths,
                    $inScopeCount,
                    $resolvedCount,
                    $unresolvedCount,
                    $itemCount,
                    self::STRATEGY_SPLIT,
                    sprintf(
                        '%s, at least one without a canonical path — walking the full scope',
                        CountFormatter::withNoun($unresolvedCount, 'unresolved title', 'unresolved titles'),
                    ),
                    $targetedMs,
                    $walkMs,
                );
            }
            $narrowed[trim($path)] = true;
        }

        return new self(
            $resolved,
            array_keys($narrowed),
            $inScopeCount,
            $resolvedCount,
            $unresolvedCount,
            $itemCount,
            self::STRATEGY_SPLIT,
            self::splitLine($unresolvedCount),
            $targetedMs,
            $walkMs,
        );
    }

    /**
     * Says which of the two causes emptied the resolved set, and against which types.
     *
     * Naming both causes and picking neither reads very differently to someone holding a
     * log. One is a transient state a previous pass should have cleared, and the other is
     * structural and can never clear. Music is permanently the second, because it carries
     * `album` and neither music grain is targetable; see the callers' comments. A music pass
     * therefore reports `resolved=0 unresolved=23000` on every scan. Read as the first
     * cause, that line accuses the pass before it of having written nothing, and a 27-hour
     * scan's post-mortem went looking for a write-visibility bug that did not exist.
     *
     * The split is by whether the title has any remote item rather than by type, because a
     * title this connection has never synced has no type either, so classifying on type
     * first would file every never-synced movie as non-targetable.
     *
     * @param array<int, MediaServerInScopeTitle> $unresolved
     * @param list<string> $targetableTypes
     */
    private static function describeWhyNothingResolved(array $unresolved, array $targetableTypes): string
    {
        $neverSynced = 0;
        foreach ($unresolved as $title) {
            if ($title['remote_items'] === []) {
                $neverSynced++;
            }
        }

        return sprintf(
            'no in-scope title is targetable — %d never synced for this connection, %s of a library type outside [%s]',
            $neverSynced,
            CountFormatter::format(count($unresolved) - $neverSynced),
            $targetableTypes === [] ? 'none' : implode(', ', $targetableTypes),
        );
    }

    /**
     * The titles of `$inScope` that cannot be fetched by id, which {@see decide()} counts as
     * unresolved, whichever strategy it picks.
     *
     * @param array<int, MediaServerInScopeTitle> $inScope
     * @param list<string> $targetableTypes
     * @return array<int, MediaServerInScopeTitle>
     */
    public static function unresolvedTitles(array $inScope, array $targetableTypes): array
    {
        return array_filter($inScope, static fn(array $title): bool => !self::isTargetable($title, $targetableTypes));
    }

    /**
     * Whether every remote item of the title can be fetched by id. A title with no remote
     * item has never been synced for this connection.
     *
     * @param MediaServerInScopeTitle $title
     * @param list<string> $targetableTypes
     */
    private static function isTargetable(array $title, array $targetableTypes): bool
    {
        if ($title['remote_items'] === []) {
            return false;
        }
        foreach ($title['remote_items'] as $item) {
            if (!in_array($item['library_type'], $targetableTypes, true)) {
                return false;
            }
        }

        return true;
    }

    public function hasTargeted(): bool
    {
        return $this->targeted !== [];
    }

    public function hasWalk(): bool
    {
        return $this->fallbackPaths !== [];
    }

    /**
     * The decision as one log-ready clause, emitted unconditionally by both services. An
     * invisible strategy choice makes a scan that walked whole libraries instead of fetching
     * three look like one that did the right thing. The cost estimates follow when they
     * were made.
     */
    public function describe(): string
    {
        $estimates = $this->targetedEstimateMs === null ? '' : sprintf(
            ' targeted_estimate_ms=%s walk_estimate_ms=%s',
            CountFormatter::format($this->targetedEstimateMs),
            $this->walkEstimateMs === null ? 'unknown' : CountFormatter::format($this->walkEstimateMs),
        );

        return sprintf(
            'strategy=%s in_scope=%s resolved=%s unresolved=%s targeted=%s targeted_items=%s walk_paths=%s%s reason="%s"',
            $this->strategy,
            CountFormatter::format($this->inScopeCount),
            CountFormatter::format($this->resolvedCount),
            CountFormatter::format($this->unresolvedCount),
            CountFormatter::format(count($this->targeted)),
            CountFormatter::format($this->targetedItemCount),
            CountFormatter::format(count($this->fallbackPaths)),
            $estimates,
            $this->reason,
        );
    }

    /** Why a read of unresolved titles walks only the libraries that hold them. */
    private static function splitLine(int $unresolved): string
    {
        return sprintf('%s — walking only the libraries covering %s', CountFormatter::withNoun($unresolved, 'unresolved title', 'unresolved titles'), CountFormatter::noun($unresolved, 'it', 'them'));
    }
}
