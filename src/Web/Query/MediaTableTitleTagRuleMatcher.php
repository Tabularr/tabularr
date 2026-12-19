<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainConnection;
use App\Core\Database\PathScopeColumn;
use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\RowCast;
use App\Library\Files\DeleteReason;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\Models\TitleTagRuleMatchResult;
use App\Library\TitleTags\TitleTagFileScope;
use App\Library\TitleTags\TitleTagRuleMatcher;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaServer\Support\MediaServerWinningRow;
use App\MediaTable\Presets\LibraryRuleReferences;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use App\Web\Models\MediaQueryState;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Services\ConditionSentence;
use App\Web\Services\FilterRuleText;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaServerGroupVisibility;

/**
 * Reuses the Media Table's normalized rule vocabulary and bound SQL compiler,
 * then rolls matching live files up to durable title ids.
 *
 * A work folder's titles are in none of the three answers, so a rule neither adds a tag to
 * one nor removes one from it. The media table hides their files.
 *
 * Only the files the rule's File Extensions field names count, as {@see TitleTagFileScope} says, so
 * a file outside it neither matches nor leaves its title unknown, and a title that never had a file
 * inside it does not match. An empty field counts every file. A title whose files inside it are all
 * gone from disk is unknown, because the files may come back, as the files on a drive that is not
 * mounted do, so a Maintain rule never takes a tag off a title only because its file is missing.
 */
final class MediaTableTitleTagRuleMatcher implements TitleTagRuleMatcher
{
    /** The reason the preview gives for a title whose files the rule looks at are all missing. */
    public const string MISSING_FILES_REASON = 'Every file of the title that the rule looks at is missing';

    /** The reason the preview gives for a title with a file whose value the rule reads Tabularr is working out again. */
    public const string WAITING_REASON = 'Tabularr is working out again a value the rule reads from a file of the title';

    private readonly SqliteStatementRunner $runner;

    /**
     * @param LibraryRegistry|null $libraryRegistry the work folders a rule leaves alone, or null for
     *        a database that has none, as the preset website's invented library
     */
    public function __construct(
        MainConnection $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaTableQueryBuilder $queryBuilder,
        private readonly MediaFilterRuleResolver $ruleResolver,
        private readonly ?LibraryRegistry $libraryRegistry,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner(
            $mainDatabase->getDb(),
            $logger,
            SqliteRetryPolicy::defaultWrite(),
        );
    }

    /**
     * @param list<int> $scopeTitleIds
     * @return Result<TitleTagRuleMatchResult>
     */
    public function match(TitleTagRule $rule, array $scopeTitleIds = []): Result
    {
        $libraries = $this->namedLibraries($rule->conditions);
        if ($libraries->isFailure()) {
            return $libraries;
        }
        $normalizedRules = $this->ruleResolver->resolveStandaloneRules($rule->conditions, $libraries->getValue());
        if ($normalizedRules === []) {
            return Result::invalidArgumentFailure('The title tag rule has no valid conditions.');
        }

        $scopeIds = self::positiveIds($scopeTitleIds);
        $allTitleIds = $this->allTitleIds($scopeIds);
        if ($allTitleIds->isFailure()) {
            return $allTitleIds;
        }
        $workFolderTitleIds = $this->workFolderTitleIds($scopeIds);
        if ($workFolderTitleIds->isFailure()) {
            return $workFolderTitleIds;
        }
        $hiddenTitleIds = $workFolderTitleIds->getValue();
        $unknownGroups = [];
        $extensions = TitleTagFileScope::extensions($rule->fileExtensions, $this->ruleResolver->extensionGroups(), $unknownGroups);

        $state = MediaQueryState::forFilterRules($normalizedRules);
        $matchingFiles = $this->queryBuilder->buildAllIdsQuery($state, $scopeIds === []);
        $scopeSql = self::scopeSql('matched_item.media_title_id', $scopeIds);
        $fileScope = self::fileScope('matched_file', $extensions);

        // Never correlate the compiled filter query per title: as an EXISTS
        // predicate SQLite re-evaluates the whole derived table for every
        // candidate row, which turns one preview into minutes of work on a
        // production-sized catalog. Each mode below evaluates the filter query
        // once and finishes with cheap id-set arithmetic.
        $matches = match ($rule->fileMatchMode) {
            // Titles that still have a live file OUTSIDE the matching set…
            /* sql-identifier: scopeSql() builds a run of inline integer ids, each cast to int by the caller, over the filter query's own bound fragment */
            'every_file' => $this->runner->fetchColumnList(
                "SELECT /* bulk-read-allow: one id per title */ DISTINCT matched_item.media_title_id
                   FROM media_files matched_file
                   JOIN media_items matched_item ON matched_item.id = matched_file.media_item_id
                  WHERE matched_file.deleted_at IS NULL
                    AND matched_file.id NOT IN (SELECT matching.id FROM ({$matchingFiles->sql}) matching)
                    {$scopeSql}{$fileScope->sql}
                  ORDER BY matched_item.media_title_id",
                $matchingFiles->bindings + $fileScope->bindings,
                'titles with a non-matching file',
                LogCategory::forClass(self::class),
            ),
            // …otherwise: titles that own at least one matching live file.
            /* sql-identifier: scopeSql() builds a run of inline integer ids, each cast to int by the caller, over the filter query's own bound fragment */
            default => $this->runner->fetchColumnList(
                "SELECT /* bulk-read-allow: one id per title */ DISTINCT matched_item.media_title_id
                   FROM ({$matchingFiles->sql}) matching
                   JOIN media_files matched_file ON matched_file.id = matching.id
                   JOIN media_items matched_item ON matched_item.id = matched_file.media_item_id
                  WHERE 1 = 1 {$scopeSql}{$fileScope->sql}
                  ORDER BY matched_item.media_title_id",
                $matchingFiles->bindings + $fileScope->bindings,
                'titles with a matching file',
                LogCategory::forClass(self::class),
            ),
        };
        if ($matches->isFailure()) {
            return $matches;
        }

        // any_file matches directly; every_file/no_file are the complement of
        // the single-pass query within the titles that have live files at all.
        $matchingTitleIds = self::rowIds($matches->getValue());
        $missing = [
            ...self::unreadableReasons($normalizedRules, $this->vocabulary()),
            ...array_map(static fn(string $group): string => "The extensions in the rule's sentence name " . $group . ', and Tabularr has no extension group by that name', $unknownGroups),
        ];
        $liveTitles = $this->titleIdsWithLiveFiles($scopeIds, $extensions);
        if ($liveTitles->isFailure()) {
            return $liveTitles;
        }
        if (($rule->fileMatchMode === 'no_file' && $missing !== []) || ($rule->fileMatchMode === 'every_file' && $unknownGroups !== [])) {
            // What no file matches is unknown where part of the rule can match nothing, and so is
            // what every file matches when a group the rule names is gone, because nothing says
            // which files the group held.
            $matchingTitleIds = [];
        } elseif ($rule->fileMatchMode === 'every_file' || $rule->fileMatchMode === 'no_file') {
            $matchingTitleIds = array_values(array_diff($liveTitles->getValue(), $matchingTitleIds));
        }
        $unknown = $missing === []
            ? $this->unknownTitleIds($normalizedRules, $scopeIds, $extensions)
            : Result::successWithArray([
                // With file extensions, a title with no live file inside them is one the rule does not
                // match, unless a group the rule names is gone, because then any title may hold files of it.
                'title_ids' => $extensions === null || $unknownGroups !== [] ? $allTitleIds->getValue() : $liveTitles->getValue(),
                'reasons' => $missing,
            ], 'Every title without a match is unknown, because part of the rule can match nothing.', LogLevel::Debug);
        if ($unknown->isFailure()) {
            return $unknown;
        }
        if ($rule->fileMatchMode === 'no_file') {
            // That no file matches is known only once the data every file is judged by is
            // there, so a title with a file MediaInfo has not read yet is undecided and not a
            // match, because the unread file may be the one that matches.
            $matchingTitleIds = array_values(array_diff($matchingTitleIds, $unknown->getValue()['title_ids']));
        }
        $missingOnly = $this->titleIdsWithOnlyMissingFiles($scopeIds, $extensions);
        if ($missingOnly->isFailure()) {
            return $missingOnly;
        }
        $unknownReasons = $unknown->getValue()['reasons'];
        $undecided = array_values(array_diff($missingOnly->getValue(), $matchingTitleIds, $hiddenTitleIds));
        if ($undecided !== []) {
            $unknownReasons[] = self::MISSING_FILES_REASON;
        }
        $matchingTitleIds = array_values(array_diff($matchingTitleIds, $hiddenTitleIds));
        $unknownTitleIds = array_values(array_unique(array_diff(
            [...$unknown->getValue()['title_ids'], ...$undecided],
            $matchingTitleIds,
            $hiddenTitleIds,
        )));
        sort($unknownTitleIds);
        if ($unknownTitleIds === []) {
            // A title with an unread file matches once another of its files does, so the reason
            // belongs to no unknown title, and the preview gives none beside "0 unknown".
            $unknownReasons = [];
        }
        $nonMatchingTitleIds = array_values(array_diff(
            $allTitleIds->getValue(),
            $matchingTitleIds,
            $unknownTitleIds,
            $hiddenTitleIds,
        ));

        return Result::successWithObject(
            new TitleTagRuleMatchResult(
                matchingTitleIds: $matchingTitleIds,
                nonMatchingTitleIds: $nonMatchingTitleIds,
                unknownTitleIds: $unknownTitleIds,
                unknownReasons: $unknownReasons,
                conditionsText: self::conditionsText($rule->conditions, $this->vocabulary()),
                waitingTitleIds: array_values(array_intersect($unknownTitleIds, $unknown->getValue()['waiting_ids'] ?? [])),
            ),
            'Title tag rule evaluated.',
            LogLevel::Debug,
        );
    }

    /**
     * How many titles a rule judges: every title but a work folder's, which the Media Table hides. The
     * three answers of {@see match()} together hold exactly these.
     *
     * @return Result<int>
     */
    public function judgedTitleCount(): Result
    {
        $all = $this->allTitleIds([]);
        if ($all->isFailure()) {
            return $all;
        }
        $hidden = $this->workFolderTitleIds([]);
        if ($hidden->isFailure()) {
            return $hidden;
        }

        return Result::successWithInt(count(array_diff($all->getValue(), $hidden->getValue())), 'Counted the titles a rule judges.', LogLevel::Debug);
    }

    /**
     * The builder's words on this install, read anew each time because a library can be added
     * while the worker runs. A database with no library registry, as the preset website's
     * invented library, takes the words that cover music as well.
     */
    private function vocabulary(): LibraryVocabulary
    {
        return $this->libraryRegistry === null ? new LibraryVocabulary(true) : LibraryVocabulary::of($this->libraryRegistry);
    }

    /**
     * The conditions that are on, as a person says them, joined by their And and Or.
     *
     * @param list<array<string, mixed>> $conditions
     */
    private static function conditionsText(array $conditions, LibraryVocabulary $vocabulary): string
    {
        return ConditionSentence::of($conditions, $vocabulary);
    }

    /**
     * Why some of the rule's conditions, or some of their values, can match nothing, such as a
     * service without a connection. A title such a condition leaves out is unknown rather than a
     * definite non-match, so a tag the rule added stays.
     *
     * @param array<int, array<string, mixed>> $rules
     * @return list<string>
     */
    private static function unreadableReasons(array $rules, LibraryVocabulary $vocabulary): array
    {
        $reasons = [];
        foreach ($rules as $rule) {
            $unread = Cast::toString($rule[FilterRuleReader::PARTLY_READ] ?? '');
            if ($unread !== '') {
                $reasons[] = 'The condition ' . FilterRuleText::describe($rule, $vocabulary) . ' is read in part, because ' . $unread;
                continue;
            }
            if (!FilterRuleReader::matchesNothing($rule)) {
                continue;
            }
            $reason = Cast::toString($rule[FilterRuleReader::REASON]);
            if ($reason !== '') {
                $reasons[] = 'The condition ' . FilterRuleText::describe($rule, $vocabulary) . ' cannot be read, because ' . $reason;
                continue;
            }
            $missing = null;
            foreach ([$rule, $rule['compare_to'] ?? null] as $operand) {
                if (is_array($operand) && is_string($operand['source'] ?? null)) {
                    $missing ??= MediaServerGroupVisibility::missingGroupSentence($operand['source']);
                }
            }
            $reasons[] = $missing ?? 'A condition of the rule cannot be read';
        }

        return array_values(array_unique($reasons));
    }

    /**
     * The libraries a condition can name, or none for a rule with no condition on a library.
     *
     * @param array<int|string, mixed> $conditions
     * @return Result<array<int, array<string, mixed>>>
     */
    private function namedLibraries(array $conditions): Result
    {
        $names = static fn(mixed $condition): bool => is_array($condition)
            && LibraryRuleReferences::isLibraryField(Cast::toString($condition['source'] ?? ''), Cast::toString($condition['field'] ?? ''));
        if (!array_any($conditions, $names)) {
            return Result::successWithArray([], 'The rule names no library.', LogLevel::Debug);
        }

        return $this->runner->fetchAll('SELECT id, name FROM libraries WHERE deleted_at IS NULL', [], 'libraries a rule can name', LogCategory::forClass(self::class));
    }

    /**
     * Titles that own at least one live file the rule looks at. It is the universe every_file
     * and no_file complement against, because a title with no such file can neither match on
     * every file nor match on no file.
     *
     * @param list<int> $scopeTitleIds
     * @param list<string>|null $extensions the extensions the rule looks at, or null for every file
     * @return Result<list<int>>
     */
    private function titleIdsWithLiveFiles(array $scopeTitleIds, ?array $extensions): Result
    {
        $fileScope = self::fileScope('live_file', $extensions);
        /* sql-identifier: scopeSql() builds a run of inline integer ids, each cast to int by the caller, and fileScope() binds every extension */
        $rows = $this->runner->fetchColumnList(
            'SELECT /* bulk-read-allow: one id per title */ DISTINCT mi.media_title_id
               FROM media_items mi
               JOIN media_files live_file ON live_file.media_item_id = mi.id
              WHERE live_file.deleted_at IS NULL '
                . self::scopeSql('mi.media_title_id', $scopeTitleIds)
                . $fileScope->sql
                . ' ORDER BY mi.media_title_id',
            $fileScope->bindings,
            'titles with live files',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(self::rowIds($rows->getValue()), 'Live-file titles loaded.', LogLevel::Debug);
    }

    /**
     * Titles that have a missing file the rule looks at and no live one, which the rule cannot
     * judge until the file is back or a person purges it. Only a file a scan found gone from disk
     * counts, because it may come back. A file that was trashed, replaced, renamed, or upgraded is
     * gone for good or lives on in another row, and a title that never had a file the rule looks at
     * lacks nothing that may come back, so neither leaves its title undecided.
     *
     * @param list<int> $scopeTitleIds
     * @param list<string>|null $extensions the extensions the rule looks at, or null for every file
     * @return Result<list<int>>
     */
    private function titleIdsWithOnlyMissingFiles(array $scopeTitleIds, ?array $extensions): Result
    {
        $missingScope = self::fileScope('gone_file', $extensions);
        $liveScope = self::fileScope('live_file', $extensions);
        /* sql-identifier: scopeSql() builds a run of inline integer ids, each cast to int by the caller, and fileScope() binds every extension under the same names in both statements */
        $rows = $this->runner->fetchColumnList(
            'SELECT /* bulk-read-allow: one id per title */ DISTINCT gone_item.media_title_id
               FROM media_items gone_item
               JOIN media_files gone_file ON gone_file.media_item_id = gone_item.id
              WHERE gone_file.deleted_at IS NOT NULL AND gone_file.deleted_reason = :missing_reason '
                . self::scopeSql('gone_item.media_title_id', $scopeTitleIds)
                . $missingScope->sql . '
                AND NOT EXISTS (
                    SELECT 1 FROM media_items live_item
                      JOIN media_files live_file ON live_file.media_item_id = live_item.id
                     WHERE live_item.media_title_id = gone_item.media_title_id
                       AND live_file.deleted_at IS NULL' . $liveScope->sql . ')
              ORDER BY gone_item.media_title_id',
            [':missing_reason' => [DeleteReason::MISSING, SQLITE3_TEXT]] + $missingScope->bindings + $liveScope->bindings,
            'titles with only missing files',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(self::rowIds($rows->getValue()), 'Missing-file titles loaded.', LogLevel::Debug);
    }

    /**
     * @param list<int> $scopeTitleIds
     * @return Result<list<int>>
     */
    private function allTitleIds(array $scopeTitleIds): Result
    {
        /* sql-identifier: scopeSql() builds a run of inline integer ids, each cast to int by the caller */
        $rows = $this->runner->fetchColumnList(
            'SELECT id FROM media_titles WHERE 1 = 1 ' . self::scopeSql('id', $scopeTitleIds) . ' ORDER BY id',
            [],
            'all title ids',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(self::rowIds($rows->getValue()), 'Rule title scope loaded.', LogLevel::Debug);
    }

    /**
     * The titles at or under a work folder's path, which the rule leaves alone.
     *
     * @param list<int> $scopeTitleIds
     * @return Result<list<int>>
     */
    private function workFolderTitleIds(array $scopeTitleIds): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $parts = [];
        $bindings = [];
        foreach ($this->libraryRegistry?->getWorkFolders() ?? [] as $workFolder) {
            foreach ($workFolder->paths as $path) {
                $fragment = PathScopeCondition::directoryFragment($path->path, $allocator, PathScopeColumn::TitlePath);
                if ($fragment === null) {
                    continue;
                }
                $parts[] = $fragment->sql;
                $bindings = array_merge($bindings, $fragment->bindings);
            }
        }
        if ($parts === []) {
            return Result::successWithArray([], 'No work folder.', LogLevel::Debug);
        }

        /* sql-identifier: the path ranges come from PathScopeCondition with bound values, and scopeSql() builds a run of inline integer ids, each cast to int by the caller */
        $rows = $this->runner->fetchColumnList(
            'SELECT id FROM media_titles' . PathScopeCondition::TITLE_SCOPE_INDEX_HINT
                . ' WHERE (' . implode(' OR ', $parts) . ')' . self::scopeSql('id', $scopeTitleIds),
            $bindings,
            'work folder title ids',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(self::rowIds($rows->getValue()), NameMark::fromStars('*Work folder* titles loaded.'), LogLevel::Debug);
    }

    /**
     * Missing satellite data is unknown, never a definitive non-match. A condition that matches
     * a missing value, `is_null` or a negative operator, is decided without it, and the title is
     * a match.
     *
     * MediaInfo's data is missing only for a file MediaInfo has not read, because a file it read
     * and that has no track of a kind has none of that kind, a known fact. Only the live files the
     * rule looks at count, so a file outside its File Extensions leaves no title unknown.
     *
     * @param array<int, array<string, mixed>> $rules
     * @param list<int> $scopeTitleIds
     * @param list<string>|null $extensions the extensions the rule looks at, or null for every file
     * @return Result<array{title_ids: list<int>, reasons: list<string>}>
     */
    private function unknownTitleIds(array $rules, array $scopeTitleIds, ?array $extensions): Result
    {
        $fileScope = self::fileScope('missing_file', $extensions);
        // Media-server sources, generated per service so a rule written against
        // `jellyfin_title` is classified unknown on missing data as one against
        // `plex_title` is. A hand-written list treats a new service's missing satellite as
        // a definite non-match, so the tag is removed rather than left alone, which is the
        // opposite of this method's contract.
        // Only the title and file grains carry a satellite-presence check, matching the
        // pre-Phase-2 shape.
        $mediaServerChecks = [];
        foreach (MediaServerColumnGroups::allGroups() as $mediaServerGroup) {
            if ($mediaServerGroup['grain'] !== 'title' && $mediaServerGroup['grain'] !== 'file') {
                continue;
            }
            $service = $mediaServerGroup['service'];
            $scope = $service === null
                ? ''
                : MediaServerWinningRow::servicePredicate('source_row', $service);
            $label = ($service === null ? 'Media server' : $service->label())
                . ' ' . $mediaServerGroup['grain'] . ' metadata is missing';

            $mediaServerChecks[$mediaServerGroup['key']] = $mediaServerGroup['grain'] === 'title'
                ? [
                    $label,
                    'NOT EXISTS (SELECT 1 FROM mediaserver_titles source_row WHERE source_row.media_title_id = mt.id'
                    . $scope . MediaServerWinningRow::inUsePredicate('source_row') . ')',
                ]
                : [
                    $label,
                    self::missingFileSatelliteSql('mediaserver_files', $fileScope->sql, $scope . MediaServerWinningRow::inUsePredicate('source_row')),
                ];
        }

        // A metadata provider's title grain, generated per provider type the same way.
        foreach (MetadataProviderColumnGroups::allGroups() as $providerGroup) {
            if ($providerGroup['grain'] === 'title') {
                $mediaServerChecks[$providerGroup['key']] = [
                    MetadataProviderColumnGroups::typeLabel($providerGroup['type']) . ' title metadata is missing',
                    'NOT ' . MetadataProviderWinningRow::linkedExists('mt.id', $providerGroup['type']),
                ];
            }
        }

        // MediaInfo writes a file's general row with every track and tag it read, so one test
        // answers each of its sources.
        $unreadByMediaInfo = [
            'MediaInfo has not read every file of the title yet',
            self::missingFileSatelliteSql('mediainfo_general_tracks', $fileScope->sql),
        ];
        $sourceChecks = $mediaServerChecks + [
            'mediamanager_title' => [
                'Media manager title metadata is missing',
                'NOT EXISTS (SELECT 1 FROM mediamanager_titles source_row WHERE source_row.media_title_id = mt.id AND '
                    . ConnectionInUseSql::predicate('source_row.connection_id') . ')',
            ],
            'mediamanager_file' => [
                'Media manager file metadata is missing',
                self::missingFileSatelliteSql('mediamanager_files', $fileScope->sql, ' AND ' . ConnectionInUseSql::predicate('source_row.connection_id')),
            ],
            'general' => $unreadByMediaInfo,
            'video' => $unreadByMediaInfo,
            'audio' => $unreadByMediaInfo,
            'text' => $unreadByMediaInfo,
            'music' => $unreadByMediaInfo,
        ];

        $requestedSources = [];
        $waitingTitleIds = [];
        $waitingKeys = [];
        foreach ($rules as $rule) {
            $source = is_string($rule['source'] ?? null) ? $rule['source'] : '';
            if (isset($sourceChecks[$source])) {
                $requestedSources[$source] = true;
            }
            $field = is_string($rule['field'] ?? null) ? $rule['field'] : '';
            $waitingKeys[] = $source . '.' . $field;
        }
        // A file whose value the rule reads waits while Tabularr works it out again, and a filter
        // leaves it out of the rule and of its negation, so its title is undecided until then.
        // A file that waits has a general row, so the test is asked only while some file waits, and a
        // file with no row is the unread file the check above names.
        $waits = WaitingMediaInfo::anyRowWaitsSql('source_row', $waitingKeys);
        if ($waits !== null) {
            /* sql-identifier: anyRowWaitsSql() builds its test from the literal columns and version numbers of WaitingMediaInfo */
            $anyWaits = $this->runner->exists('SELECT 1 FROM mediainfo_general_tracks source_row WHERE ' . $waits, [], 'files that wait', LogCategory::forClass(self::class));
            if ($anyWaits->isFailure()) {
                return $anyWaits;
            }
            if ($anyWaits->getValue() === true) {
                $sourceChecks['waiting'] = [self::WAITING_REASON, self::missingFileSatelliteSql('mediainfo_general_tracks', $fileScope->sql, ' AND NOT ' . $waits)];
                $requestedSources['waiting'] = true;
                // The titles with a file whose row waits are counted apart, so the preview says how
                // many of its unknown titles wait, as a filter says how many files it leaves out. A
                // file with no row is one MediaInfo has not read, which the check above names.
                $waiting = $this->titleIdsWhere("EXISTS (
                    SELECT 1
                      FROM media_items missing_item
                      JOIN media_files missing_file ON missing_file.media_item_id = missing_item.id
                      JOIN mediainfo_general_tracks source_row ON source_row.media_file_id = missing_file.id
                     WHERE missing_item.media_title_id = mt.id
                       AND missing_file.deleted_at IS NULL{$fileScope->sql}
                       AND {$waits}
                )", $scopeTitleIds, $extensions, $fileScope);
                if ($waiting->isFailure()) {
                    return $waiting;
                }
                $waitingTitleIds = $waiting->getValue();
            }
        }
        if ($requestedSources === []) {
            return Result::successWithArray(
                ['title_ids' => [], 'reasons' => [], 'waiting_ids' => []],
                'Rule has no incomplete satellite sources.',
                LogLevel::Debug,
            );
        }

        $predicates = [];
        $reasons = [];
        foreach (array_keys($requestedSources) as $source) {
            $reasons[$sourceChecks[$source][0]] = true;
            $predicates['(' . $sourceChecks[$source][1] . ')'] = true;
        }
        $rows = $this->titleIdsWhere(implode(' OR ', array_keys($predicates)), $scopeTitleIds, $extensions, $fileScope);
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray([
            'title_ids' => $rows->getValue(),
            'reasons' => array_keys($reasons),
            'waiting_ids' => $waitingTitleIds,
        ], 'Unknown title-tag rule outcomes loaded.', LogLevel::Debug);
    }

    /**
     * The titles in scope that meet `$predicate`, one of the literal source checks of
     * {@see unknownTitleIds()} or several joined by OR, among those with a live file the rule looks
     * at, because a title with none is one the rule does not match, so missing data leaves it known.
     *
     * @param list<int> $scopeTitleIds
     * @param list<string>|null $extensions
     * @return Result<list<int>>
     */
    private function titleIdsWhere(string $predicate, array $scopeTitleIds, ?array $extensions, SqlFragment $fileScope): Result
    {
        $looksAtFile = $extensions === null ? '' : ' AND EXISTS (SELECT 1 FROM media_items missing_item
              JOIN media_files missing_file ON missing_file.media_item_id = missing_item.id
             WHERE missing_item.media_title_id = mt.id AND missing_file.deleted_at IS NULL' . $fileScope->sql . ')';
        /* sql-identifier: the predicate is made of the literal source checks of unknownTitleIds(), scopeSql() builds a run of inline integer ids, each cast to int by the caller, and fileScope() binds every extension */
        $rows = $this->runner->fetchColumnList(
            'SELECT mt.id
               FROM media_titles mt
              WHERE (' . $predicate . ')' . $looksAtFile . '
                ' . self::scopeSql('mt.id', $scopeTitleIds) . '
              ORDER BY mt.id',
            $fileScope->bindings,
            'unknown titles',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(self::rowIds($rows->getValue()));
    }

    /**
     * The test that the title has a live file the rule looks at with no row in `$table`.
     *
     * @param string $fileScope            the ` AND …`-prefixed test of the files the rule looks
     *                                     at, on `missing_file`, or empty for every file
     * @param string $extraSourcePredicate an optional ` AND …`-prefixed fragment narrowing
     *                                     the satellite rows that count as present, which
     *                                     scopes the shared `mediaserver_files` table to
     *                                     one service.
     */
    private static function missingFileSatelliteSql(string $table, string $fileScope = '', string $extraSourcePredicate = ''): string
    {
        return "EXISTS (
            SELECT 1
              FROM media_items missing_item
              JOIN media_files missing_file ON missing_file.media_item_id = missing_item.id
             WHERE missing_item.media_title_id = mt.id
               AND missing_file.deleted_at IS NULL{$fileScope}
               AND NOT EXISTS (
                    SELECT 1 FROM {$table} source_row
                     WHERE source_row.media_file_id = missing_file.id{$extraSourcePredicate}
               )
        )";
    }

    /**
     * The ` AND …` test that a file of alias `$alias` has one of the extensions, each bound, or
     * nothing for every file. The names are the same in each statement, because each statement
     * binds its own.
     *
     * @param list<string>|null $extensions
     */
    private static function fileScope(string $alias, ?array $extensions): SqlFragment
    {
        if ($extensions === null) {
            return new SqlFragment('', []);
        }
        if ($extensions === []) {
            return new SqlFragment(' AND 0', []);
        }
        $allocator = new SqlPlaceholderAllocator('rule_extension');
        $bindings = [];
        foreach ($extensions as $extension) {
            $bindings[$allocator->next()] = [$extension, SQLITE3_TEXT];
        }

        return new SqlFragment(' AND LOWER(' . $alias . '.file_extension) IN (' . implode(', ', array_keys($bindings)) . ')', $bindings);
    }

    /** @param list<int> $ids */
    private static function scopeSql(string $column, array $ids): string
    {
        return $ids === [] ? '' : ' AND ' . $column . ' IN (' . implode(',', $ids) . ')';
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function positiveIds(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
    }

    /**
     * @param list<mixed> $rows
     * @return list<int>
     */
    private static function rowIds(array $rows): array
    {
        return array_values(array_filter(array_map(RowCast::int(...), $rows)));
    }
}
