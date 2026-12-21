<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Servarr\Sync\ServarrItemReconcile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * `getChangedTitleDiffs()`. The gate that decides whether a Servarr sync writes a title.
 *
 * Every title of every enabled connection goes through it on every sync, and its answer
 * is the difference between a sync that writes nothing and a sync that rewrites the whole
 * library. Both failure directions are the kind this repository has been bitten by:
 * saying "changed" for everything is the LIBRARY_SCAN_CONTRACT regression that has turned
 * a one-minute scan into a fifty-minute one more than once, and saying "unchanged" for
 * everything is a sync that silently stops importing metadata while reporting success.
 *
 * Neither is visible from the outside. The run finishes, the counters are plausible, and
 * the only symptom of the second is that a field stopped tracking Sonarr some weeks ago.
 *
 * It had no test at all. Mutating it left the suite green for all 33 of its mutants,
 * including the two that make its answer meaningless outright. `foreach ([] as $field)`,
 * which compares nothing, and `if ($dbValue == $newValue)`, which inverts every verdict.
 *
 * Reached by reflection, as the mapper tests beside it are: it is private, its inputs are
 * two plain arrays, and standing up the service's twenty-odd collaborators to reach it
 * through `processTitles()` would test the wiring rather than the comparison.
 */
final class ServarrChangedTitleDiffsTest extends TestCase
{
    private \Tests\Support\Logging\SpyLogger $logger;

    /** The scalar fields the gate compares, in the order it declares them. */
    private const array COMPARE_FIELDS = [
        'connection_id', 'remote_id', 'title', 'release_date', 'release_year',
        'original_language', 'status',
        'duration', 'tvdb_id', 'tmdb_id', 'imdb_id', 'slug', 'certification',
    ];

    /**
     * A row that already matches the mapped data is not a change.
     *
     * The baseline case, and the one the whole sync's cost rests on: a library that has
     * not moved must produce no writes. Inverting the comparison, or either of the two
     * array comparisons below it, makes every title in the library dirty on every run.
     */
    public function testAnIdenticalRowReportsNoChanges(): void
    {
        $row = $this->titleRow();
        $mapped = $this->mappedData();

        self::assertSame([], $this->diffs($row, $mapped));
    }

    /**
     * Each compared field, moved on its own, is reported on its own.
     *
     * One case per field rather than one case changing all of them: a field dropped from
     * the compare list stops being tracked silently, and a test that moves everything at
     * once still sees "something changed" with twelve of the thirteen fields removed.
     */
    #[DataProvider('compareFields')]
    public function testEachComparedFieldIsDetectedOnItsOwn(string $field): void
    {
        $mapped = $this->mappedData();
        $mapped[$field] = $mapped[$field] === 'moved' ? 'moved-again' : 'moved';

        $diffs = $this->diffs($this->titleRow(), $mapped);

        self::assertSame([$field], array_keys($diffs), "{$field} is no longer compared.");
        self::assertArrayHasKey('old', $diffs[$field]);
        self::assertArrayHasKey('new', $diffs[$field]);
        self::assertSame($mapped[$field], $diffs[$field]['new']);
        self::assertSame($this->titleRow()[$field], $diffs[$field]['old']);
    }

    /** @return array<string, array{string}> */
    public static function compareFields(): array
    {
        $cases = [];
        foreach (self::COMPARE_FIELDS as $field) {
            $cases[$field] = [$field];
        }

        return $cases;
    }

    /**
     * Every field that moved is reported, not just the first.
     *
     * The diff list is what the run log names and what the change counters count, so a
     * truncated one under-reports a sync that did more than it says.
     */
    public function testEveryChangedFieldIsReportedNotJustTheFirst(): void
    {
        $mapped = $this->mappedData();
        $mapped['title'] = 'A Different Title';
        $mapped['status'] = 'ended';
        $mapped['release_year'] = 2020;

        $diffs = $this->diffs($this->titleRow(), $mapped);

        self::assertSame(['title', 'release_year', 'status'], array_keys($diffs));
    }

    /**
     * The comparison is deliberately loose, because SQLite hands back strings for ints.
     *
     * A stored `'2019'` and a mapped `2019` are the same year. Tightening this to `!==`
     * marks every integer column of every title dirty on every sync, which is the
     * expensive failure, and one that looks like "Sonarr changed a lot today".
     */
    public function testAStoredIntegerAsAStringIsNotAChange(): void
    {
        $row = $this->titleRow();
        $row['release_year'] = '2019';
        $row['duration'] = '3120';
        $row['remote_id'] = '77';

        $mapped = $this->mappedData();
        $mapped['release_year'] = 2019;
        $mapped['duration'] = 3120;
        $mapped['remote_id'] = 77;

        self::assertSame([], $this->diffs($row, $mapped));
    }

    /**
     * Tag noise, order, duplicates, string ids and a zero, is not a change.
     *
     * The docblock in the subject says the normalization exists "so order/type
     * differences do not trigger writes", and each of `sort`, `array_unique`,
     * `array_values`, the `Cast::toInt` map and the `> 0` filter is one clause of that
     * promise. Every one of them could be deleted with the suite green.
     */
    public function testTagOrderDuplicatesStringIdsAndZeroesAreNotAChange(): void
    {
        $row = $this->titleRow();
        $row['tags'] = json_encode([3, 1, 1, '2', 0, 3]);

        $mapped = $this->mappedData();
        $mapped['tags'] = [1, 2, 3];

        self::assertSame([], $this->diffs($row, $mapped));
    }

    /** A tag that really was added is a change, reported normalized. */
    public function testAnAddedTagIsAChange(): void
    {
        $row = $this->titleRow();
        $row['tags'] = json_encode([1, 2]);

        $mapped = $this->mappedData();
        $mapped['tags'] = [2, 1, 9];

        $diffs = $this->diffs($row, $mapped);

        self::assertSame(['tags'], array_keys($diffs));
        self::assertSame([1, 2], $diffs['tags']['old']);
        self::assertSame([1, 2, 9], $diffs['tags']['new']);
    }

    /**
     * A tag id of zero is dropped from both sides rather than compared.
     *
     * Zero is not a Servarr tag; it is what a null or a non-numeric string casts to. Left
     * in, a title whose stored tags contain one is dirty on every sync forever.
     */
    public function testAZeroOrUncastableTagIdIsDroppedRatherThanCompared(): void
    {
        $row = $this->titleRow();
        $row['tags'] = json_encode([0, 5, 'not-a-number']);

        $mapped = $this->mappedData();
        $mapped['tags'] = [5];

        self::assertSame([], $this->diffs($row, $mapped));
    }

    /**
     * Genre noise, order, surrounding space, empties, duplicates and case, is not a
     * change; a genre that really was added is.
     */
    public function testGenreNoiseIsNotAChangeButAnAddedGenreIs(): void
    {
        $row = $this->titleRow();
        $row['genres'] = json_encode(['  Drama ', 'Action', 'Action', '', '   ']);

        $mapped = $this->mappedData();
        $mapped['genres'] = ['Action', 'Drama'];

        self::assertSame([], $this->diffs($row, $mapped), 'Genre noise must not trigger a write.');

        $mapped['genres'] = ['Action', 'Drama', 'Thriller'];
        $diffs = $this->diffs($row, $mapped);

        self::assertSame(['genres'], array_keys($diffs));
        self::assertSame(['Action', 'Drama'], $diffs['genres']['old']);
        self::assertSame(['Action', 'Drama', 'Thriller'], $diffs['genres']['new']);
    }

    /**
     * A genre list past the first entry is still compared.
     *
     * The normalizer returns a list, and a list truncated to its first element makes
     * every title with two or more genres compare equal on its second onward. So a genre
     * added anywhere but the front stops being noticed.
     */
    public function testAGenreChangeBeyondTheFirstEntryIsStillDetected(): void
    {
        $row = $this->titleRow();
        $row['genres'] = json_encode(['Action', 'Drama']);

        $mapped = $this->mappedData();
        $mapped['genres'] = ['Action', 'Comedy'];

        self::assertSame(['genres'], array_keys($this->diffs($row, $mapped)));
    }

    /**
     * Absent or malformed stored JSON reads as "no tags / no genres", not as a change
     * against an equally empty mapped list.
     *
     * These columns are nullable and have carried non-JSON in the past; degrading to an
     * empty list is what keeps a title with no tags from being rewritten every sync.
     */
    #[DataProvider('malformedStoredLists')]
    public function testMalformedStoredListsDegradeToEmptyRatherThanToAChange(mixed $stored): void
    {
        $row = $this->titleRow();
        $row['tags'] = $stored;
        $row['genres'] = $stored;

        $mapped = $this->mappedData();
        $mapped['tags'] = [];
        $mapped['genres'] = [];

        self::assertSame([], $this->diffs($row, $mapped));
        $errors = $this->logger->messagesAt(\App\Core\Models\LogLevel::Warning);
        self::assertCount(in_array($stored, ['', '{oops'], true) ? 2 : 0, $errors);
        if ($errors !== []) {
            self::assertStringContainsString('Syntax error', implode('\n', $errors));
        }
    }

    /** @return array<string, array{mixed}> */
    public static function malformedStoredLists(): array
    {
        return [
            'null'          => [null],
            'empty string'  => [''],
            'not json'      => ['{oops'],
            'json scalar'   => ['"a string"'],
            'json null'     => ['null'],
            'already array' => [[]],
        ];
    }

    /**
     * The *mapped* side is normalized too, not only the stored side.
     *
     * The two sides are normalized by symmetrical code and it is tempting to test only
     * the stored one, because that is where JSON-decoded noise obviously comes from. But
     * the mapped side is built from a Servarr API response. A shape this project does
     * not control, which is the entire reason `tests/Fixtures/Contracts/` exists. A tag
     * list that arrives with string ids, a duplicate, or a zero must be normalized on the
     * way in as well, or the title is dirty on every sync for as long as the remote keeps
     * answering that way.
     *
     * Every mutant that survived the stored-side cases above lives on this half.
     */
    public function testNoiseArrivingFromTheApiSideIsNormalizedAsWell(): void
    {
        $row = $this->titleRow();
        $row['tags'] = json_encode([1, 2]);
        $row['genres'] = json_encode(['Action', 'Drama']);

        $mapped = $this->mappedData();
        $mapped['tags'] = [2, '1', 1, 0, 2];
        $mapped['genres'] = ['Drama', ' Action ', 'Drama', ''];

        self::assertSame(
            [],
            $this->diffs($row, $mapped),
            'A noisy API response must normalize to the stored value, not to a write.',
        );
    }

    /**
     * A zero arriving from the API is dropped, rather than compared as a tag.
     *
     * Split from the case above so the `> 0` filter on the mapped side is held by a case
     * that fails for that reason alone: with the zero admitted, the mapped list gains a
     * member the stored one cannot have.
     */
    public function testAZeroTagFromTheApiSideIsDropped(): void
    {
        $row = $this->titleRow();
        $row['tags'] = json_encode([7]);

        $mapped = $this->mappedData();
        $mapped['tags'] = [0, 7];

        self::assertSame([], $this->diffs($row, $mapped));
    }

    /**
     * A mapped list that is absent, or is not a list at all, is treated as empty.
     *
     * The mapper emits `[]` for a title Servarr returned no tags for; a `?? []` that stops
     * defaulting, or an `is_array()` guard that inverts, turns that into a change against
     * an empty stored list.
     */
    public function testAnAbsentOrNonArrayMappedListIsTreatedAsEmpty(): void
    {
        $row = $this->titleRow();
        $row['tags'] = json_encode([]);
        $row['genres'] = json_encode([]);

        $mapped = $this->mappedData();
        unset($mapped['tags'], $mapped['genres']);

        self::assertSame([], $this->diffs($row, $mapped), 'An absent mapped list must default to empty.');

        $mapped['tags'] = 'not a list';
        $mapped['genres'] = 'not a list';

        self::assertSame([], $this->diffs($row, $mapped), 'A non-array mapped list must degrade to empty.');
    }

    /**
     * @param array<string, mixed> $titleRow
     * @param array<string, mixed> $mappedData
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function diffs(array $titleRow, array $mappedData): array
    {
        $reflection = new ReflectionClass(ServarrItemReconcile::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $this->logger = new \Tests\Support\Logging\SpyLogger();
        $reflection->getProperty('logger')->setValue($service, $this->logger);
        $diffs = (new ReflectionMethod(ServarrItemReconcile::class, 'getChangedTitleDiffs'))
            ->invoke($service, $titleRow, $mappedData);

        self::assertIsArray($diffs);

        /** @var array<string, array{old: mixed, new: mixed}> $typed */
        $typed = [];
        foreach ($diffs as $field => $diff) {
            self::assertIsArray($diff);
            $typed[(string) $field] = ['old' => $diff['old'] ?? null, 'new' => $diff['new'] ?? null];
        }

        return $typed;
    }

    /**
     * A stored row that agrees with {@see mappedData()} on every compared field.
     *
     * @return array<string, mixed>
     */
    private function titleRow(): array
    {
        return [
            'connection_id'     => 4,
            'remote_id'  => 77,
            'title'             => 'The Expanse',
            'release_date'      => '2015-11-23',
            'release_year'      => 2019,
            'original_language' => 'English',
            'status'            => 'continuing',
            'duration'          => 3120,
            'tvdb_id'           => 280619,
            'tmdb_id'           => 63639,
            'imdb_id'           => 'tt3230854',
            'slug'        => 'the-expanse',
            'certification'     => 'TV-14',
            'tags'      => json_encode([1, 2]),
            'genres'            => json_encode(['Action', 'Drama']),
        ];
    }

    /** @return array<string, mixed> */
    private function mappedData(): array
    {
        return [
            'connection_id'     => 4,
            'remote_id'  => 77,
            'title'             => 'The Expanse',
            'release_date'      => '2015-11-23',
            'release_year'      => 2019,
            'original_language' => 'English',
            'status'            => 'continuing',
            'duration'          => 3120,
            'tvdb_id'           => 280619,
            'tmdb_id'           => 63639,
            'imdb_id'           => 'tt3230854',
            'slug'        => 'the-expanse',
            'certification'     => 'TV-14',
            'tags'      => [1, 2],
            'genres'            => ['Action', 'Drama'],
        ];
    }
}
