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
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleNormalizer;
use App\Web\Config\GeneralSearchTypeCatalog;
use App\Web\Query\GeneralSearchCandidate;
use App\Web\Query\GeneralSearchFamily;
use App\Web\Query\GeneralSearchFileBranch;
use App\Web\Query\GeneralSearchMusicBrainz;
use App\Web\Query\GeneralSearchNames;
use App\Web\Query\GeneralSearchRows;
use App\Web\Query\ParsedSearchQuery;
use App\Web\Query\SearchDeadline;
use App\Web\Query\SearchQueryParser;
use Closure;

/**
 * The kinds of results one search of the app-wide search can list, each read as far as it is shown.
 *
 * A family's first stage reads the names that start with the query off a name index. Its second
 * finds the names that hold its words elsewhere, and runs only when the first leaves room. Titles
 * are found whole. The other families stop at the search's deadline.
 *
 * @phpstan-type NameRow array<string, mixed>
 */
class GeneralSearchFamilies
{
    private readonly SqliteStatementRunner $statementRunner;

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $runnerFactory,
    ) {
        $this->statementRunner = $runnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultRead(),
        );
    }

    /**
     * The families of the types asked for, by the place each takes in the list.
     *
     * @param list<string> $types
     * @param list<string> $hiddenRoots folders whose titles are left out, the work folders
     * @return array{title?: GeneralSearchFamily, artist?: GeneralSearchFamily, person?: GeneralSearchFamily, entry?: GeneralSearchFamily, file?: GeneralSearchFamily}
     */
    public function of(string $query, array $types, array $hiddenRoots, SearchDeadline $deadline): array
    {
        $raw = trim($query);
        $parsed = (new SearchQueryParser())->parse($query);
        $uuid = GeneralSearchMusicBrainz::idOf($query);
        $terms = $parsed->isEmpty() ? [$raw] : $parsed->terms;
        // A year and an id operator are tests of their own, so a name starts with the rest.
        $prefix = $parsed->year === null && !$parsed->hasIdOperator() ? $raw : implode(' ', $terms);
        $families = [];

        $titleTypes = array_values(array_intersect($types, GeneralSearchTypeCatalog::titleTypes()));
        if ($titleTypes !== []) {
            $families['title'] = $this->titles($parsed, $uuid, $terms, $prefix, $titleTypes, $hiddenRoots, $deadline);
        }
        $hasText = $uuid !== null || $prefix !== '';
        if ($hasText && in_array(GeneralSearchTypeCatalog::ARTIST, $types, true)) {
            $families['artist'] = $this->artists($uuid, $terms, $prefix, $deadline);
        }
        if ($hasText && in_array(GeneralSearchTypeCatalog::PERSON, $types, true)) {
            $families['person'] = $this->people($uuid, $terms, $prefix, $deadline);
        }
        $entryKinds = array_values(array_filter(array_map(
            GeneralSearchTypeCatalog::entryKindOf(...),
            array_intersect($types, GeneralSearchTypeCatalog::entryTypes()),
        )));
        if ($hasText && $entryKinds !== []) {
            $families['entry'] = $this->entries($parsed, $uuid, $terms, $prefix, $entryKinds, $deadline);
        }
        if ($uuid === null && in_array(GeneralSearchTypeCatalog::FILE, $types, true)) {
            $files = $this->files($parsed, $raw);
            if ($files !== null) {
                $families['file'] = $files;
            }
        }

        return $families;
    }

    /**
     * The rows of the files $ids names, in that order, as far as they were read by the deadline.
     *
     * @param list<int> $ids
     * @return Result<list<array<string, mixed>>>
     */
    public function filesOfIds(array $ids, SearchDeadline $deadline): Result
    {
        $rows = [];
        foreach (array_chunk($ids, SettingsRegistry::GENERAL_SEARCH_ENTRY_SLICE) as $index => $slice) {
            if ($index > 0 && $deadline->passed()) {
                break;
            }
            $read = $this->rowsOf(GeneralSearchRows::files($slice), $slice);
            if ($read->isFailure()) {
                return $read;
            }
            $rows = [...$rows, ...$read->getValue()];
        }

        return Result::successWithArray($rows, 'Files read.', LogLevel::Debug);
    }

    /**
     * The rows of candidates found by another way than {@see of()}, in their order.
     *
     * @param 'title'|'artist'|'person'|'entry' $family
     * @param non-empty-list<GeneralSearchCandidate> $candidates
     * @param list<string> $types
     * @param list<string> $hiddenRoots
     * @return Result<list<array<string, mixed>>>
     */
    public function rowsOfCandidates(string $family, array $candidates, array $types, array $hiddenRoots): Result
    {
        $ids = self::ids($candidates);
        if ($family === 'title') {
            return $this->rowsOf(GeneralSearchRows::titles($ids, $types, $hiddenRoots, null), $ids);
        }
        if ($family === 'entry') {
            $kinds = array_values(array_filter(array_map(GeneralSearchTypeCatalog::entryKindOf(...), $types)));

            return $kinds === [] ? Result::successWithArray([], 'No entry kind.', LogLevel::Debug)
                : $this->rowsOf(GeneralSearchRows::entries($ids, $kinds, null), $ids);
        }
        $type = $family === 'artist' ? GeneralSearchTypeCatalog::ARTIST : GeneralSearchTypeCatalog::PERSON;

        return Result::successWithArray(
            array_map(static fn(GeneralSearchCandidate $candidate): array => GeneralSearchRows::named($type, $candidate), $candidates),
            'Rows named.',
            LogLevel::Debug,
        );
    }

    /**
     * @param list<string> $terms
     * @param non-empty-list<string> $types
     * @param list<string> $hiddenRoots
     */
    private function titles(ParsedSearchQuery $parsed, ?string $uuid, array $terms, string $prefix, array $types, array $hiddenRoots, SearchDeadline $deadline): GeneralSearchFamily
    {
        $words = array_map(TitleNormalizer::normalize(...), $terms);
        $start = TitleNormalizer::normalize($prefix);
        $stages = match (true) {
            $uuid !== null => [fn(): Result => $this->candidates(GeneralSearchMusicBrainz::titles($uuid))],
            $parsed->hasIdOperator() => [fn(): Result => $this->titlesOfOperators($parsed, $words)],
            default => [
                fn(): Result => $this->titlesStarting($start, $types, $parsed->year, $deadline),
                fn(): Result => $this->titlesHolding($words, $types, $parsed->year, $deadline),
                fn(): Result => $this->titlesOfId($parsed, $terms),
            ],
        };

        return new GeneralSearchFamily(
            $stages,
            fn(array $candidates): Result => $this->rowsOf(
                GeneralSearchRows::titles(self::ids($candidates), $types, $hiddenRoots, $parsed->year),
                self::ids($candidates),
            ),
            SettingsRegistry::GENERAL_SEARCH_ROW_SLICE,
            always: true,
        );
    }

    /**
     * @param non-empty-list<string> $types
     * @return Result<list<GeneralSearchCandidate>>
     */
    private function titlesStarting(string $start, array $types, ?int $year, SearchDeadline $deadline): Result
    {
        if ($start === '') {
            return self::none();
        }
        $main = $this->rows(GeneralSearchNames::titlesStarting($start, SettingsRegistry::GENERAL_SEARCH_TITLE_NAMES));
        $other = $this->rows(GeneralSearchNames::namesStarting($start, SettingsRegistry::GENERAL_SEARCH_TITLE_NAMES));
        if ($main->isFailure() || $other->isFailure()) {
            return Result::databaseFailure($main->isFailure() ? $main->getMessage() : $other->getMessage());
        }
        $candidates = [];
        foreach ($main->getValue() as $row) {
            if (self::isOfKind($row, $types) && self::isOfYear($row, $year)) {
                $candidates[] = self::starting($row, $start);
            }
        }
        // A name of a connection that is off comes back with `in_use` 0, see GeneralSearchNames::namesStarting().
        $used = array_values(array_filter($other->getValue(), static fn(array $row): bool => RowCast::int($row['in_use'] ?? 1) !== 0));
        $otherRows = $this->ofKindAndYear($used, $types, $year, $deadline);
        if ($otherRows->isFailure()) {
            return Result::databaseFailure($otherRows->getMessage());
        }
        foreach ($otherRows->getValue() as $row) {
            $candidates[] = self::starting($row, $start, GeneralSearchCandidate::OTHER_NAME);
        }

        return self::found(GeneralSearchCandidate::ranked($candidates));
    }

    /**
     * The titles that hold every word, in their main title or in one other name.
     *
     * A name is read by its id, a page each. Once that proves slow, the index of every name is
     * read in one pass instead, which is a few megabytes in a row, so no main title is left
     * unread. The other names are several times as many. Past the deadline they are read only
     * when the main titles leave a short page unfilled, and only as far as {@see readOtherNames()}.
     *
     * @param list<string> $words
     * @param non-empty-list<string> $types
     * @return Result<list<GeneralSearchCandidate>>
     */
    private function titlesHolding(array $words, array $types, ?int $year, SearchDeadline $deadline): Result
    {
        $asked = self::indexable($words);
        if ($asked === []) {
            return self::none();
        }
        $expression = GeneralSearchNames::expression(...$asked);
        $main = $this->namesOf(
            GeneralSearchNames::titlesHolding('title_normalized : (' . $expression . ')', SettingsRegistry::GENERAL_SEARCH_HELD_NAMES + 1),
            fn(array $ids): Result => $this->readByIdOrPass($ids, GeneralSearchNames::titleNames(...), GeneralSearchNames::titlesContaining($asked), $deadline),
        );
        if ($main->isFailure()) {
            return Result::databaseFailure($main->getMessage());
        }
        $candidates = [];
        $holds = self::holding($words);
        foreach ($main->getValue() as $row) {
            if (self::isOfKind($row, $types) && self::isOfYear($row, $year) && $holds($row)) {
                $candidates[] = self::candidate($row);
            }
        }
        if ($deadline->passed() && count($candidates) > SettingsRegistry::GENERAL_SEARCH_SLOW_PAGE_ROWS) {
            return self::found(GeneralSearchCandidate::ranked($candidates));
        }
        $other = $this->namesOf(
            GeneralSearchNames::namesHolding($expression, SettingsRegistry::GENERAL_SEARCH_HELD_NAMES + 1),
            fn(array $ids): Result => $this->readOtherNames($ids, GeneralSearchNames::namesContaining($asked), $deadline),
        );
        if ($other->isFailure()) {
            return Result::databaseFailure($other->getMessage());
        }
        $otherRows = $this->ofKindAndYear($other->getValue(), $types, $year, $deadline);
        if ($otherRows->isFailure()) {
            return Result::databaseFailure($otherRows->getMessage());
        }
        foreach ($otherRows->getValue() as $row) {
            if ($holds($row)) {
                $candidates[] = self::candidate($row, GeneralSearchCandidate::OTHER_NAME);
            }
        }

        return self::found(GeneralSearchCandidate::ranked($candidates));
    }

    /**
     * @param list<string> $words
     * @return Result<list<GeneralSearchCandidate>>
     */
    private function titlesOfOperators(ParsedSearchQuery $parsed, array $words): Result
    {
        $query = GeneralSearchNames::titlesOfOperators($parsed, SettingsRegistry::GENERAL_SEARCH_TITLE_NAMES);
        $titles = $query === null ? Result::successWithArray([], 'No ID.', LogLevel::Debug) : $this->rows($query);
        if ($titles->isFailure() || $titles->getValue() === [] || $words === []) {
            return $titles->isFailure()
                ? Result::databaseFailure($titles->getMessage())
                : self::found(array_map(self::candidate(...), $titles->getValue()));
        }
        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $titles->getValue());
        $names = $this->rows(GeneralSearchNames::namesOfTitles($ids));
        if ($names->isFailure()) {
            return Result::databaseFailure($names->getMessage());
        }
        $held = array_filter([...$titles->getValue(), ...$names->getValue()], self::holding($words));

        return self::found(array_values(array_map(self::candidate(...), $held)));
    }

    /**
     * @param list<string> $terms
     * @return Result<list<GeneralSearchCandidate>>
     */
    private function titlesOfId(ParsedSearchQuery $parsed, array $terms): Result
    {
        $query = $parsed->year === null && count($terms) === 1
            ? GeneralSearchNames::titlesOfId($terms[0], SettingsRegistry::GENERAL_SEARCH_ROW_SLICE)
            : null;

        return $query === null ? self::none() : $this->candidates($query, GeneralSearchCandidate::ID);
    }

    /** @param list<string> $terms */
    private function artists(?string $uuid, array $terms, string $prefix, SearchDeadline $deadline): GeneralSearchFamily
    {
        $asked = self::indexable($terms);
        $named = fn(BuiltQuery $query, Closure $tier): Result => $this->artistCandidates($query, $tier);
        $stages = $uuid !== null
            ? [fn(): Result => $named(GeneralSearchMusicBrainz::artists($uuid), static fn(string $name): int => GeneralSearchCandidate::EXACT)]
            : [
                fn(): Result => $named(
                    GeneralSearchNames::artistsStarting($prefix, SettingsRegistry::GENERAL_SEARCH_TITLE_NAMES),
                    static fn(string $name): int => GeneralSearchCandidate::startingTier($name, $prefix),
                ),
                fn(): Result => $asked === [] ? self::none() : $this->held(
                    GeneralSearchNames::titlesHolding('artist : (' . GeneralSearchNames::expression(...$asked) . ')', SettingsRegistry::GENERAL_SEARCH_HELD_NAMES),
                    GeneralSearchNames::artistNames(...),
                    $terms,
                    $deadline,
                    artists: true,
                ),
            ];

        return new GeneralSearchFamily(
            $stages,
            static fn(array $candidates): Result => Result::successWithArray(
                array_map(static fn(GeneralSearchCandidate $candidate): array => GeneralSearchRows::named(GeneralSearchTypeCatalog::ARTIST, $candidate), $candidates),
                'Artists named.',
                LogLevel::Debug,
            ),
            SettingsRegistry::GENERAL_SEARCH_ROW_SLICE,
        );
    }

    /**
     * One candidate per artist, since an artist owns many albums.
     *
     * @param Closure(string): int $tier
     * @return Result<list<GeneralSearchCandidate>>
     */
    private function artistCandidates(BuiltQuery $query, Closure $tier): Result
    {
        $rows = $this->rows($query);
        if ($rows->isFailure()) {
            return Result::databaseFailure($rows->getMessage());
        }
        $artists = [];
        foreach ($rows->getValue() as $row) {
            $name = trim(RowCast::string($row['name'] ?? null));
            if ($name !== '' && RowCast::string($row['kind'] ?? null) === MediaKind::Music->titleKind()) {
                $artists[strtolower($name)] ??= new GeneralSearchCandidate(RowCast::int($row['id'] ?? null), $name, $tier($name));
            }
        }

        return self::found(GeneralSearchCandidate::ranked(array_values($artists)));
    }

    /** @param list<string> $terms */
    private function people(?string $uuid, array $terms, string $prefix, SearchDeadline $deadline): GeneralSearchFamily
    {
        $asked = self::indexable($terms);
        $stages = $uuid !== null
            ? [fn(): Result => $this->candidates(GeneralSearchMusicBrainz::people($uuid))]
            : [
                fn(): Result => $this->startingNames(GeneralSearchNames::peopleStarting($prefix, SettingsRegistry::GENERAL_SEARCH_OTHER_NAMES), $prefix),
                fn(): Result => $asked === [] ? self::none() : $this->held(
                    GeneralSearchNames::peopleHolding(GeneralSearchNames::expression(...$asked), SettingsRegistry::GENERAL_SEARCH_HELD_NAMES),
                    GeneralSearchNames::personNames(...),
                    $terms,
                    $deadline,
                ),
            ];

        return new GeneralSearchFamily(
            $stages,
            fn(array $candidates): Result => $this->personRows($candidates, $deadline),
            SettingsRegistry::GENERAL_SEARCH_ROW_SLICE,
        );
    }

    /**
     * The rows of the people some title or entry credits. Past the deadline the credits are not
     * asked for, since the rows themselves come from the name index.
     *
     * @param non-empty-list<GeneralSearchCandidate> $candidates
     * @return Result<list<array<string, mixed>>>
     */
    private function personRows(array $candidates, SearchDeadline $deadline): Result
    {
        $credited = null;
        if (!$deadline->passed()) {
            $rows = $this->rows(GeneralSearchRows::creditedPeople(self::ids($candidates)));
            if ($rows->isFailure()) {
                return Result::databaseFailure($rows->getMessage());
            }
            $credited = array_column($rows->getValue(), null, 'id');
        }
        $people = [];
        foreach ($candidates as $candidate) {
            if ($credited === null || isset($credited[$candidate->id])) {
                $people[] = GeneralSearchRows::named(GeneralSearchTypeCatalog::PERSON, $candidate);
            }
        }

        return Result::successWithArray($people, 'People named.', LogLevel::Debug);
    }

    /**
     * @param list<string> $terms
     * @param non-empty-list<MediaKind> $kinds
     */
    private function entries(ParsedSearchQuery $parsed, ?string $uuid, array $terms, string $prefix, array $kinds, SearchDeadline $deadline): GeneralSearchFamily
    {
        $asked = self::indexable($terms);
        $stages = $uuid !== null
            ? [fn(): Result => $this->candidates(GeneralSearchMusicBrainz::entries($uuid))]
            : [
                fn(): Result => $this->startingNames(GeneralSearchNames::entriesStarting($prefix, SettingsRegistry::GENERAL_SEARCH_OTHER_NAMES), $prefix),
                fn(): Result => $asked === [] ? self::none() : $this->held(
                    GeneralSearchNames::entriesHolding(GeneralSearchNames::expression(...$asked), SettingsRegistry::GENERAL_SEARCH_HELD_NAMES),
                    GeneralSearchNames::entryNames(...),
                    $terms,
                    $deadline,
                ),
            ];

        return new GeneralSearchFamily(
            $stages,
            fn(array $candidates): Result => $this->rowsOf(GeneralSearchRows::entries(self::ids($candidates), $kinds, $parsed->year), self::ids($candidates)),
            SettingsRegistry::GENERAL_SEARCH_ENTRY_SLICE,
        );
    }

    private function files(ParsedSearchQuery $parsed, string $raw): ?GeneralSearchFamily
    {
        $terms = GeneralSearchFileBranch::terms($parsed, $raw);
        if ($terms === []) {
            return null;
        }
        $query = $parsed->hasIdOperator()
            ? GeneralSearchFileBranch::ofTitles($parsed, $terms, SettingsRegistry::GENERAL_SEARCH_HELD_NAMES)
            : GeneralSearchNames::filesStarting($raw, SettingsRegistry::GENERAL_SEARCH_HELD_NAMES);

        return new GeneralSearchFamily(
            // The index has them in name order, in which the exact name is the first.
            [fn(): Result => $this->candidates($query)],
            fn(array $candidates): Result => $this->rowsOf(GeneralSearchRows::files(self::ids($candidates)), self::ids($candidates)),
            SettingsRegistry::GENERAL_SEARCH_ENTRY_SLICE,
        );
    }

    /** @return Result<list<GeneralSearchCandidate>> */
    private function startingNames(BuiltQuery $query, string $prefix): Result
    {
        $rows = $this->rows($query);

        return $rows->isFailure()
            ? Result::databaseFailure($rows->getMessage())
            : self::found(GeneralSearchCandidate::ranked(array_map(static fn(array $row): GeneralSearchCandidate => self::starting($row, $prefix), $rows->getValue())));
    }

    /**
     * The candidates whose names hold every term, as far as their names were read by the deadline.
     * A name costs a page each here, so a slow slice ends it, and the time goes to the other kinds.
     *
     * @param Closure(non-empty-list<int>): BuiltQuery $names
     * @param list<string> $terms
     * @return Result<list<GeneralSearchCandidate>>
     */
    private function held(BuiltQuery $query, Closure $names, array $terms, SearchDeadline $deadline, bool $artists = false): Result
    {
        $found = $this->rows($query);
        if ($found->isFailure()) {
            return Result::databaseFailure($found->getMessage());
        }
        $candidates = [];
        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $found->getValue());
        // The index has answered for every word it was asked, so only a word it was not is looked for.
        $holds = self::holding(count(self::indexable($terms)) === count($terms) ? [] : $terms);
        $size = SettingsRegistry::GENERAL_SEARCH_ROW_SLICE;
        while ($ids !== [] && !$deadline->passed()) {
            $slice = array_splice($ids, 0, $size);
            if ($slice === []) {
                break;
            }
            $startedAt = $this->monotonicClock->now();
            $rows = $this->rows($names($slice));
            if ($rows->isFailure()) {
                return Result::databaseFailure($rows->getMessage());
            }
            foreach ($rows->getValue() as $row) {
                if (!$holds($row) || ($artists && RowCast::string($row['kind'] ?? null) !== MediaKind::Music->titleKind())) {
                    continue;
                }
                $candidate = self::candidate($row);
                $candidates[$artists ? strtolower(trim($candidate->name)) : $candidate->id] ??= $candidate;
            }
            if ($ids !== [] && $this->monotonicClock->now() - $startedAt > SettingsRegistry::GENERAL_SEARCH_SLOW_SLICE_SECONDS) {
                $deadline->cut();
                break;
            }
            $size = SettingsRegistry::GENERAL_SEARCH_FAST_SLICE;
        }

        return self::found(GeneralSearchCandidate::ranked(array_values($candidates)));
    }

    /**
     * The names behind the matches of $matches, read by $read.
     *
     * @param Closure(list<int>): Result<list<array<string, mixed>>> $read
     * @return Result<list<array<string, mixed>>>
     */
    private function namesOf(BuiltQuery $matches, Closure $read): Result
    {
        $found = $this->rows($matches);
        if ($found->isFailure()) {
            return $found;
        }

        return $read(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $found->getValue()));
    }

    /**
     * The other names of $ids a slice at a time, or every one of them in the statements of $pass,
     * once a slice proves slow or there are more ids than are read one by one. Past the deadline
     * two slices are read and no pass, and a pass ends at it. The search is then cut.
     *
     * @param list<int> $ids
     * @param non-empty-list<BuiltQuery> $pass
     * @return Result<list<array<string, mixed>>>
     */
    private function readOtherNames(array $ids, array $pass, SearchDeadline $deadline): Result
    {
        $fewIds = 2 * SettingsRegistry::GENERAL_SEARCH_ROW_SLICE;
        if ($deadline->passed() && count($ids) > $fewIds) {
            $deadline->cut();
            $ids = array_slice($ids, 0, $fewIds);
        }
        if (count($ids) <= SettingsRegistry::GENERAL_SEARCH_HELD_NAMES) {
            $read = $this->readById($ids, GeneralSearchNames::otherNames(...), $fewIds);
            if ($read->isFailure() || $read->getValue()['left'] === []) {
                return $read->isFailure()
                    ? Result::databaseFailure($read->getMessage())
                    : Result::successWithArray($read->getValue()['rows'], 'Names read.', LogLevel::Debug);
            }
        }
        $names = [];
        foreach ($pass as $index => $statement) {
            if ($index > 0 && $deadline->passed()) {
                $deadline->cut();
                break;
            }
            $rows = $this->rows($statement);
            if ($rows->isFailure()) {
                return $rows;
            }
            $names = [...$names, ...$rows->getValue()];
        }

        return Result::successWithArray($names, 'Names read in one pass.', LogLevel::Debug);
    }

    /**
     * The rows of $ids a slice at a time, or those of $pass, which reads every name in one run,
     * once a slice proves slow, the deadline passed, or there are more ids than are read one by one.
     *
     * @param list<int> $ids
     * @param Closure(non-empty-list<int>): BuiltQuery $byId
     * @return Result<list<array<string, mixed>>>
     */
    private function readByIdOrPass(array $ids, Closure $byId, BuiltQuery $pass, SearchDeadline $deadline): Result
    {
        $fewIds = 2 * SettingsRegistry::GENERAL_SEARCH_ROW_SLICE;
        if (count($ids) > SettingsRegistry::GENERAL_SEARCH_HELD_NAMES || ($deadline->passed() && count($ids) > $fewIds)) {
            return $this->rows($pass);
        }
        $read = $this->readById($ids, $byId, $fewIds);
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage());
        }

        return $read->getValue()['left'] === []
            ? Result::successWithArray($read->getValue()['rows'], 'Names read.', LogLevel::Debug)
            : $this->rows($pass);
    }

    /**
     * The rows of $ids a slice at a time, and the ids left once a slice proved slow and more than
     * $fewIds were to come.
     *
     * @param list<int> $ids
     * @param Closure(non-empty-list<int>): BuiltQuery $byId
     * @return Result<array{rows: list<array<string, mixed>>, left: list<int>}>
     */
    private function readById(array $ids, Closure $byId, int $fewIds): Result
    {
        $names = [];
        $size = SettingsRegistry::GENERAL_SEARCH_ROW_SLICE;
        while ($ids !== []) {
            $slice = array_splice($ids, 0, $size);
            if ($slice === []) {
                break;
            }
            $startedAt = $this->monotonicClock->now();
            $rows = $this->rows($byId($slice));
            if ($rows->isFailure()) {
                return Result::databaseFailure($rows->getMessage());
            }
            $names = [...$names, ...$rows->getValue()];
            $isSlow = $this->monotonicClock->now() - $startedAt > SettingsRegistry::GENERAL_SEARCH_SLOW_SLICE_SECONDS;
            if ($isSlow && count($ids) > $fewIds) {
                break;
            }
            $size = $isSlow ? SettingsRegistry::GENERAL_SEARCH_ROW_SLICE : SettingsRegistry::GENERAL_SEARCH_FAST_SLICE;
        }

        return Result::successWithArray(['rows' => $names, 'left' => $ids], 'Names read.', LogLevel::Debug);
    }

    /**
     * The rows whose title is of one of the kinds and of the year. A name does not say either, so
     * the titles are read by id, or by one pass of their name index once that proves slow.
     *
     * @param list<array<string, mixed>> $rows
     * @param non-empty-list<string> $types
     * @return Result<list<array<string, mixed>>>
     */
    private function ofKindAndYear(array $rows, array $types, ?int $year, SearchDeadline $deadline): Result
    {
        $isAnyKind = array_diff(GeneralSearchTypeCatalog::titleTypes(), $types) === [];
        if (($isAnyKind && $year === null) || $rows === []) {
            return Result::successWithArray($rows, 'Nothing to test.', LogLevel::Debug);
        }
        $ids = array_values(array_unique(array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $rows)));
        $titles = $this->readByIdOrPass($ids, GeneralSearchNames::titleNames(...), GeneralSearchNames::titlesOf($types, $year), $deadline);
        if ($titles->isFailure()) {
            return $titles;
        }
        $kept = [];
        foreach ($titles->getValue() as $title) {
            if (self::isOfKind($title, $types) && self::isOfYear($title, $year)) {
                $kept[RowCast::int($title['id'] ?? null)] = true;
            }
        }

        return Result::successWithArray(
            array_values(array_filter($rows, static fn(array $row): bool => isset($kept[RowCast::int($row['id'] ?? null)]))),
            'Titles of the kinds and the year kept.',
            LogLevel::Debug,
        );
    }

    /** @return Result<list<GeneralSearchCandidate>> */
    private function candidates(BuiltQuery $query, int $source = GeneralSearchCandidate::MAIN_NAME): Result
    {
        $rows = $this->rows($query);

        return $rows->isFailure()
            ? Result::databaseFailure($rows->getMessage())
            : self::found(array_map(static fn(array $row): GeneralSearchCandidate => self::candidate($row, $source), $rows->getValue()));
    }

    /**
     * The rows a statement reads by id, in the order of $ids.
     *
     * @param list<int> $ids
     * @return Result<list<array<string, mixed>>>
     */
    private function rowsOf(BuiltQuery $query, array $ids): Result
    {
        $rows = $this->rows($query);
        if ($rows->isFailure()) {
            return $rows;
        }
        $place = array_flip($ids);
        $ordered = $rows->getValue();
        usort($ordered, static fn(array $left, array $right): int => $place[RowCast::int($left['entity_id'] ?? null)] <=> $place[RowCast::int($right['entity_id'] ?? null)]);

        return Result::successWithArray($ordered, 'Rows read.', LogLevel::Debug);
    }

    /** @return Result<list<array<string, mixed>>> */
    private function rows(BuiltQuery $query): Result
    {
        return $this->statementRunner->fetchAll($query->sql, $query->bindings, 'GeneralSearchFamilies', LogCategory::forClass(self::class));
    }

    /**
     * The words the full-text index is asked for, the longest four. A short word reads a long
     * list of matches, and one letter or digit matches a fifth of every name. {@see holding()}
     * tests a name for the rest.
     *
     * @param list<string> $words
     * @return list<string>
     */
    private static function indexable(array $words): array
    {
        $indexable = array_values(array_unique(array_filter($words, static fn(string $word): bool => preg_match('/^[a-z0-9]?$/i', $word) !== 1
            && preg_match('/[\p{L}\p{N}]/u', $word) === 1)));
        usort($indexable, static fn(string $left, string $right): int => strlen($right) <=> strlen($left));

        return array_slice($indexable, 0, SettingsRegistry::GENERAL_SEARCH_INDEX_WORDS);
    }

    /**
     * The test that a row's name holds, for each word, a word that starts with it.
     *
     * @param list<string> $words
     * @return Closure(array<string, mixed>): bool
     */
    private static function holding(array $words): Closure
    {
        $patterns = [];
        foreach ($words as $word) {
            $parts = preg_split('/[^\p{L}\p{N}\p{M}]+/u', TitleNormalizer::normalize($word), -1, PREG_SPLIT_NO_EMPTY);
            if ($parts !== false && $parts !== []) {
                $patterns[] = '/(?<![\p{L}\p{N}])'
                    . implode('[^\p{L}\p{N}\p{M}]+', array_map(static fn(string $part): string => preg_quote($part, '/'), $parts)) . '/iu';
            }
        }

        return static function (array $row) use ($patterns): bool {
            if ($patterns === []) {
                return true;
            }
            $name = TitleNormalizer::normalize(RowCast::string($row['name'] ?? null));

            return array_all($patterns, static fn(string $pattern): bool => preg_match($pattern, $name) === 1);
        };
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $types
     */
    private static function isOfKind(array $row, array $types): bool
    {
        return in_array(RowCast::nullableString($row['kind'] ?? null) ?? MediaKind::Movie->titleKind(), $types, true);
    }

    /** @param array<string, mixed> $row */
    private static function isOfYear(array $row, ?int $year): bool
    {
        return $year === null || RowCast::int($row['release_year'] ?? null) === $year
            || str_contains(RowCast::string($row['name'] ?? null), (string) $year);
    }

    /** @param array<string, mixed> $row */
    private static function candidate(array $row, int $source = GeneralSearchCandidate::MAIN_NAME): GeneralSearchCandidate
    {
        return new GeneralSearchCandidate(
            RowCast::int($row['id'] ?? null),
            RowCast::string($row['name'] ?? null),
            GeneralSearchCandidate::HOLDS,
            $source,
            self::isAlbum($row),
        );
    }

    /** @param array<string, mixed> $row */
    private static function starting(array $row, string $prefix, int $source = GeneralSearchCandidate::MAIN_NAME): GeneralSearchCandidate
    {
        $name = RowCast::string($row['name'] ?? null);

        return new GeneralSearchCandidate(RowCast::int($row['id'] ?? null), $name, GeneralSearchCandidate::startingTier($name, $prefix), $source, self::isAlbum($row));
    }

    /** @param array<string, mixed> $row */
    private static function isAlbum(array $row): bool
    {
        return RowCast::string($row['kind'] ?? null) === MediaKind::Music->titleKind();
    }

    /**
     * @param list<GeneralSearchCandidate> $candidates
     * @return Result<list<GeneralSearchCandidate>>
     */
    private static function found(array $candidates): Result
    {
        return Result::successWithArray($candidates, 'Candidates found.', LogLevel::Debug);
    }

    /** @return Result<list<GeneralSearchCandidate>> */
    private static function none(): Result
    {
        return self::found([]);
    }

    /**
     * @param non-empty-list<GeneralSearchCandidate> $candidates
     * @return non-empty-list<int>
     */
    private static function ids(array $candidates): array
    {
        return array_map(static fn(GeneralSearchCandidate $candidate): int => $candidate->id, $candidates);
    }
}
