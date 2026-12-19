<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Search;

use App\Core\Utils\NameMark;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Api\CallerPathTranslator;
use App\Web\Api\V1\Http\BodyFields;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\FieldError;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\V1Caller;
use App\Web\Query\FilterRuleReader;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaServerGroupVisibility;

/**
 * Reads the body of `POST /titles/search` and `POST /files/search` into the rules the media
 * table compiles.
 *
 * `filterPreset` names a saved filter preset and `anyOf` names conditions. Both together AND
 * the conditions into the preset, as the media page's temporary filter does. A preset's rule on a
 * service without a connection, or one that cannot be read, matches nothing as it does on the
 * media page, and the search warns of it. The preset's other rules pass the same checks as the
 * body's.
 */
final class SearchRules
{
    /** The body fields a search takes. */
    public const array FIELDS = ['anyOf', 'filterPreset'];

    /** The member of a search cursor that names the search it was issued for. */
    public const string CURSOR_KEY = 'search';

    public function __construct(
        private readonly SearchConditions $conditions,
        private readonly UiPresetRepository $presets,
        private readonly MediaFilterRuleResolver $resolver,
        private readonly LibraryRepository $libraries,
        private readonly CallerPathTranslator $paths,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The search a body names, or the problem that says why it cannot run.
     *
     * @param array<string, mixed> $body
     */
    public function match(array $body, V1Caller $caller): SearchMatch|Problem
    {
        $fields = new BodyFields($body);
        $presetUid = $fields->string('filterPreset');
        $problem = $fields->problem();
        if ($problem !== null) {
            return $problem;
        }
        if (!array_key_exists('anyOf', $body) && $presetUid === null) {
            return Problem::invalidField('/anyOf', 'required', 'A search names conditions in anyOf, a preset in filterPreset, or both.');
        }
        $libraries = $this->libraries->listLibraries()->log($this->resultHandler, __METHOD__);
        if ($libraries->isFailure()) {
            return new Problem(ErrorCode::InternalError, 'The libraries could not be read. The log names the request ID.');
        }
        /** @var array<int, array<string, mixed>> $libraryRows */
        $libraryRows = $libraries->getValue();
        $withFolders = $this->libraries->listLibrariesWithPaths()->log($this->resultHandler, __METHOD__);
        if ($withFolders->isFailure()) {
            return new Problem(ErrorCode::InternalError, 'The folders of the libraries could not be read. The log names the request ID.');
        }
        /** @var array<int, array<string, mixed>> $librariesWithPaths */
        $librariesWithPaths = $withFolders->getValue();
        $libraryKeys = LibraryKeys::of($libraryRows, $librariesWithPaths);

        $groups = [];
        if (array_key_exists('anyOf', $body)) {
            $errors = [];
            $toServer = fn(string $path): string => $this->paths->toServer([$path], $caller->token)[0];
            $groups = $this->conditions->read($body['anyOf'], '/anyOf', $toServer, false, $errors, $libraryKeys);
            if ($errors !== []) {
                return new Problem(ErrorCode::ValidationFailed, $errors[0]->message, $errors);
            }
            $unreadable = $this->unreadableCondition($groups, $libraryRows);
            if ($unreadable !== null) {
                return $unreadable;
            }
        }
        $presetGroups = [];
        $warnings = [];
        if ($presetUid !== null) {
            $presetGroups = $this->presetGroups($presetUid, $libraryRows, $libraryKeys, $warnings);
            if ($presetGroups instanceof Problem) {
                return $presetGroups;
            }
        }

        $merged = $this->merge($presetGroups, $groups);
        if ($merged instanceof Problem) {
            return $merged;
        }
        $rules = $merged === [] ? [] : $this->resolver->resolveStandaloneRules(self::flatten($merged), $libraryRows);
        if ($merged !== [] && $rules === []) {
            // Every rule passed the checks above, so none is dropped. No rule would match every file.
            return new Problem(ErrorCode::Conflict, 'The search\'s conditions no longer apply. Send it again.');
        }

        return new SearchMatch(
            $rules,
            substr(hash('sha256', (string) Json::encodeValue([$presetUid, $merged])), 0, 16),
            $warnings,
        );
    }

    /**
     * The problem for a cursor another search issued, or null for the first page and a cursor
     * this search issued.
     *
     * @param array<string, scalar|null>|null $after
     */
    public static function foreignCursor(?array $after, SearchMatch $match): ?Problem
    {
        if ($after === null || ($after[self::CURSOR_KEY] ?? null) === $match->fingerprint) {
            return null;
        }

        return Problem::invalidField('cursor', 'invalid', 'cursor was issued for another search. Send the same body with each page.');
    }

    /**
     * The problem with a body's first condition that passed the checks and still cannot be read,
     * such as an extension group that is gone, or null.
     *
     * @param list<list<array<string, mixed>>> $groups
     * @param array<int, array<string, mixed>> $libraryRows
     */
    private function unreadableCondition(array $groups, array $libraryRows): ?Problem
    {
        foreach ($this->resolver->readGroups(self::flatten($groups), $libraryRows)['groups'] as $index => $group) {
            foreach ($group as $position => $read) {
                $reason = Cast::toString($read[FilterRuleReader::REASON] ?? $read[FilterRuleReader::PARTLY_READ] ?? '');
                if ($reason !== '') {
                    return Problem::invalidField("/anyOf/{$index}/allOf/{$position}/values", 'invalid', 'The condition cannot be read, because ' . $reason . '.');
                }
            }
        }

        return null;
    }

    /**
     * A preset's rules as stored rule groups, checked as a body's conditions are. `$warnings` takes
     * a sentence for each service without a connection they read, and for each that cannot be read.
     *
     * Its paths are the server's and stay so, so the preset reads without translation.
     *
     * @param array<int, array<string, mixed>> $libraryRows
     * @param list<string> $warnings
     * @return list<list<array<string, mixed>>>|Problem
     */
    private function presetGroups(string $presetUid, array $libraryRows, LibraryKeys $libraryKeys, array &$warnings): array|Problem
    {
        $state = $this->presets->getFilterPresets()->log($this->resultHandler, __METHOD__);
        if ($state->isFailure()) {
            return new Problem(ErrorCode::InternalError, 'The filter presets could not be read. The log names the request ID.');
        }
        $preset = null;
        foreach (is_array($state->getValue()['presets'] ?? null) ? $state->getValue()['presets'] : [] as $candidate) {
            if ($candidate instanceof UiPreset && $candidate->uid === $presetUid) {
                $preset = $candidate;
            }
        }
        if ($preset === null) {
            return Problem::invalidField('/filterPreset', 'not_found', sprintf('No filter preset has the uid %s. GET /filter-presets lists them.', $presetUid));
        }
        $read = $this->resolver->readGroups($preset->filterRules(), $libraryRows);
        foreach ($read['missing'] as $service) {
            $warnings[] = MediaServerGroupVisibility::missingSentence($service) . ', so the preset\'s conditions on it match no file.';
        }
        foreach ($read['missing_details'] as $sentence) {
            $warnings[] = $sentence . NameMark::fromStars(', so the preset\'s conditions on its *Details* group match no file.');
        }
        foreach ($read['unreadable'] as $clause) {
            $warnings[] = 'The preset\'s ' . $clause;
        }

        $same = static fn(string $path): string => $path;
        $groups = [];
        foreach ($read['groups'] as $rules) {
            $matchingNothing = array_values(array_filter($rules, FilterRuleReader::matchesNothing(...)));
            $others = array_values(array_filter($rules, static fn(array $rule): bool => !FilterRuleReader::matchesNothing($rule)));
            $errors = [];
            $checked = $others === [] ? [[]] : $this->conditions->read(
                SearchConditions::present([$others], $same, $libraryKeys),
                '/filterPreset',
                $same,
                true,
                $errors,
                $libraryKeys,
            );
            if ($errors !== []) {
                $message = sprintf('Filter preset %s cannot run through the API. %s', $presetUid, $errors[0]->message);
                return new Problem(ErrorCode::ValidationFailed, $message, [new FieldError('/filterPreset', $errors[0]->code, $message)]);
            }
            $groups[] = [...$matchingNothing, ...$checked[0]];
        }

        return $groups;
    }

    /**
     * The body's groups ANDed into the preset's, as the media page merges a temporary filter.
     *
     * `(A or B) and (C or D)` becomes the four groups of each pair, so the count is the product.
     *
     * @param list<list<array<string, mixed>>> $presetGroups
     * @param list<list<array<string, mixed>>> $groups
     * @return list<list<array<string, mixed>>>|Problem
     */
    private function merge(array $presetGroups, array $groups): array|Problem
    {
        if ($presetGroups === [] || $groups === []) {
            return $presetGroups === [] ? $groups : $presetGroups;
        }
        if (count($presetGroups) * count($groups) > MediaFilterRuleResolver::MAX_MERGED_GROUPS) {
            return Problem::invalidField('/anyOf', 'too_many_groups', sprintf(
                'The preset\'s %d groups times these %d make more than %d.',
                count($presetGroups),
                count($groups),
                MediaFilterRuleResolver::MAX_MERGED_GROUPS,
            ));
        }
        $merged = [];
        foreach ($presetGroups as $presetGroup) {
            foreach ($groups as $group) {
                $merged[] = [...$presetGroup, ...$group];
            }
        }

        return $merged;
    }

    /**
     * Groups as the flat rule list a preset stores, where an "or" connector ends a group.
     *
     * @param list<list<array<string, mixed>>> $groups
     * @return list<array<string, mixed>>
     */
    private static function flatten(array $groups): array
    {
        $rules = [];
        $lastGroup = count($groups) - 1;
        foreach ($groups as $groupIndex => $group) {
            $lastRule = count($group) - 1;
            foreach ($group as $ruleIndex => $rule) {
                $rule['connector'] = $ruleIndex === $lastRule && $groupIndex < $lastGroup ? 'or' : 'and';
                $rules[] = $rule;
            }
        }

        return $rules;
    }
}
