<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ListWords;
use App\Library\Exclusions\ExtensionListParser;
use App\Library\Extensions\ExtensionGroups;
use App\Library\TitleTags\TitleTagRepository;
use App\MediaTable\Fields\FieldComparisonRuleValidator;
use App\MediaTable\Fields\FilterValueParser;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\FilterValueChoices;
use App\MediaTable\Presets\LibraryRuleReferences;
use App\MediaTable\Presets\UiPreset;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Query\FilterRuleReader;
use App\Web\Query\FilterValueConditions;
use App\Web\Query\MediaManagerGate;
use App\Web\Query\TaskResultColumnSql;
use App\Web\Repositories\MediaManagerLookupRepository;

/**
 * Resolves the active filter preset from a Media Table context into a
 * validated, normalized list of filter rules ready to be assigned to
 * MediaQueryState::$filterRules.
 *
 * It lives apart from MediaTableService so the concern of turning a additional files into
 * a rule array is testable on its own. Its one collaborator is MediaManagerLookupRepository,
 * which translates tag and custom-format names to their numeric ids during
 * normalization.
 */
class MediaFilterRuleResolver
{
    public function __construct(
        private readonly MediaManagerLookupRepository $mediaManagerLookupRepository,
        private readonly LoggerInterface $logger,
        private readonly ExtensionGroups $extensionGroups,
        private readonly SourceGroupVisibility $sourceGroupVisibility,
        private readonly ?TitleTagRepository $titleTagRepository = null,
        private readonly ?DateFormatterFactory $dateFormatterFactory = null,
        private readonly ?LibraryRegistry $libraryRegistry = null,
    ) {}

    /**
     * The builder's words on this install, read anew each time because a library can be added
     * while the worker runs. Without a library registry, as on the preset website, a rule takes
     * the words that cover music as well.
     */
    private function vocabulary(): LibraryVocabulary
    {
        return $this->libraryRegistry === null ? new LibraryVocabulary(true) : LibraryVocabulary::of($this->libraryRegistry);
    }

    /**
     * The most merged AND-groups a filter may have. A filter past it is refused. Only reachable
     * when BOTH the preset and the temporary filter use OR connectors (the product of their group
     * counts); a chip link is 1x1. A v1 search refuses a body past it too.
     */
    public const int MAX_MERGED_GROUPS = 64;

    /**
     * Extracts filter rules from the resolved preset in the context array, AND-merged with
     * any ad-hoc rules from `?temp_filters=`, together with the validation failures owned by
     * this request. Keeping them in the return value makes the resolver safe when shared by a
     * long-lived worker. A caller refuses a filter with errors. `missing` names the services
     * without a connection its rules read, `missing_details` says of each provider's Details group
     * its rules read that no connection keeps Detailed details, and `unreadable` holds
     * {@see FilterRuleText::clause()} for each rule that cannot be read. All three are for the
     * reader alone, because such a rule matches nothing. `unusable_managers` names the media
     * managers that cannot be used while another one can, whose files match no condition on a
     * media manager column, because each AND-group that reads one carries {@see MediaManagerGate}.
     *
     * `$run` is the run whose results are shown, which the rules on a recorded value belong to.
     *
     * Merging into the single returned list, rather than handing the temporary rules to
     * each consumer, is what makes the temporary filter work everywhere. The WHERE
     * compiler, the join planner, the folder and tree structure queries and the
     * folder-count cache fingerprint all read this one list.
     *
     * @param array<string, mixed> $context
     * @param array<int, array<string, mixed>> $libraries
     * @return array{rules: array<int, array<string, mixed>>, errors: list<string>, missing: list<string>, missing_details: list<string>, unreadable: list<string>, unusable_managers: list<string>}
     */
    public function resolveFilterRulesWithErrorsFromContext(array $context, array $libraries = [], ?TaskResultColumnSql $run = null): array
    {
        /** @var list<string> $errors */
        $errors = [];
        /** @var list<string> $missing */
        $missing = [];
        $rawTempErrors = $context['temp_filter_errors'] ?? [];
        if (is_array($rawTempErrors)) {
            foreach ($rawTempErrors as $error) {
                if (is_string($error) && $error !== '') {
                    $errors[] = $error;
                }
            }
        }
        /** @var list<string> $unusable */
        $unusable = [];
        $presetGroups = $this->presetRuleGroups($context, $errors, $missing, $unusable);
        $rawTempRules = $context['temp_filter_rules'] ?? [];
        $tempGroups = $this->partitionAndCleanGroups(is_array($rawTempRules) ? $rawTempRules : [], $errors, $missing, unusable: $unusable);

        $mergedGroups = $this->distributeAnd($presetGroups, $tempGroups, $errors);
        $rules = $mergedGroups === [] ? [] : $this->normalizeLookupRuleValues($this->flattenGroups($mergedGroups), $libraries, $run);

        return [
            'rules' => $rules,
            'errors' => array_values(array_unique($errors)),
            ...self::missingFrom($missing),
            'unreadable' => self::unreadableClauses($rules, $this->vocabulary()),
            'unusable_managers' => array_values(array_unique($unusable)),
        ];
    }

    /**
     * Normalizes one independently-owned rule set (for example an automatic
     * title-tag rule) without introducing a live preset dependency.
     *
     * @param array<int|string, mixed> $rules
     * @param array<int, array<string, mixed>> $libraries
     * @return array<int, array<string, mixed>>
     */
    public function resolveStandaloneRules(array $rules, array $libraries = []): array
    {
        $errors = [];
        $missing = [];
        $groups = $this->partitionAndCleanGroups($rules, $errors, $missing);
        if ($groups === []) {
            return [];
        }

        return $this->normalizeLookupRuleValues($this->flattenGroups($groups), $libraries);
    }

    /**
     * A preset's enabled rules as AND-groups, each as {@see FilterRuleReader} reads it, with what
     * the reader is told of the rules that match nothing. A v1 search checks the others itself,
     * so a broken comparison and a value as it was written stay.
     *
     * @param array<int|string, mixed> $rawRules
     * @param array<int, array<string, mixed>> $libraries
     * @return array{groups: list<list<array<string, mixed>>>, missing: list<string>, missing_details: list<string>, unreadable: list<string>}
     */
    public function readGroups(array $rawRules, array $libraries): array
    {
        $errors = [];
        $missing = [];
        $groups = [];
        $read = [];
        foreach (self::splitOnConnectors($rawRules) as $group) {
            $cleaned = $this->partitionAndCleanGroups($group, $errors, $missing, keepComparisons: true);
            $rules = array_merge(...array_values($cleaned));
            if ($rules !== []) {
                $rules = $this->readRules($rules, FilterValueChoices::libraryIds($libraries));
                $groups[] = $rules;
                $read = [...$read, ...$rules];
            }
        }

        return ['groups' => $groups, ...self::missingFrom($missing), 'unreadable' => self::unreadableClauses($read, $this->vocabulary())];
    }

    /**
     * The sources whose rules match nothing, as the reader is told of them: the name of each
     * connection that is missing, and of each Details group the sentence that no connection keeps
     * Detailed details, because adding a connection does not bring that group. The page names
     * the sources of a style that marks nothing the same way.
     *
     * @param list<string> $sources the group keys of the rules on an unavailable source
     * @return array{missing: list<string>, missing_details: list<string>}
     */
    public static function missingFrom(array $sources): array
    {
        $missing = [];
        $details = [];
        foreach ($sources as $source) {
            if (MetadataProviderColumnGroups::isDetails($source)) {
                $details[] = MediaServerGroupVisibility::missingGroupSentence($source) ?? $source;
            } else {
                $missing[] = MediaServerGroupVisibility::requiredConnectionLabel($source) ?? $source;
            }
        }

        return ['missing' => array_values(array_unique($missing)), 'missing_details' => array_values(array_unique($details))];
    }

    /**
     * The enabled rules of `$rawRules` as the AND-groups their author laid out, unvalidated, as
     * the v1 filter preset shows them. A date names the zone it is read in, as a filter's does.
     *
     * @param array<int|string, mixed> $rawRules
     * @return list<list<array<string, mixed>>>
     */
    public function authoredGroups(array $rawRules): array
    {
        $groups = [];
        foreach (self::splitOnConnectors($rawRules) as $group) {
            $enabled = [];
            foreach ($group as $rule) {
                $rule = self::stringKeyed($rule);
                if ($rule === null || (isset($rule['enabled']) && !$rule['enabled'])) {
                    continue;
                }
                $enabled[] = $this->withDatesInZone($rule);
            }
            if ($enabled !== []) {
                $groups[] = $enabled;
            }
        }

        return $groups;
    }

    /**
     * The active preset's rules as cleaned AND-groups. "Show All" and an unknown id both
     * mean no preset constraint, which is an empty group list.
     *
     * @param array<string, mixed> $context
     * @param list<string> $errors
     * @param list<string> $missing
     * @param list<string> $unusable
     * @return list<list<array<string, mixed>>>
     */
    private function presetRuleGroups(array $context, array &$errors, array &$missing, array &$unusable): array
    {
        $rawFilterPresets = $context['filter_presets'] ?? [];
        $filterPresets = is_array($rawFilterPresets) ? $rawFilterPresets : [];
        $rawResolvedFilterPresetId = $context['resolved_filter_preset_id'] ?? null;
        $resolvedFilterPresetId = is_string($rawResolvedFilterPresetId)
            ? $rawResolvedFilterPresetId
            : MediaTableMetadata::DEFAULT_FILTER_PRESET_ID;

        if ($resolvedFilterPresetId === MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID) {
            return [];
        }

        foreach ($filterPresets as $fp) {
            if (!$fp instanceof UiPreset) {
                continue;
            }
            if ((string) $fp->id === $resolvedFilterPresetId) {
                return $this->partitionAndCleanGroups($fp->filterRules(), $errors, $missing, unusable: $unusable);
            }
        }

        return [];
    }

    /**
     * AND the temporary rules into the preset's rules.
     *
     * The rule list is a flat sequence of AND-groups OR-ed together, which cannot express
     * `(A or B) AND T` directly, so it is distributed into the equivalent
     * `(A and T) or (B and T)`, the cartesian product of the two group lists. With no OR on
     * either side, which is the common case and every chip link, this is a plain append and
     * the compiled SQL matches a preset that carried both rules.
     *
     * The same-track consequence is intended. Same rules on one multi-track source inside
     * one AND-group share a single EXISTS, so a preset Same `audio.language=en` merged with
     * a temporary Same `audio.format=AAC` requires one track that is both, which is what the
     * builder produces when a user authors the two rules in one preset. A temporary rule on
     * any track checks every track by itself.
     *
     * @param list<list<array<string, mixed>>> $presetGroups
     * @param list<list<array<string, mixed>>> $tempGroups
     * @param list<string> $errors
     * @return list<list<array<string, mixed>>>
     */
    private function distributeAnd(array $presetGroups, array $tempGroups, array &$errors): array
    {
        if ($tempGroups === []) {
            return $presetGroups;
        }
        if ($presetGroups === []) {
            return $tempGroups;
        }

        $groupCount = count($presetGroups) * count($tempGroups);
        if ($groupCount > self::MAX_MERGED_GROUPS) {
            $errors[] = sprintf(
                'The filter preset\'s %s OR groups with the temporary filter\'s %s make %s together, and a filter holds at most %d.',
                CountFormatter::format(count($presetGroups)),
                CountFormatter::format(count($tempGroups)),
                CountFormatter::format($groupCount),
                self::MAX_MERGED_GROUPS,
            );
            return $presetGroups;
        }

        $merged = [];
        foreach ($presetGroups as $presetGroup) {
            foreach ($tempGroups as $tempGroup) {
                $merged[] = array_merge($presetGroup, $tempGroup);
            }
        }

        return $merged;
    }

    /**
     * Reduce raw rules to the enabled ones, partitioned into the AND-groups the author laid out.
     *
     * Rules are partitioned on the `connector` field using all rules first, so a disabled
     * or blank rule carrying the "or" boundary still splits the groups. Disabled and
     * blank rules are then dropped within each group, and empty groups removed.
     * Dropping the rule that held the "or" first merges two groups: "A and B or C" with B
     * disabled has to remain "A or C" rather than "A and C".
     *
     * A rule on a service without a connection stays, and matches nothing whatever its operator,
     * and so does what is no rule. Dropped, it would widen its AND-group, and a group of its own
     * to every file.
     *
     * A group that reads a media manager column while one media manager cannot be used gets
     * {@see MediaManagerGate}, so the files of that manager match none of its conditions, and
     * `$unusable` takes the manager's name. A caller that keeps comparisons checks the rules as
     * they were written, so its groups get none.
     *
     * @param array<int|string, mixed> $rawRules
     * @param list<string> $errors
     * @param list<string> $missing
     * @param bool $keepComparisons Whether a comparison stays as it is, for a caller that checks it.
     * @param list<string> $unusable
     * @return list<list<array<string, mixed>>>
     */
    private function partitionAndCleanGroups(array $rawRules, array &$errors, array &$missing, bool $keepComparisons = false, array &$unusable = []): array
    {
        /** @var list<list<array<string, mixed>>> $validGroups */
        $validGroups = [];
        foreach (self::splitOnConnectors($rawRules) as $group) {
            $valid = [];
            foreach ($group as $rule) {
                $rule = self::stringKeyed($rule);
                if ($rule === null) {
                    $valid[] = FilterRuleReader::matchingNothing([], 'it is not a list of fields');
                    continue;
                }
                if (isset($rule['enabled']) && !$rule['enabled']) {
                    continue;
                }
                if (FieldComparisonRuleValidator::claimsComparison($rule)) {
                    if ($keepComparisons) {
                        $valid[] = $rule;
                        continue;
                    }
                    $error = FieldComparisonRuleValidator::error($rule);
                    if ($error !== null) {
                        $this->logger->notice('Invalid active field comparison: ' . $error, LogCategory::forClass(self::class));
                        $errors[] = 'Invalid field comparison: ' . $error;
                        $valid[] = FilterRuleReader::matchingNothing($rule, 'the comparison is not valid');
                        continue;
                    }
                    /** @var array{source: string, field: string} $right */
                    $right = $rule['compare_to'];
                    $unavailable = [];
                    foreach ([Cast::toString($rule['source']), $right['source']] as $source) {
                        if (!$this->sourceGroupVisibility->isGroupVisible($source)) {
                            $unavailable[] = $source;
                        }
                    }
                    if ($unavailable !== []) {
                        $this->logger->warning(
                            'Field comparison source is unavailable: ' . implode(', ', array_unique($unavailable)) . '.',
                            LogCategory::forClass(self::class),
                        );
                        $connections = array_values(array_unique(array_map(
                            static fn(string $source): string => MediaServerGroupVisibility::requiredConnectionLabel($source) ?? $source,
                            $unavailable,
                        )));
                        $errors[] = 'A field comparison needs '
                            . (count($connections) === 1 ? 'a connection that is' : 'connections that are') . ' not set up: '
                            . ListWords::joined($connections) . '.';
                    }
                    // Keep the predicate explicit, so a rule on an unavailable source is never
                    // no filter.
                    $valid[] = $unavailable === [] ? $rule : FilterRuleReader::matchingNothing($rule);
                    continue;
                }
                if (FilterRuleReader::isBlank($rule)) {
                    continue;
                }
                $source = Cast::toString($rule['source'] ?? '');
                if (!$this->sourceGroupVisibility->isGroupVisible($source)) {
                    $missing[] = $source;
                    $valid[] = FilterRuleReader::matchingNothing($rule);
                    continue;
                }
                $valid[] = $this->withDatesInZone($rule);
            }
            $gate = $keepComparisons ? null : $this->managerGate($valid, $unusable);
            if ($gate !== null) {
                $valid[] = $gate;
            }
            if ($valid !== []) {
                $validGroups[] = $valid;
            }
        }

        return $validGroups;
    }

    /**
     * The rule that each file's own media manager can be used, for an AND-group whose conditions
     * read a media manager column while one manager cannot be used, or null. One rule serves the
     * whole group, because each condition AND-ed with the rule, all AND-ed together, is all of
     * them AND-ed with it once. `$unusable` takes the names of the managers it leaves out.
     *
     * @param list<array<string, mixed>> $rules
     * @param list<string> $unusable
     * @return array<string, mixed>|null
     */
    private function managerGate(array $rules, array &$unusable): ?array
    {
        $connections = [];
        foreach ($rules as $rule) {
            if (FilterRuleReader::matchesNothing($rule)) {
                continue;
            }
            $right = is_array($rule['compare_to'] ?? null) ? $rule['compare_to'] : [];
            foreach ([Cast::toString($rule['source'] ?? ''), Cast::toString($right['source'] ?? '')] as $source) {
                $connections += $source === '' ? [] : $this->sourceGroupVisibility->unusableConnections($source);
            }
        }
        if ($connections === []) {
            return null;
        }
        $unusable = [...$unusable, ...array_values($connections)];

        return MediaManagerGate::rule(array_map(strval(...), array_keys($connections)));
    }

    /**
     * The rules as {@see FilterRuleReader} reads them, the one place a filter's rules are judged.
     *
     * @param list<array<string, mixed>> $rules
     * @param array<string, int> $libraryIds
     * @return list<array<string, mixed>>
     */
    private function readRules(array $rules, array $libraryIds, ?TaskResultColumnSql $run = null): array
    {
        $choices = FilterValueChoices::ofGroups($this->extensionGroups, $libraryIds);
        $read = [];
        $found = [];
        foreach ($rules as $rule) {
            $read[] = $one = FilterRuleReader::read($rule, $run, $choices);
            if (!FilterRuleReader::matchesNothing($rule)) {
                $found[] = $one;
            }
        }
        foreach (self::unreadableClauses($found, $this->vocabulary()) as $clause) {
            $this->logger->notice('Filter ' . $clause, LogCategory::forClass(self::class));
        }

        return $read;
    }

    /**
     * What the reader is told of each rule that cannot be read. A service without a connection is
     * told apart, and is not among them.
     *
     * @param array<int, array<string, mixed>> $rules
     * @return list<string>
     */
    private static function unreadableClauses(array $rules, LibraryVocabulary $vocabulary): array
    {
        $clauses = [];
        foreach ($rules as $rule) {
            $reason = $rule[FilterRuleReader::REASON] ?? '';
            if (is_string($reason) && $reason !== '') {
                $clauses[] = FilterRuleText::clause($rule, $reason, $vocabulary);
            }
        }

        return array_values(array_unique($clauses));
    }

    /**
     * The rule with each value of a date field naming the app's time zone, so a date with no time
     * is that zone's day, and each year a year field counts back from this one naming it too, so
     * this year is that zone's year. A relative value keeps its text, so the rule stays the same
     * from one request to the next.
     *
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function withDatesInZone(array $rule): array
    {
        $meta = FilterValueConditions::resolveFilterFieldMeta(Cast::toString($rule['source'] ?? ''), Cast::toString($rule['field'] ?? ''));
        $isYear = ($meta['year'] ?? false) === true;
        if ((($meta['type'] ?? null) !== 'unix_timestamp' && !$isYear) || !is_array($rule['values'] ?? null)) {
            return $rule;
        }
        $zone = $this->dateFormatterFactory?->create()->timezone() ?? new \DateTimeZone(date_default_timezone_get());
        $rule['values'] = array_map(
            static fn(mixed $value): string => !$isYear
                ? FilterValueParser::dateInZone(Cast::toString($value), $zone)
                : (FilterValueParser::relativeYear(Cast::toString($value)) !== null && !str_ends_with(trim(Cast::toString($value)), ']') ? trim(Cast::toString($value)) . '[' . $zone->getName() . ']' : Cast::toString($value)),
            $rule['values'],
        );

        return $rule;
    }

    /**
     * Splits raw rules into the runs their `connector` fields mark, every rule included. A
     * rule whose connector is "or" ends its run, whether or not it is enabled or well formed.
     *
     * @param array<int|string, mixed> $rawRules
     * @return list<list<mixed>>
     */
    private static function splitOnConnectors(array $rawRules): array
    {
        $groups = [];
        $current = [];
        foreach ($rawRules as $rule) {
            $current[] = $rule;
            if (is_array($rule) && strtolower(Cast::toString($rule['connector'] ?? 'and')) === 'or') {
                $groups[] = $current;
                $current = [];
            }
        }
        if ($current !== []) {
            $groups[] = $current;
        }

        return $groups;
    }

    /**
     * A rule's string-keyed members, or null for a rule that is not an array.
     *
     * @return array<string, mixed>|null
     */
    private static function stringKeyed(mixed $rule): ?array
    {
        if (!is_array($rule)) {
            return null;
        }
        $typed = [];
        foreach ($rule as $key => $value) {
            if (is_string($key)) {
                $typed[$key] = $value;
            }
        }

        return $typed;
    }

    /**
     * Flatten AND-groups back into the wire format, rewriting connectors so each group ends
     * with "or" (except the final one) and every other rule is "and". This is the inverse of
     * partitionAndCleanGroups() and the only place group boundaries are re-encoded.
     *
     * @param list<list<array<string, mixed>>> $groups
     * @return array<int, array<string, mixed>>
     */
    private function flattenGroups(array $groups): array
    {
        $flattened = [];
        $lastGroupIndex = count($groups) - 1;
        foreach ($groups as $groupIndex => $group) {
            $lastRuleIndex = count($group) - 1;
            foreach ($group as $ruleIndex => $rule) {
                $isBoundary = $ruleIndex === $lastRuleIndex && $groupIndex < $lastGroupIndex;
                $rule['connector'] = $isBoundary ? 'or' : 'and';
                $flattened[] = $rule;
            }
        }

        return $flattened;
    }

    /**
     * Normalize the lookup-valued fields on each rule so the query builder can
     * compile them:
     *
     *  - `file.library_id` (id_map): local library ids are unique, so names are
     *    rewritten in-place to their id. {@see LibraryRuleReferences::id()} tells an id
     *    from a name.
     *  - `mediamanager_title.tags` (name_map). Remote ids
     *    collide across radarr and sonarr, so the rule value stays the human name and a
     *    structured `resolved_lookup` payload is attached instead, holding per-type id
     *    sets plus the connection ids of each of those types. The query builder
     *    pairs each id set with its type's connection ids. Names that resolve to
     *    nothing are recorded as `unresolved` and logged; the builder compiles an
     *    all-unresolved positive rule to match-nothing rather than dropping it.
     *  - An extension field, `file.file_extension` or `general.file_extension`: an
     *    `@group` token is expanded to the group's extensions.
     *
     * All other fields are left untouched.
     *
     * Each rule is first read by {@see readRules()}, and one that matches nothing is left as it is.
     *
     * @param array<int, array<string, mixed>> $rules
     * @param array<int, array<string, mixed>> $libraries
     * @return array<int, array<string, mixed>>
     */
    private function normalizeLookupRuleValues(array $rules, array $libraries, ?TaskResultColumnSql $run = null): array
    {
        $libraryNameToId = FilterValueChoices::libraryIds($libraries);
        $rules = $this->readRules(array_values($rules), $libraryNameToId, $run);

        [$tagNameIndex, $connectionIdsByType] = $this->loadNameIndexes();
        $titleTagKeyMap = $this->loadTitleTagKeyMap();

        foreach ($rules as &$rule) {
            if (FilterRuleReader::matchesNothing($rule)) {
                continue;
            }
            $source = Cast::toString($rule['source'] ?? '');
            $field = Cast::toString($rule['field'] ?? '');

            if ($source === 'file' && $field === 'library_id') {
                $rule['values'] = $this->normalizeLibraryValues($rule, $libraryNameToId);
                continue;
            }

            if (MediaTableMetadata::isExtensionFilterField($source, $field)) {
                $rule['values'] = $this->expandExtensionGroupValues((array) ($rule['values'] ?? []));
                continue;
            }

            if ($source === 'mediamanager_title' && $field === 'tags') {
                $this->attachResolvedLookup($rule, $tagNameIndex, $connectionIdsByType, 'mediamanager_title.tags');
                continue;
            }

            if ($source === 'title' && $field === 'title_tags') {
                $this->attachResolvedTitleTags($rule, $titleTagKeyMap);
                continue;
            }
        }
        unset($rule);

        return $rules;
    }

    /**
     * The install's extension groups, each with its own changes merged in, which an `@group`
     * value expands through.
     *
     * @return array<string, list<string>>
     */
    public function extensionGroups(): array
    {
        return $this->extensionGroups->getMergedGroups();
    }

    /**
     * Expand `@group` tokens in a rule on any extension field, which
     * {@see MediaTableMetadata::isExtensionFilterField()} names. The stored token stays on
     * the preset, and this runs at query time so a group edit is visible on the next
     * fetch. An unknown group resolves to nothing and is logged, because the table must not
     * 500 on a stale preset.
     *
     * @param array<mixed> $values
     * @return list<string>
     */
    private function expandExtensionGroupValues(array $values): array
    {
        $tokens = [];
        $hasGroup = false;
        foreach ($values as $value) {
            $token = trim(Cast::toString($value));
            if ($token === '') {
                continue;
            }
            $tokens[] = $token;
            if (str_starts_with(ltrim(strtolower($token), '.'), '@')) {
                $hasGroup = true;
            }
        }

        if (!$hasGroup) {
            return $tokens;
        }

        $unknown = [];
        $expanded = ExtensionListParser::parse(
            implode(',', $tokens),
            $this->extensionGroups->getMergedGroups(),
            $unknown,
        );
        if ($unknown !== []) {
            $this->logger->notice(
                'Unknown ' . CountFormatter::noun(count($unknown), 'extension group', 'extension groups') . ' in an extension filter: @'
                . implode(', @', $unknown),
                LogCategory::forClass(self::class),
            );
        }

        return $expanded;
    }

    /** @return array<string, int> */
    private function loadTitleTagKeyMap(): array
    {
        if ($this->titleTagRepository === null) {
            return [];
        }

        $result = $this->titleTagRepository->loadKeyToIdMap();
        return $result->isSuccess() ? $result->getValue() : [];
    }

    /**
     * Saved filters retain stable tag_key values; SQL receives only resolved
     * integer ids. Unknown keys remain explicit so positive operators can
     * compile to match-nothing instead of widening the query.
     *
     * @param array<string, mixed> $rule
     * @param array<string, int> $keyToId
     */
    private function attachResolvedTitleTags(array &$rule, array $keyToId): void
    {
        $keys = [];
        $ids = [];
        $unresolved = [];
        foreach ((array) ($rule['values'] ?? []) as $value) {
            $key = trim(Cast::toString($value));
            if ($key === '' || in_array($key, $keys, true)) {
                continue;
            }
            $keys[] = $key;
            $id = $keyToId[$key] ?? null;
            if ($id === null) {
                $unresolved[] = $key;
            } else {
                $ids[] = $id;
            }
        }

        if ($unresolved !== []) {
            $this->logger->notice(sprintf(
                'title.title_tags filter has unknown %s: %s.',
                CountFormatter::noun(count($unresolved), 'key', 'keys'),
                implode(', ', $unresolved),
            ), LogCategory::forClass(self::class));
        }

        $rule['values'] = $keys;
        $rule['resolved_lookup'] = [
            'tag_ids' => array_values(array_unique($ids)),
            'unresolved' => $unresolved,
        ];
    }

    /**
     * Loads the per-type tag name index and the inverted connection-id-by-type map used
     * to scope id matching to the right instance.
     *
     * The index keys are lowercased names. PHP normalizes an all-digits key to an int,
     * hence `int|string`, because a tag may be named "29".
     *
     * @return array{
     *     0: array<int|string, array<string, list<int>>>,
     *     1: array<string, list<int>>
     * } [tagNameIndex, connectionIdsByType]
     */
    private function loadNameIndexes(): array
    {
        $tagResult = $this->mediaManagerLookupRepository->loadTagMapsByType();
        $tagMapsByType = $tagResult->isSuccess() ? $tagResult->getValue() : [];

        $connResult = $this->mediaManagerLookupRepository->loadConnectionTypeMap();
        $connectionTypeMap = $connResult->isSuccess() ? $connResult->getValue() : [];

        $connectionIdsByType = [];
        foreach ($connectionTypeMap as $connectionId => $type) {
            $connectionIdsByType[$type][] = $connectionId;
        }

        return [
            $this->buildNameToTypedIdIndex($tagMapsByType),
            $connectionIdsByType,
        ];
    }

    /**
     * Inverts the per-type maps of id to name into a map of lowercased name to type to
     * list of ids. A name shared across instance types resolves to every type's id, so
     * filtering by it matches both.
     *
     * @param array<string, array<int, string>> $mapsByType
     * @return array<string, array<string, list<int>>>
     */
    private function buildNameToTypedIdIndex(array $mapsByType): array
    {
        $index = [];
        foreach ($mapsByType as $type => $map) {
            foreach ($map as $id => $name) {
                $key = strtolower(trim(Cast::toString($name)));
                if ($key === '') {
                    continue;
                }
                $index[$key][$type][] = Cast::toInt($id);
            }
        }
        return $index;
    }

    /**
     * @param array<string, mixed> $rule
     * @param array<string, int> $libraryNameToId
     * @return list<string>
     */
    private function normalizeLibraryValues(array $rule, array $libraryNameToId): array
    {
        $values = array_values(array_map(fn(mixed $v): string => Cast::toString($v), (array) ($rule['values'] ?? [])));

        $normalizedValues = [];
        foreach ($values as $value) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                continue;
            }
            $id = LibraryRuleReferences::holdsNames($rule) ? null : LibraryRuleReferences::id($trimmed);
            if ($id !== null) {
                $normalizedValues[] = (string) $id;
                continue;
            }
            $lookup = $libraryNameToId[strtolower($trimmed)] ?? null;
            $normalizedValues[] = $lookup !== null ? Cast::toString($lookup) : $trimmed;
        }

        return array_values(array_unique($normalizedValues));
    }

    /**
     * Resolves a name_map rule's names to per-type id sets and attaches a
     * `resolved_lookup` payload. The rule's `values` stay the trimmed, deduped names, which
     * are the authoring and display currency.
     *
     * @param array<string, mixed> $rule
     * @param array<int|string, array<string, list<int>>> $nameIndex lowercased name, or raw-id fallback, to type to ids
     * @param array<string, list<int>> $connectionIdsByType
     */
    private function attachResolvedLookup(array &$rule, array $nameIndex, array $connectionIdsByType, string $fieldLabel): void
    {
        $values = array_values(array_map(fn(mixed $v): string => Cast::toString($v), (array) ($rule['values'] ?? [])));

        $names = [];
        $idsByType = [];
        $unresolved = [];
        foreach ($values as $value) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                continue;
            }
            if (in_array($trimmed, $names, true)) {
                continue;
            }
            $names[] = $trimmed;

            $matches = $nameIndex[strtolower($trimmed)] ?? null;
            if ($matches === null) {
                $unresolved[] = $trimmed;
                continue;
            }
            foreach ($matches as $type => $ids) {
                foreach ($ids as $id) {
                    $idsByType[$type][] = $id;
                }
            }
        }

        // Only keep connection ids for types that actually have resolved ids.
        $connectionIdsForTypes = [];
        foreach ($idsByType as $type => $ids) {
            $idsByType[$type] = array_values(array_unique($ids));
            $connectionIdsForTypes[$type] = $connectionIdsByType[$type] ?? [];
        }

        if ($unresolved !== []) {
            $this->logger->notice(self::unresolvedLine($fieldLabel, $unresolved), LogCategory::forClass(self::class));
        }

        $rule['values'] = $names;
        $rule['resolved_lookup'] = [
            'ids_by_type'            => $idsByType,
            'connection_ids_by_type' => $connectionIdsForTypes,
            'unresolved'             => $unresolved,
        ];
    }

    /**
     * The notice of the names a filter holds that resolve to nothing, which match no rows.
     *
     * @param list<string> $unresolved
     */
    private static function unresolvedLine(string $field, array $unresolved): string
    {
        return sprintf(
            '%s filter has unresolved %s: %s — %s match no rows.',
            LogText::name($field),
            CountFormatter::noun(count($unresolved), 'name', 'names'),
            implode(', ', $unresolved),
            CountFormatter::noun(count($unresolved), 'it will', 'these will'),
        );
    }
}
