<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * Plan for Split Multi-Episode Files: the files a person cuts where they set the cuts, in Adjust
 * Cuts on a staged split or in Choose Where to Cut on a file the task skipped.
 *
 * ```jsonc
 * { "version": 1,
 *   "entries": [ { "media_file_id": 123, "path": "D:/TV/Show/Show S01E01-E02.mkv",
 *                  "cuts_ms": [1325400], "episodes": [1, 2] } ] }
 * ```
 *
 * A file the plan names is cut at those times with no black detection, because the person chose
 * them, and its parts become the episodes the plan names. A stream copy still starts each part
 * on the first keyframe at or after its cut.
 */
final readonly class SplitCutsPlan implements PlanInterface
{
    /** The least time between two cuts, and between the ends of the file and a cut, in milliseconds. */
    public const int MINIMUM_PART_MS = 60_000;

    /** @param list<SplitCutsEntry> $entries */
    private function __construct(private array $entries) {}

    #[\Override]
    public static function fromArray(array $raw): Result
    {
        $category = LogCategory::forClass(self::class);
        $version = PlanValidation::requireVersion($raw);
        if ($version->isFailure()) {
            return Result::invalidArgumentFailure($version->getMessage(), LogLevel::Notice)->withCategory($category);
        }
        $rawEntries = PlanValidation::requireEntries($raw);
        if ($rawEntries->isFailure()) {
            return Result::invalidArgumentFailure($rawEntries->getMessage(), LogLevel::Notice)->withCategory($category);
        }

        $entries = [];
        foreach ($rawEntries->getValue() as $rawEntry) {
            $base = PlanValidation::parseBaseEntry($rawEntry);
            if ($base->isFailure()) {
                return Result::invalidArgumentFailure($base->getMessage(), LogLevel::Notice)->withCategory($category);
            }
            $cuts = self::integers($rawEntry['cuts_ms'] ?? null);
            $episodes = self::integers($rawEntry['episodes'] ?? null);
            $refusal = self::refusal($cuts, $episodes);
            if ($refusal !== null) {
                return Result::invalidArgumentFailure($refusal, LogLevel::Notice)->withCategory($category);
            }
            $entries[] = new SplitCutsEntry($base->getValue()->mediaFileId, $base->getValue()->path, $cuts ?? [], $episodes ?? [], self::hints($rawEntry['hints'] ?? null));
        }

        return Result::successWithObject(new self($entries), 'Plan validated.', LogLevel::Debug)->withCategory($category);
    }

    #[\Override]
    public function targetPaths(): array
    {
        return array_map(static fn(SplitCutsEntry $entry): string => $entry->path, $this->entries);
    }

    /** @return list<SplitCutsEntry> */
    #[\Override]
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * Why an entry's cuts and episodes cannot be split, or null when they can: at least one cut,
     * each a whole number of milliseconds after the start, ascending and at least a minute apart,
     * and one episode for each part, each a different number above zero.
     *
     * @param list<int>|null $cuts
     * @param list<int>|null $episodes
     */
    public static function refusal(?array $cuts, ?array $episodes): ?string
    {
        if ($cuts === null || $cuts === []) {
            return 'A split needs at least one cut.';
        }
        if ($episodes === null || count($episodes) !== count($cuts) + 1) {
            return 'A split needs one episode for each part, which is one more than the cuts.';
        }
        $before = 0;
        foreach ($cuts as $cut) {
            if ($cut - $before < self::MINIMUM_PART_MS) {
                return 'Each cut is at least a minute after the start and after the cut before it.';
            }
            $before = $cut;
        }
        if (count(array_unique($episodes)) !== count($episodes) || min($episodes) < 1) {
            return 'Each part becomes a different episode.';
        }

        return null;
    }

    /**
     * The hints an entry carries, with each list kept only where it holds numbers, and pairs of
     * them for the windows, the black stretches, and the nearly black stretches.
     *
     * @return array{expected?: list<float>, windows?: list<array{float, float}>, blacks?: list<array{float, float}>, chapters?: list<float>, faint?: list<array{float, float}>, scenes?: list<float>}
     */
    private static function hints(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $hints = [];
        foreach (['expected', 'chapters', 'scenes'] as $key) {
            $list = $value[$key] ?? null;
            if (is_array($list) && array_all($list, static fn(mixed $item): bool => is_int($item) || is_float($item))) {
                $hints[$key] = array_values(array_map(Cast::toFloat(...), $list));
            }
        }
        foreach (['windows', 'blacks', 'faint'] as $key) {
            $list = $value[$key] ?? null;
            if (is_array($list) && array_all($list, static fn(mixed $pair): bool => is_array($pair) && count($pair) === 2
                && array_all($pair, static fn(mixed $item): bool => is_int($item) || is_float($item)))) {
                $hints[$key] = array_values(array_map(static fn(mixed $pair): array => is_array($pair) ? [Cast::toFloat($pair[0] ?? 0), Cast::toFloat($pair[1] ?? 0)] : [0.0, 0.0], $list));
            }
        }

        return $hints;
    }

    /**
     * A list of whole numbers, or null for anything else.
     *
     * @return list<int>|null
     */
    private static function integers(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        $numbers = [];
        foreach ($value as $item) {
            if (!is_int($item) && !(is_string($item) && preg_match('/^\d+$/', $item) === 1) && !(is_float($item) && floor($item) === $item)) {
                return null;
            }
            $numbers[] = Cast::toInt($item);
        }

        return $numbers;
    }
}
