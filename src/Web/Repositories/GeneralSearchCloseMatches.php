<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Web\Config\GeneralSearchTypeCatalog;
use App\Web\Query\CloseSearchMatch;
use App\Web\Query\GeneralSearchCandidate;
use App\Web\Query\GeneralSearchNames;
use App\Web\Query\SearchDeadline;
use App\Web\Query\SearchQueryParser;
use Closure;

/**
 * Finds the names a misspelled query is one or two letters away from, until its deadline.
 *
 * It reads the names that start with the query's first letters off the name indexes, and then,
 * for a word further inside a name, the names the full-text index holds under the word's first
 * three. A slip in the first two letters is tried only once those find nothing, and only at the
 * start of a name. No single letter is ever looked up in a whole index.
 *
 * @phpstan-type Found array{candidate: GeneralSearchCandidate, distance: int}
 */
class GeneralSearchCloseMatches
{
    private readonly SqliteStatementRunner $statementRunner;

    private readonly CloseSearchMatch $matcher;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $runnerFactory,
        private readonly GeneralSearchFamilies $families,
    ) {
        $this->statementRunner = $runnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
        $this->matcher = new CloseSearchMatch();
    }

    /**
     * Whether the query is one a close match is looked for: up to four words of four letters or
     * more, with no digit, year, or id operator in it.
     */
    public static function applies(string $query): bool
    {
        $parsed = (new SearchQueryParser())->parse($query);
        $words = self::words($query);

        return $parsed->year === null && !$parsed->hasIdOperator() && strlen($query) <= 80
            && $words !== [] && count($words) <= 4 && min(array_map('strlen', $words)) >= 4
            && preg_match('/\d/', $query) !== 1;
    }

    /**
     * The words of the query a name is compared with.
     *
     * @return list<string>
     */
    public static function words(string $query): array
    {
        return (new CloseSearchMatch())->words(implode(' ', (new SearchQueryParser())->parse($query)->terms));
    }

    /**
     * The close names, the closest first, or none once a name is found that the query spells whole.
     *
     * @param list<string> $types
     * @param list<string> $hiddenRoots
     * @param array<string, true> $shown the `type:id` keys of the rows the list shows
     * @return Result<list<array<string, mixed>>>
     */
    public function find(string $query, array $types, int $limit, array $hiddenRoots, array $shown, SearchDeadline $deadline): Result
    {
        $words = self::words($query);
        if ($words === [] || !self::applies($query)) {
            return Result::successWithArray([], 'No close match scope.', LogLevel::Debug);
        }
        $titleTypes = array_values(array_intersect($types, GeneralSearchTypeCatalog::titleTypes()));
        $entryTypes = array_values(array_intersect($types, GeneralSearchTypeCatalog::entryTypes()));
        // Titles come first, and a later group is searched only when those before it hold none.
        $groups = [
            $titleTypes === [] ? [] : ['title'],
            [...(in_array(GeneralSearchTypeCatalog::ARTIST, $types, true) ? ['artist'] : []),
                ...(in_array(GeneralSearchTypeCatalog::PERSON, $types, true) ? ['person'] : [])],
            $entryTypes === [] ? [] : ['entry'],
        ];
        foreach ($groups as $group) {
            $rows = [];
            foreach ($group as $family) {
                $close = $this->inFamily($family, $words, $deadline);
                if ($close->isFailure()) {
                    return Result::databaseFailure($close->getMessage());
                }
                if ($close->getValue()['whole']) {
                    return Result::successWithArray([], 'Complete name found.', LogLevel::Debug);
                }
                $candidates = array_slice($close->getValue()['found'], 0, $limit);
                if ($candidates === []) {
                    continue;
                }
                $read = $this->families->rowsOfCandidates($family, $candidates, $types, $hiddenRoots);
                if ($read->isFailure()) {
                    return Result::databaseFailure($read->getMessage());
                }
                foreach ($read->getValue() as $row) {
                    if (!isset($shown[RowCast::string($row['entity_type'] ?? null) . ':' . RowCast::int($row['entity_id'] ?? null)])) {
                        $rows[] = $row;
                    }
                }
            }
            if ($rows !== [] || $deadline->passed()) {
                return Result::successWithArray(array_slice($rows, 0, $limit), 'Close matches found.', LogLevel::Debug);
            }
        }

        return Result::successWithArray([], 'No close match.', LogLevel::Debug);
    }

    /**
     * @param 'title'|'artist'|'person'|'entry' $family
     * @param non-empty-list<string> $words
     * @return Result<array{found: list<GeneralSearchCandidate>, whole: bool}>
     */
    private function inFamily(string $family, array $words, SearchDeadline $deadline): Result
    {
        /** @var array<int, Found> $found */
        $found = [];
        foreach ([...$this->reads($family, $words), null, ...$this->furtherReads($family, $words)] as $read) {
            if ($deadline->passed() || ($read === null && $found !== [])) {
                break;
            }
            if ($read === null) {
                continue;
            }
            $names = $read($deadline);
            if ($names->isFailure()) {
                return Result::databaseFailure($names->getMessage());
            }
            foreach ($names->getValue() as $row) {
                $name = trim(RowCast::string($row['name'] ?? null));
                $isAlbum = RowCast::string($row['kind'] ?? null) === MediaKind::Music->titleKind();
                if ($family === 'artist' && !$isAlbum) {
                    continue;
                }
                $distance = $this->matcher->distance($words, $name);
                if ($distance === 0 && $this->matcher->matchesTitle($words, $name)) {
                    return Result::successWithArray(['found' => [], 'whole' => true], 'Complete name found.', LogLevel::Debug);
                }
                if ($distance === null || $distance === 0) {
                    continue;
                }
                $id = RowCast::int($row['id'] ?? null);
                if (($found[$id]['distance'] ?? PHP_INT_MAX) > $distance) {
                    $found[$id] = [
                        'candidate' => new GeneralSearchCandidate($id, $name, isAlbum: $family === 'title' && $isAlbum),
                        'distance' => $distance,
                    ];
                }
            }
        }

        return Result::successWithArray(
            ['found' => $this->ranked($family, array_values($found), count($words)), 'whole' => false],
            'Names compared.',
            LogLevel::Debug,
        );
    }

    /**
     * The closest names first, then those with the fewest further words, then the shortest. An
     * artist owns many albums and is kept once.
     *
     * @param list<Found> $found
     * @return list<GeneralSearchCandidate>
     */
    private function ranked(string $family, array $found, int $wordCount): array
    {
        usort($found, fn(array $left, array $right): int => $left['distance'] <=> $right['distance']
            ?: (count($this->matcher->words($left['candidate']->name)) - $wordCount) <=> (count($this->matcher->words($right['candidate']->name)) - $wordCount)
            ?: $left['candidate']->isAlbum <=> $right['candidate']->isAlbum
            ?: strlen($left['candidate']->name) <=> strlen($right['candidate']->name)
            ?: strcasecmp($left['candidate']->name, $right['candidate']->name)
            ?: $left['candidate']->id <=> $right['candidate']->id);
        $ranked = [];
        foreach ($found as $one) {
            $ranked[$family === 'artist' ? strtolower($one['candidate']->name) : $one['candidate']->id] ??= $one['candidate'];
        }

        return array_values($ranked);
    }

    /**
     * The reads of one family, the likeliest first: the names that start with the first word and
     * two letters of the next, with its first three letters, and with its first two, and then
     * the names that hold each word's first three letters elsewhere.
     *
     * @param 'title'|'artist'|'person'|'entry' $family
     * @param non-empty-list<string> $words
     * @return list<Closure(SearchDeadline): Result<list<array<string, mixed>>>>
     */
    private function reads(string $family, array $words): array
    {
        $first = $words[0];
        $reads = $this->startingReads($family, [
            ...(isset($words[1]) ? [$first . ' ' . substr($words[1], 0, 2)] : []),
            substr($first, 0, 3),
            substr($first, 0, 2),
        ]);
        foreach ($words as $word) {
            $reads[] = fn(SearchDeadline $deadline): Result => $this->holding($family, substr($word, 0, 3), $deadline);
        }

        return $reads;
    }

    /**
     * The reads once nothing was found, for a slip in the first two letters. Each reads the names
     * under what those letters may have been, which is never a single one: a letter too many, two
     * swapped, a vowel inside a name, then every wrong or missing letter with the two after it.
     *
     * @param 'title'|'artist'|'person'|'entry' $family
     * @param non-empty-list<string> $words
     * @return list<Closure(SearchDeadline): Result<list<array<string, mixed>>>>
     */
    private function furtherReads(string $family, array $words): array
    {
        [$one, $two, $three] = str_split($words[0]);
        $inside = [];
        if (str_contains('aeiou', $two)) {
            foreach (array_diff(str_split('aeiou'), [$two]) as $vowel) {
                $inside[] = fn(SearchDeadline $deadline): Result => $this->holding($family, $one . $vowel . $three, $deadline);
            }
        }
        $letters = range('a', 'z');

        return [
            ...$this->startingReads($family, array_diff([$one . $three, $two . $one, $two . $three], [$one . $two])),
            ...$this->startingReads($family, [
                ...array_map(static fn(string $letter): string => $one . $letter . $three, $letters),
                ...array_map(static fn(string $letter): string => $letter . $two . $three, $letters),
                ...array_map(static fn(string $letter): string => $one . $letter . $two, $letters),
                ...array_map(static fn(string $letter): string => $letter . $one . $two, $letters),
            ], SettingsRegistry::GENERAL_SEARCH_CLOSE_MATCH_CANDIDATE_LIMIT),
            ...$inside,
        ];
    }

    /**
     * @param 'title'|'artist'|'person'|'entry' $family
     * @param array<string> $prefixes
     * @param int<1, max> $limit
     * @return list<Closure(SearchDeadline): Result<list<array<string, mixed>>>>
     */
    private function startingReads(string $family, array $prefixes, int $limit = SettingsRegistry::GENERAL_SEARCH_CLOSE_NAMES): array
    {
        return array_map(fn(string $prefix): Closure => fn(SearchDeadline $deadline): Result => $this->rows(match ($family) {
            'title' => GeneralSearchNames::titlesStarting($prefix, $limit),
            'artist' => GeneralSearchNames::artistsStarting($prefix, $limit),
            'person' => GeneralSearchNames::peopleStarting($prefix, $limit),
            'entry' => GeneralSearchNames::entriesStarting($prefix, $limit),
        }), array_values(array_unique($prefixes)));
    }

    /**
     * The names that hold a word starting with $prefix, read by id in slices until the deadline.
     *
     * @param 'title'|'artist'|'person'|'entry' $family
     * @return Result<list<array<string, mixed>>>
     */
    private function holding(string $family, string $prefix, SearchDeadline $deadline): Result
    {
        $limit = SettingsRegistry::GENERAL_SEARCH_CLOSE_MATCH_CANDIDATE_LIMIT;
        $match = GeneralSearchNames::expression($prefix);
        [$query, $byId] = match ($family) {
            'title' => [GeneralSearchNames::titlesHolding('title_normalized : (' . $match . ')', $limit), GeneralSearchNames::titleNames(...)],
            'artist' => [GeneralSearchNames::titlesHolding('artist : (' . $match . ')', $limit), GeneralSearchNames::artistNames(...)],
            'person' => [GeneralSearchNames::peopleHolding($match, $limit), GeneralSearchNames::personNames(...)],
            'entry' => [GeneralSearchNames::entriesHolding($match, $limit), GeneralSearchNames::entryNames(...)],
        };
        $found = $this->rows($query);
        if ($found->isFailure()) {
            return $found;
        }
        $names = [];
        foreach (array_chunk($found->getValue(), SettingsRegistry::GENERAL_SEARCH_ROW_SLICE) as $slice) {
            if ($deadline->passed()) {
                break;
            }
            $rows = $this->rows($byId(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $slice)));
            if ($rows->isFailure()) {
                return $rows;
            }
            $names = [...$names, ...$rows->getValue()];
        }

        return Result::successWithArray($names, 'Names read.', LogLevel::Debug);
    }

    /** @return Result<list<array<string, mixed>>> */
    private function rows(BuiltQuery $query): Result
    {
        return $this->statementRunner->fetchAll($query->sql, $query->bindings, 'GeneralSearchCloseMatches', LogCategory::forClass(self::class));
    }
}
