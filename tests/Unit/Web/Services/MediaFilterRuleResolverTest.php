<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatterFactory;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\UiPreset;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\FilterRuleReader;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaServerGroupVisibility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProvidesDefaultExtensionGroups;
use Tests\Support\StubConnectionRegistry;

final class MediaFilterRuleResolverTest extends TestCase
{
    use ProvidesDefaultExtensionGroups;

    /** The `name_map` fields whose query matches the rule's names, with no resolved ids. */
    private const array MATCHED_BY_NAME = ['mediamanager_file.custom_formats'];

    /** @var MediaManagerLookupRepository&Stub */
    private MediaManagerLookupRepository $mediaManagerLookupRepository;

    private MediaFilterRuleResolver $resolver;

    /** Mixed library values retain later ones after a duplicate, a blank, and one that names no library. */
    public function testLibraryValuesPreserveAContiguousUniqueList(): void
    {
        $rules = $this->resolver->resolveStandaloneRules([[
            'source' => 'file', 'field' => 'library_id', 'operator' => 'eq',
            'values' => [' Movies ', '7', '', 'missing', 9],
        ]], [['id' => 7, 'name' => 'Movies'], ['name' => 'Ignored']]);
        self::assertSame(['7', '9'], $rules[0]['values']);
        self::assertSame('“missing” is not a library', $rules[0][FilterRuleReader::PARTLY_READ]);
    }

    /** Tag normalization trims both vocabulary and rule values before resolving later names. */
    public function testTagNamesContinuePastUnknownValues(): void
    {
        $resolver = $this->resolverWith(['radarr' => [4 => ' HDR ', 5 => 'remux']], [], [8 => 'radarr']);
        $rules = $resolver->resolveStandaloneRules([[
            'source' => 'mediamanager_title', 'field' => 'tags', 'operator' => 'eq',
            'values' => [' unknown ', 'HDR', 'HDR', '', ' remux '],
        ]]);
        self::assertSame(['unknown', 'HDR', 'remux'], $rules[0]['values']);
        self::assertSame([
            'ids_by_type' => ['radarr' => [4, 5]], 'connection_ids_by_type' => ['radarr' => [8]], 'unresolved' => ['unknown'],
        ], $rules[0]['resolved_lookup']);
    }

    /** The maximum cartesian product remains usable and uppercase OR connectors retain groups. */
    public function testExactlySixtyFourMergedGroupsRemainApplied(): void
    {
        $presetRules = $tempRules = [];
        foreach (range(1, 8) as $number) {
            $presetRules[] = ['source' => 'file', 'field' => 'file_size', 'operator' => 'eq', 'values' => [(string) $number], 'connector' => 'OR'];
            $tempRules[] = ['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['format' . $number], 'connector' => 'OR'];
        }
        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($this->contextWithTemp($this->preset(7, $presetRules), $tempRules))['rules'];
        self::assertCount(128, $rules);
        self::assertCount(64, self::groupSignature($rules));
        self::assertSame(['8'], $rules[126]['values']);
        self::assertSame(['format8'], $rules[127]['values']);
        self::assertSame('and', $rules[127]['connector']);
    }

    /** Rules that cannot be read match nothing, and the request's errors stay a unique list. */
    public function testInvalidRulesContinueAndRequestErrorsRemainUniqueLists(): void
    {
        $valid = ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']];
        $result = $this->resolver->resolveFilterRulesWithErrorsFromContext([
            'temp_filter_errors' => ['first', 'first', '', 23, 'second'],
            'temp_filter_rules' => [false, ['enabled' => false] + $valid, ['source' => 'file'], $valid],
        ]);
        self::assertSame(['first', 'second'], $result['errors']);
        self::assertSame([FilterConditionBuilder::MATCHES_NOTHING, FilterConditionBuilder::MATCHES_NOTHING, 'eq'], array_column($result['rules'], 'operator'));
        self::assertSame($valid + ['connector' => 'and'], $result['rules'][2]);
        self::assertSame([
            'condition matches no file, because it is not a list of fields.',
            'condition “file” matches no file, because it names no field.',
        ], $result['unreadable']);
        self::assertSame(['rules' => [], 'errors' => ['first', 'second'], 'missing' => [], 'missing_details' => [], 'unreadable' => [], 'unusable_managers' => []], $this->resolver->resolveFilterRulesWithErrorsFromContext([
            'temp_filter_errors' => ['first', 'first', '', 23, 'second'],
        ]));
    }


    protected function setUp(): void
    {
        parent::setUp();

        $this->mediaManagerLookupRepository = self::createStub(MediaManagerLookupRepository::class);
        // Default: empty lookup maps unless a test overrides them.
        $this->mediaManagerLookupRepository->method('loadTagMapsByType')
            ->willReturn(Result::successWithArray([], 'tags'));
        $this->mediaManagerLookupRepository->method('loadCustomFormatMapsByType')
            ->willReturn(Result::successWithArray([], 'cfs'));
        $this->mediaManagerLookupRepository->method('loadConnectionTypeMap')
            ->willReturn(Result::successWithArray([], 'connections'));

        $this->resolver = new MediaFilterRuleResolver($this->mediaManagerLookupRepository, self::createStub(LoggerInterface::class), $this->extensionGroups(), $this->visibility());
    }

    /**
     * Build a resolver whose lookup repo is stubbed with the given per-type maps
     * and connection-type map.
     *
     * @param array<string, array<int, string>> $tagMapsByType
     * @param array<string, array<int, string>> $cfMapsByType
     * @param array<int, string> $connectionTypeMap
     */
    private function resolverWith(array $tagMapsByType, array $cfMapsByType, array $connectionTypeMap): MediaFilterRuleResolver
    {
        $repo = self::createStub(MediaManagerLookupRepository::class);
        $repo->method('loadTagMapsByType')->willReturn(Result::successWithArray($tagMapsByType, 'tags'));
        $repo->method('loadCustomFormatMapsByType')->willReturn(Result::successWithArray($cfMapsByType, 'cfs'));
        $repo->method('loadConnectionTypeMap')->willReturn(Result::successWithArray($connectionTypeMap, 'connections'));

        return new MediaFilterRuleResolver($repo, self::createStub(LoggerInterface::class), $this->extensionGroups(), $this->visibility());
    }

    private function visibility(): MediaServerGroupVisibility
    {
        return new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers());
    }

    /**
     * @param array<string, mixed> $rule
     */
    private static function firstValue(array $rule): mixed
    {
        $values = $rule['values'];
        self::assertIsArray($values);

        return $values[0];
    }

    /**
     * Extract a rule's resolved_lookup payload, asserting its presence/shape via
     * runtime checks (so nested reads are array-typed, not mixed).
     *
     * @param array<string, mixed> $rule
     * @return array<array-key, mixed>
     */
    private static function lookupOf(array $rule): array
    {
        self::assertArrayHasKey('resolved_lookup', $rule);
        $lookup = $rule['resolved_lookup'];
        self::assertIsArray($lookup);

        return $lookup;
    }

    /**
     * Read one nested array offset (asserting it is an array first).
     *
     * @param array<array-key, mixed> $container
     * @return array<array-key, mixed>
     */
    private static function arrayAt(array $container, string $key): array
    {
        self::assertArrayHasKey($key, $container);
        $value = $container[$key];
        self::assertIsArray($value);

        return $value;
    }

    /**
     * @param array<int, mixed> $rules
     */
    private function preset(int $id, array $rules): UiPreset
    {
        return new UiPreset(
            id       : $id,
            type     : 'filter',
            name     : 'Preset ' . $id,
            isSystem : false,
            isHidden : false,
            config   : ['rules' => $rules, 'additional_files' => ''],
            createdAt: '',
            updatedAt: '',
        );
    }

    /**
     * Catalog-driven drift guard.
     *
     * The resolver dispatches on hardcoded source/field pairs; the catalog owns the real
     * names. When the multi-source metadata work renamed `title.mediamanager_tags` to
     * `mediamanager_title.tags` and `servarr.custom_formats` to `mediamanager_file.custom_formats`,
     * the resolver kept the old pairs, so no `resolved_lookup` was ever attached and every
     * tag/custom-format filter silently compiled to `1 = 0` (match nothing). The unit tests
     * of the day asserted the old names too, so they stayed green.
     *
     * This test derives its expectations from the catalog instead: EVERY `name_map` field
     * must come back carrying a `resolved_lookup`, apart from the fields the query matches by
     * name. A future rename that misses the resolver fails here rather than in production.
     */
    public function testEveryNameMapCatalogFieldGetsResolvedLookup(): void
    {
        // Both lookup pools carry the same name, so one rule value works for either field.
        $resolver = $this->resolverWith(
            ['sonarr' => [12 => 'ZZProbe']],
            ['sonarr' => [34 => 'ZZProbe']],
            [1 => 'sonarr'],
        );

        $nameMapFields = array_filter(
            MediaTableMetadata::filterFields(),
            static fn(array $meta): bool => ($meta['value_type'] ?? '') === 'name_map',
        );
        self::assertNotSame([], $nameMapFields, 'Catalog should define at least one name_map field.');

        foreach ($nameMapFields as $key => $meta) {
            $rules = $resolver->resolveFilterRulesWithErrorsFromContext([
                'filter_presets'            => [$this->preset(7, [
                    [
                        'source'   => $meta['source'],
                        'field'    => $meta['field'],
                        'operator' => 'eq',
                        'values'   => ['ZZProbe'],
                    ],
                ])],
                'resolved_filter_preset_id' => '7',
            ])['rules'];

            if (in_array($key, self::MATCHED_BY_NAME, true)) {
                self::assertArrayNotHasKey('resolved_lookup', $rules[0], sprintf('"%s" is matched by name, so it must carry no ids.', $key));
                continue;
            }
            self::assertArrayHasKey(
                'resolved_lookup',
                $rules[0],
                sprintf('name_map field "%s" got no resolved_lookup — it will compile to "1 = 0".', $key),
            );
            self::assertNotSame(
                [],
                self::arrayAt(self::lookupOf($rules[0]), 'ids_by_type'),
                sprintf('name_map field "%s" resolved to no ids despite a matching lookup name.', $key),
            );
        }
    }

    public function testShowAllPresetReturnsNoRules(): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']],
            ])],
            'resolved_filter_preset_id' => MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID,
        ];

        self::assertSame([], $this->resolver->resolveFilterRulesWithErrorsFromContext($context)['rules']);
    }

    public function testUnknownPresetIdReturnsNoRules(): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']],
            ])],
            'resolved_filter_preset_id' => '999',
        ];

        self::assertSame([], $this->resolver->resolveFilterRulesWithErrorsFromContext($context)['rules']);
    }

    public function testEmptyFilterPresetsListReturnsNoRules(): void
    {
        // No presets to match against. The loop never matches, defaults to [].
        $context = [
            'filter_presets'            => [],
            'resolved_filter_preset_id' => '7',
        ];

        self::assertSame([], $this->resolver->resolveFilterRulesWithErrorsFromContext($context)['rules']);
    }

    /** A disabled rule and a blank one are left out, and what is no rule matches nothing. */
    public function testMatchingPresetDropsDisabledAndBlankRulesAlone(): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                // valid, kept
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']],
                // disabled to dropped
                ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['100'], 'enabled' => false],
                // blank to dropped
                ['source' => '', 'field' => '', 'operator' => 'eq', 'values' => []],
                // missing 'operator' to matching nothing
                ['source' => 'file', 'field' => 'file_mtime', 'values' => ['2025']],
                // not an array to matching nothing
                'garbage',
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'];

        self::assertSame(['eq', FilterConditionBuilder::MATCHES_NOTHING, FilterConditionBuilder::MATCHES_NOTHING], array_column($rules, 'operator'));
        self::assertSame('file_extension', $rules[0]['field']);
    }

    public function testFileExtensionAtGroupExpandsAtQueryTimeAndKeepsLiterals(): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['@video', 'nfo']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'];

        self::assertCount(1, $rules);
        $values = $rules[0]['values'];
        self::assertIsArray($values);
        self::assertContains('mkv', $values);
        self::assertContains('vob', $values);
        self::assertContains('nfo', $values);
        self::assertNotContains('@video', $values);
    }

    /** MediaInfo's File Extension is an extension field too, so its `@group` expands the same way. */
    public function testGeneralFileExtensionAtGroupExpands(): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'general', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['@video']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'];

        self::assertCount(1, $rules);
        $values = $rules[0]['values'];
        self::assertIsArray($values);
        self::assertContains('mkv', $values);
        self::assertNotContains('@video', $values);
    }

    public function testUnknownExtensionGroupIsNotedAndMatchesNothing(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('notice')->with(self::stringContains('@nope'));
        $logger->expects(self::never())->method('warning');
        $resolver = new MediaFilterRuleResolver($this->mediaManagerLookupRepository, $logger, $this->extensionGroups(), $this->visibility());

        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['@nope']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'];

        self::assertSame([FilterConditionBuilder::MATCHES_NOTHING], array_column($rules, 'operator'));
        self::assertSame(['“@nope” is not an extension group'], array_column($rules, FilterRuleReader::REASON));
    }

    public function testEnabledTrueRuleIsKept(): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'enabled' => true],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'];

        self::assertCount(1, $rules);
    }

    public function testLibraryNameIsNormalizedToId(): void
    {
        $libraries = [
            ['id' => 3, 'name' => 'Movies'],
            ['id' => 8, 'name' => 'TV Shows'],
        ];
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Movies', 'tv shows']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context, $libraries)['rules'];

        // Case-insensitive name match to resolved to string ids.
        self::assertSame(['3', '8'], $rules[0]['values']);
    }

    public function testNumericLibraryValuePassesThroughAsIntString(): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['5', '05']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context, [])['rules'];

        // '5' and '05' both normalize to the int-string '5' and de-duplicate.
        self::assertSame(['5'], $rules[0]['values']);
    }

    /** A picked library is stored as its id, which is digits alone. Any other number is a name. */
    public function testALibraryNamedWithANumberIsFoundByItsName(): void
    {
        $libraries = [['id' => 1, 'name' => 'Movies'], ['id' => 7, 'name' => '1.5'], ['id' => 8, 'name' => '1e0'], ['id' => 9, 'name' => '1']];
        $read = fn(array $rule): array => $this->resolver->resolveFilterRulesWithErrorsFromContext([
            'filter_presets'            => [$this->preset(7, [$rule + ['source' => 'file', 'field' => 'library_id', 'operator' => 'eq']])],
            'resolved_filter_preset_id' => '7',
        ], $libraries)['rules'][0];

        self::assertSame(['7', '8'], $read(['values' => ['1.5', '1e0']])['values']);
        self::assertSame(['1'], $read(['values' => ['1']])['values'], 'A stored number is an id.');
        self::assertSame(['9'], $read(['values' => ['1'], 'by' => 'name'])['values'], 'A file that says its values are names holds no id.');
        $gone = $read(['values' => ['4'], 'by' => 'name']);
        self::assertNotSame('eq', $gone['operator'], 'A name that no library has matches nothing, and is not the id.');
    }

    public function testUnknownLibraryNameIsKeptVerbatim(): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Nonexistent']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context, [['id' => 3, 'name' => 'Movies']])['rules'];

        self::assertSame(['Nonexistent'], $rules[0]['values']);
    }

    public function testServarrTagNameResolvesToTypedIdsAndKeepsName(): void
    {
        $resolver = $this->resolverWith(
            ['sonarr' => [12 => 'HDR', 14 => 'Remux']],
            [],
            [1 => 'sonarr'],
        );

        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'mediamanager_title', 'field' => 'tags', 'operator' => 'eq', 'values' => ['hdr', 'Remux']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'];

        // The rule value stays the human name (case preserved from input).
        self::assertSame(['hdr', 'Remux'], $rules[0]['values']);
        // resolved_lookup carries the per-type ids + that type's connection ids.
        $lookup = self::lookupOf($rules[0]);
        self::assertSame([12, 14], self::arrayAt($lookup, 'ids_by_type')['sonarr']);
        self::assertSame([1], self::arrayAt($lookup, 'connection_ids_by_type')['sonarr']);
        self::assertSame([], $lookup['unresolved']);
    }

    public function testServarrTagNameCollidingAcrossTypesResolvesToBoth(): void
    {
        // Name "-mark" exists in both radarr and sonarr under different remote ids.
        $resolver = $this->resolverWith(
            ['radarr' => [5 => '-mark'], 'sonarr' => [5 => '-mark']],
            [],
            [2 => 'radarr', 1 => 'sonarr'],
        );

        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'mediamanager_title', 'field' => 'tags', 'operator' => 'eq', 'values' => ['-mark']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $lookup = self::lookupOf($resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'][0]);

        self::assertSame([5], self::arrayAt($lookup, 'ids_by_type')['radarr']);
        self::assertSame([5], self::arrayAt($lookup, 'ids_by_type')['sonarr']);
        self::assertSame([2], self::arrayAt($lookup, 'connection_ids_by_type')['radarr']);
        self::assertSame([1], self::arrayAt($lookup, 'connection_ids_by_type')['sonarr']);
    }

    public function testABareRemoteIdIsUnresolvedRatherThanGuessedAt(): void
    {
        // A rule value is a NAME. The remote id is ambiguous across instance types
        // (radarr's tag 29 and sonarr's tag 29 are unrelated), so an id left in a rule
        // is reported unresolved. V66 rewrote the presets that held one into the
        // name(s) it stood for, and nothing writes an id here any more.
        $resolver = $this->resolverWith(
            ['radarr' => [29 => 'not-black-and-white'], 'sonarr' => [29 => '-rsg', 12 => 'HDR']],
            [],
            [2 => 'radarr', 1 => 'sonarr'],
        );

        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'mediamanager_title', 'field' => 'tags', 'operator' => 'eq', 'values' => ['29']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $lookup = self::lookupOf($resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'][0]);

        self::assertSame([], self::arrayAt($lookup, 'ids_by_type'));
        self::assertSame(['29'], $lookup['unresolved']);
    }

    public function testAnAllDigitsTagNameStillResolvesAsAName(): void
    {
        // A tag literally named "29" resolves as that name. The digits are a name
        // here, not an id, and nothing else may claim the key.
        $resolver = $this->resolverWith(
            ['radarr' => [7 => '29'], 'sonarr' => [29 => '-rsg']],
            [],
            [2 => 'radarr', 1 => 'sonarr'],
        );

        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'mediamanager_title', 'field' => 'tags', 'operator' => 'eq', 'values' => ['29']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $lookup = self::lookupOf($resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'][0]);

        self::assertSame(['radarr' => [7]], self::arrayAt($lookup, 'ids_by_type'));
        self::assertSame([], $lookup['unresolved']);
    }

    /**
     * A custom format rule reaches the query with its names, which it matches against the
     * format rows of each file's own connection, so the resolver attaches no lookup.
     */
    public function testACustomFormatRuleKeepsItsNamesForTheQuery(): void
    {
        $resolver = $this->resolverWith(
            [],
            ['sonarr' => [99 => 'x265']],
            [1 => 'sonarr'],
        );

        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'mediamanager_file', 'field' => 'custom_formats', 'operator' => 'eq', 'values' => ['x265']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'];

        self::assertSame(['x265'], $rules[0]['values']);
        self::assertArrayNotHasKey('resolved_lookup', $rules[0]);
    }

    public function testUnknownLookupNameIsRecordedAsUnresolved(): void
    {
        $resolver = $this->resolverWith(
            ['sonarr' => [12 => 'HDR']],
            [],
            [1 => 'sonarr'],
        );

        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'mediamanager_title', 'field' => 'tags', 'operator' => 'eq', 'values' => ['nonexistent']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $lookup = self::lookupOf($resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'][0]);

        self::assertSame([], $lookup['ids_by_type']);
        self::assertSame(['nonexistent'], $lookup['unresolved']);
    }

    public function testNonIdMapRuleValuesAreLeftUntouched(): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv', 'MP4']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context, [['id' => 3, 'name' => 'Movies']])['rules'];

        // Not an id-map field to values pass through with original casing, untouched.
        self::assertSame(['mkv', 'MP4'], $rules[0]['values']);
    }

    public function testBlankValuesAreDroppedDuringIdNormalization(): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['', '  ', '3']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context, [])['rules'];

        self::assertSame(['3'], $rules[0]['values']);
    }

    // -------------------------------------------------------------------------
    // Connector / OR-group preservation
    // -------------------------------------------------------------------------

    // The lookup dispatch: source AND field, and every rule in the list

    /**
     * Each of the five lookup branches is keyed on `source` AND `field`, and every one
     * of those conjunctions escaped a mutation baseline. Because no test ever presented a
     * rule that matched one half and not the other.
     *
     * With `||` in place of `&&`, `file.file_size` takes the library-id branch and its
     * numeric value is silently rewritten; `title.tags` takes the title-tag branch and
     * gains a `resolved_lookup` for a field that has none. Both compile to SQL that runs
     * and returns the wrong rows, which is the worst shape a filter bug takes.
     *
     * Each case below matches exactly one half of one branch and must be left untouched.
     */
    #[DataProvider('rulesThatMatchOnlyHalfOfALookupBranch')]
    public function testARuleMatchingOnlyHalfOfALookupBranchIsLeftAlone(string $source, string $field): void
    {
        $resolver = $this->resolverWith(
            ['sonarr' => [12 => 'HDR']],
            ['sonarr' => [3 => 'x265']],
            [1 => 'sonarr'],
        );
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => $source, 'field' => $field, 'operator' => 'eq', 'values' => ['Movies', '@video']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $resolver->resolveFilterRulesWithErrorsFromContext($context, [['id' => 3, 'name' => 'Movies']])['rules'];

        self::assertSame(['Movies', '@video'], $rules[0]['values'], $source . '.' . $field . ' must not be normalized');
        self::assertArrayNotHasKey('resolved_lookup', $rules[0], $source . '.' . $field . ' must gain no lookup payload');
    }

    /** @return array<string, array{string, string}> */
    public static function rulesThatMatchOnlyHalfOfALookupBranch(): array
    {
        return [
            // The source of a lookup branch, with another field.
            'file + another field'          => ['file', 'file_size'],
            'mediamanager_title + another field' => ['mediamanager_title', 'monitored'],
            'mediamanager_file + another field'  => ['mediamanager_file', 'quality'],
            'title + another field'         => ['title', 'kind'],
            // The field of a lookup branch, under another source.
            'library_id under another source'     => ['title', 'library_id'],
            'file_extension under another source' => ['title', 'file_extension'],
            'tags under another source'           => ['title', 'tags'],
            'custom_formats under another source' => ['mediamanager_title', 'custom_formats'],
            'title_tags under another source'     => ['mediamanager_title', 'title_tags'],
        ];
    }

    /**
     * Every rule in a group is normalized, not just the first one that matches. The
     * loop's per-branch `continue` moves to the NEXT RULE; a `break` there would leave
     * every rule after the first lookup rule raw. A two-chip filter whose second chip
     * silently stops resolving, which reads as "the filter lost my selection".
     *
     * Five lookup rules in one group, each of a different branch, all of which must land.
     */
    public function testEveryLookupRuleInAGroupIsNormalizedNotJustTheFirst(): void
    {
        $resolver = $this->resolverWith(
            ['sonarr' => [12 => 'HDR']],
            ['sonarr' => [3 => 'x265']],
            [1 => 'sonarr'],
        );
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Movies']],
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['@video'], 'connector' => 'and'],
                ['source' => 'mediamanager_title', 'field' => 'tags', 'operator' => 'eq', 'values' => ['HDR'], 'connector' => 'and'],
                ['source' => 'mediamanager_file', 'field' => 'custom_formats', 'operator' => 'eq', 'values' => ['x265'], 'connector' => 'and'],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $resolver->resolveFilterRulesWithErrorsFromContext($context, [['id' => 3, 'name' => 'Movies']])['rules'];

        self::assertCount(4, $rules);
        self::assertSame(['3'], $rules[0]['values'], 'the library name resolved to its id');
        self::assertIsArray($rules[1]['values']);
        self::assertNotContains('@video', $rules[1]['values'], 'the extension group expanded');
        self::assertNotSame([], $rules[1]['values']);
        self::assertArrayHasKey('resolved_lookup', $rules[2], 'the tag rule resolved');
        self::assertSame(['x265'], $rules[3]['values'], 'the custom-format rule kept its name for the query');
    }

    /**
     * A library whose row is missing an id or a name never reaches the name index: an
     * entry keyed on `''` would match every blank value, and one whose id is 0 resolves a
     * real library name to a library id that cannot exist.
     */
    #[DataProvider('libraryRowsThatCannotBeIndexed')]
    public function testALibraryRowWithNoUsableIdOrNameIsNotIndexed(mixed $id, mixed $name): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Movies']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        /** @var array<int, array<string, mixed>> $libraries */
        $libraries = [['id' => $id, 'name' => $name]];
        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context, $libraries)['rules'];

        self::assertSame(['Movies'], $rules[0]['values'], 'an unindexable row leaves the name verbatim');
    }

    /** @return array<string, array{mixed, mixed}> */
    public static function libraryRowsThatCannotBeIndexed(): array
    {
        return [
            'a zero id'      => [0, 'Movies'],
            'a negative id'  => [-1, 'Movies'],
            'a missing id'   => [null, 'Movies'],
            'a blank name'   => [3, '   '],
            'a missing name' => [3, null],
        ];
    }

    /** A library name is matched after trimming, so a stored name with padding still resolves. */
    public function testALibraryNameIsIndexedAfterTrimming(): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Movies']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context, [['id' => 3, 'name' => '  Movies  ']])['rules'];

        self::assertSame(['3'], $rules[0]['values']);
    }

    /**
     * The `@group` marker is recognized after a leading dot is stripped and the token is
     * lowercased. People type `.@video` and `@VIDEO`, and a token that is not recognized
     * as a group is passed through as a literal extension, which matches nothing.
     */
    #[DataProvider('groupTokenSpellings')]
    public function testAGroupTokenIsRecognizedThroughItsLeadingDotAndItsCase(string $token): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => [$token]],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context, [])['rules'];

        $values = $rules[0]['values'];
        self::assertIsArray($values);
        self::assertNotContains($token, $values, 'the token must have been expanded, not passed through');
        self::assertContains('mkv', $values, 'the video group contains mkv');
    }

    /** @return array<string, array{string}> */
    public static function groupTokenSpellings(): array
    {
        return [
            'the plain marker'         => ['@video'],
            'uppercased'               => ['@VIDEO'],
            'with a leading dot'       => ['.@video'],
            'with a dot and uppercase' => ['.@VIDEO'],
        ];
    }

    /** A blank token contributes nothing rather than becoming an empty extension. */
    public function testBlankExtensionTokensAreDroppedRatherThanMatchedOn(): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['', '  ', 'mkv']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context, [])['rules'];

        self::assertSame(['mkv'], $rules[0]['values']);
    }

    public function testMissingConnectorDefaultsToAnd(): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']],
                ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['100']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'];

        self::assertSame('and', $rules[0]['connector']);
        self::assertSame('and', $rules[1]['connector']);
    }

    public function testUnknownConnectorValueNormalizesToAnd(): void
    {
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'connector' => 'xor'],
                ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['100']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'];

        // "xor" is not a boundary to both rules stay in one group, both emitted as "and".
        self::assertCount(2, $rules);
        self::assertSame('and', $rules[0]['connector']);
        self::assertSame('and', $rules[1]['connector']);
    }

    public function testDisablingBoundaryRulePreservesGroupSplit(): void
    {
        // A and [B or] C. With B disabled, the split must survive as A or C, not A and C.
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'connector' => 'and'],
                ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['100'], 'connector' => 'or', 'enabled' => false],
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mp4'], 'connector' => 'and'],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'];

        self::assertCount(2, $rules);
        // First surviving rule ends group 1 to "or"; last rule ends the final group to "and".
        self::assertSame('or', $rules[0]['connector']);
        self::assertSame('mkv', self::firstValue($rules[0]));
        self::assertSame('and', $rules[1]['connector']);
        self::assertSame('mp4', self::firstValue($rules[1]));
    }

    public function testFullyDisabledGroupDisappearsAndConnectorsReflatten(): void
    {
        // Group 1 [A or] entirely disabled; group 2 (B and C) survives as a single AND-group.
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['avi'], 'connector' => 'or', 'enabled' => false],
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'connector' => 'and'],
                ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['100'], 'connector' => 'and'],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'];

        self::assertCount(2, $rules);
        self::assertSame('mkv', self::firstValue($rules[0]));
        // Only one surviving group to every rule is "and", no dangling "or" boundary.
        self::assertSame('and', $rules[0]['connector']);
        self::assertSame('and', $rules[1]['connector']);
    }

    public function testConnectorSurvivesIdMapValueNormalization(): void
    {
        $libraries = [['id' => 3, 'name' => 'Movies']];
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Movies'], 'connector' => 'or'],
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'connector' => 'and'],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context, $libraries)['rules'];

        // id-map normalization ran (name to id) AND the connector boundary was preserved.
        self::assertSame(['3'], $rules[0]['values']);
        self::assertSame('or', $rules[0]['connector']);
        self::assertSame('and', $rules[1]['connector']);
    }

    // -------------------------------------------------------------------------
    // Temporary filter merge (?temp_filters=)

    // The rule list is a flat sequence of AND-groups OR-ed together, so ANDing a
    // temporary filter into a preset that uses OR requires distribution:
    // (A or B) AND T == (A and T) or (B and T).
    // -------------------------------------------------------------------------

    /**
     * Reduce a resolved rule list to a compact "source.field" per AND-group, so the
     * assertions below read as the boolean structure rather than as rule arrays.
     *
     * @param array<int, array<string, mixed>> $rules
     * @return list<string> one entry per AND-group, e.g. ['file.file_extension+video.format']
     */
    private static function groupSignature(array $rules): array
    {
        $groups = [];
        $current = [];
        foreach ($rules as $rule) {
            $current[] = Cast::toString($rule['source'] ?? '') . '.' . Cast::toString($rule['field'] ?? '');
            if (($rule['connector'] ?? 'and') === 'or') {
                $groups[] = implode('+', $current);
                $current = [];
            }
        }
        if ($current !== []) {
            $groups[] = implode('+', $current);
        }

        return $groups;
    }

    /**
     * @param array<int, array<string, mixed>> $tempRules
     * @return array{filter_presets: list<UiPreset>, resolved_filter_preset_id: string, temp_filter_rules: array<int, array<string, mixed>>}
     */
    private function contextWithTemp(?UiPreset $preset, array $tempRules): array
    {
        return [
            'filter_presets'            => $preset !== null ? [$preset] : [],
            'resolved_filter_preset_id' => $preset !== null ? (string) $preset->id : MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID,
            'temp_filter_rules'         => $tempRules,
        ];
    }

    public function testTempFilterAloneAppliesWhenShowAllIsSelected(): void
    {
        // The primary chip-link case: Show All + temporary rules.
        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($this->contextWithTemp(null, [
            ['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['AV1']],
        ]))['rules'];

        self::assertSame(['video.format'], self::groupSignature($rules));
        self::assertSame(['AV1'], $rules[0]['values']);
    }

    public function testTempFilterAndsOntoASingleGroupPreset(): void
    {
        $preset = $this->preset(7, [
            ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']],
        ]);

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($this->contextWithTemp($preset, [
            ['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['AV1']],
        ]))['rules'];

        // No OR anywhere to a plain append into one AND-group.
        self::assertSame(['file.file_extension+video.format'], self::groupSignature($rules));
    }

    public function testTempFilterDistributesAcrossPresetOrGroups(): void
    {
        // Preset: (file_extension OR file_size). Temp: video.format.
        // Must become (file_extension AND format) OR (file_size AND format). NOT
        // file_extension OR (file_size AND format), which would leak unfiltered rows.
        $preset = $this->preset(7, [
            ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'connector' => 'or'],
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['100']],
        ]);

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($this->contextWithTemp($preset, [
            ['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['AV1']],
        ]))['rules'];

        self::assertSame(
            ['file.file_extension+video.format', 'file.file_size+video.format'],
            self::groupSignature($rules),
        );
    }

    public function testTempFilterOrGroupsDistributeAsCartesianProduct(): void
    {
        // (A or B) AND (T1 or T2) to 4 groups.
        $preset = $this->preset(7, [
            ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv'], 'connector' => 'or'],
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => ['100']],
        ]);

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($this->contextWithTemp($preset, [
            ['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['AV1'], 'connector' => 'or'],
            ['source' => 'audio', 'field' => 'format', 'operator' => 'eq', 'values' => ['AAC']],
        ]))['rules'];

        self::assertSame([
            'file.file_extension+video.format',
            'file.file_extension+audio.format',
            'file.file_size+video.format',
            'file.file_size+audio.format',
        ], self::groupSignature($rules));
    }

    public function testTempFilterOrGroupSurvivesAloneWithShowAll(): void
    {
        // The `und` language chip: "language = und OR language IS NULL".
        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($this->contextWithTemp(null, [
            ['source' => 'audio', 'field' => 'language_normalized', 'operator' => 'eq', 'values' => ['und'], 'connector' => 'or'],
            ['source' => 'audio', 'field' => 'language_normalized', 'operator' => 'is_null', 'values' => []],
        ]))['rules'];

        self::assertSame(
            ['audio.language_normalized', 'audio.language_normalized'],
            self::groupSignature($rules),
        );
        self::assertSame('or', $rules[0]['connector']);
        self::assertSame('and', $rules[1]['connector']);
    }

    public function testTempFilterRulesGetLookupNormalization(): void
    {
        // A temporary rule must go through the same name to id / resolved_lookup treatment a
        // preset rule gets; otherwise a temp filter on a lookup field compiles to "1 = 0".
        $resolver = $this->resolverWith(['radarr' => [77 => 'x265']], [], [2 => 'radarr']);

        $rules = $resolver->resolveFilterRulesWithErrorsFromContext(
            $this->contextWithTemp(null, [
                ['source' => 'mediamanager_title', 'field' => 'tags', 'operator' => 'eq', 'values' => ['x265']],
                ['source' => 'file', 'field' => 'library_id', 'operator' => 'eq', 'values' => ['Movies']],
            ]),
            [['id' => 3, 'name' => 'Movies']],
        )['rules'];

        self::assertSame([77], self::arrayAt(self::lookupOf($rules[0]), 'ids_by_type')['radarr']);
        self::assertSame(['3'], $rules[1]['values']);
    }

    public function testADisabledTempRuleIsDroppedAndAMalformedOneMatchesNothing(): void
    {
        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($this->contextWithTemp(null, [
            ['source' => 'video', 'field' => 'format', 'operator' => 'eq', 'values' => ['AV1']],
            ['source' => 'video', 'field' => 'width', 'operator' => 'gt', 'values' => ['100'], 'enabled' => false],
            ['source' => 'video'], // missing field/operator
        ]))['rules'];

        self::assertSame(['video.format', 'video.'], array_map(static fn(array $rule): string => Cast::toString($rule['source']) . '.' . Cast::toString($rule['field']), $rules));
        self::assertSame(FilterConditionBuilder::MATCHES_NOTHING, $rules[1]['operator']);
    }

    /** Every operator of a rule on a service with no connection matches nothing, and the AND group with it. */
    public function testARuleOnAServiceWithNoConnectionMatchesNothingWhateverItsOperator(): void
    {
        $resolver = new MediaFilterRuleResolver(
            $this->mediaManagerLookupRepository,
            self::createStub(LoggerInterface::class),
            $this->extensionGroups(),
            new MediaServerGroupVisibility(StubConnectionRegistry::empty()->providers()),
        );
        foreach (['eq', 'neq', 'not_contains', 'is_null', 'is_not_null'] as $operator) {
            $preset = $this->preset(7, [
                ['source' => 'plex_title', 'field' => 'title', 'operator' => $operator, 'values' => ['Alien']],
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']],
            ]);

            $resolved = $resolver->resolveFilterRulesWithErrorsFromContext($this->contextWithTemp($preset, []));

            self::assertSame([], $resolved['errors']);
            self::assertSame(['Plex'], $resolved['missing']);
            self::assertSame(['1 = 0'], self::compiled($resolved['rules']), $operator);
            self::assertSame([], (new FilterConditionBuilder())->collectFilterSetSources($resolved['rules']), $operator);
        }
    }

    /**
     * A rule on a provider's Details group while its connection keeps Standard matches nothing, and
     * the reader is told that no connection keeps Detailed details rather than that the provider is
     * not connected, because it is.
     */
    public function testARuleOnADetailsGroupWhileItsConnectionKeepsStandardSaysWhichSettingBringsIt(): void
    {
        $resolver = new MediaFilterRuleResolver(
            $this->mediaManagerLookupRepository,
            self::createStub(LoggerInterface::class),
            $this->extensionGroups(),
            new MediaServerGroupVisibility(StubConnectionRegistry::withTypes('themoviedb')->providers()),
        );
        $preset = $this->preset(7, [
            ['source' => 'themoviedb_details', 'field' => 'keywords', 'operator' => 'eq', 'values' => ['heist']],
            ['source' => 'plex_title', 'field' => 'title', 'operator' => 'eq', 'values' => ['Alien']],
        ]);

        $resolved = $resolver->resolveFilterRulesWithErrorsFromContext($this->contextWithTemp($preset, []));

        self::assertSame(['Plex'], $resolved['missing']);
        self::assertSame(['No TMDB connection keeps Detailed details'], $resolved['missing_details']);
        self::assertSame(['1 = 0'], self::compiled($resolved['rules']));
    }

    public function testAnOrGroupOnAServiceWithNoConnectionFindsNothingWhileTheOtherGroupApplies(): void
    {
        $resolver = new MediaFilterRuleResolver(
            $this->mediaManagerLookupRepository,
            self::createStub(LoggerInterface::class),
            $this->extensionGroups(),
            new MediaServerGroupVisibility(StubConnectionRegistry::empty()->providers()),
        );
        $preset = $this->preset(7, [
            [
                'source' => 'plex_title',
                'field' => 'title',
                'operator' => 'eq',
                'values' => ['Alien'],
                'connector' => 'or',
            ],
            ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']],
        ]);

        $rules = $resolver->resolveFilterRulesWithErrorsFromContext($this->contextWithTemp($preset, []))['rules'];

        self::assertSame(['plex_title.title', 'file.file_extension'], self::groupSignature($rules));
        self::assertSame(['((1 = 0) OR (mf."file_extension" = :v1))'], self::compiled($rules));
    }

    public function testAFilterPastTheMostMergedGroupsIsRefused(): void
    {
        // 9 preset groups x 9 temp groups = 81, past MAX_MERGED_GROUPS (64).
        $orRule = static fn(string $field): array => [
            'source' => 'file', 'field' => $field, 'operator' => 'is_not_null', 'values' => [], 'connector' => 'or',
        ];
        $fields = ['file_path', 'filename', 'file_extension', 'file_size', 'file_mtime', 'created_at', 'library_id', 'file_path', 'filename'];

        $preset = $this->preset(7, array_map($orRule, $fields));
        $tempRules = array_map($orRule, $fields);

        $resolved = $this->resolver->resolveFilterRulesWithErrorsFromContext($this->contextWithTemp($preset, $tempRules));

        self::assertSame(
            ["The filter preset's 9 OR groups with the temporary filter's 9 make 81 together, and a filter holds at most 64."],
            $resolved['errors'],
        );
    }

    public function testAbsentTempFilterKeyLeavesPresetResolutionUnchanged(): void
    {
        // Every existing caller passes a context without the key; that must stay a no-op.
        $context = [
            'filter_presets'            => [$this->preset(7, [
                ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']],
            ])],
            'resolved_filter_preset_id' => '7',
        ];

        $rules = $this->resolver->resolveFilterRulesWithErrorsFromContext($context)['rules'];

        self::assertSame(['file.file_extension'], self::groupSignature($rules));
    }

    public function testMalformedActiveComparisonReturnsARequestErrorInsteadOfAPredicate(): void
    {
        $preset = $this->preset(7, [[
            'source' => 'file',
            'field' => 'file_size',
            'operator' => 'percent_above_gte',
            'values' => [],
            'percent' => '10',
        ]]);

        $resolved = $this->resolver->resolveFilterRulesWithErrorsFromContext(
            $this->contextWithTemp($preset, []),
        );

        self::assertSame(['1 = 0'], self::compiled($resolved['rules']));
        self::assertSame(
            ['Invalid field comparison: Select a comparison field.'],
            $resolved['errors'],
        );
    }

    public function testUnavailableComparisonSourceReturnsAnErrorForTheWholeRequest(): void
    {
        $resolver = new MediaFilterRuleResolver(
            $this->mediaManagerLookupRepository,
            self::createStub(LoggerInterface::class),
            $this->extensionGroups(),
            new MediaServerGroupVisibility(StubConnectionRegistry::empty()->providers()),
        );
        $preset = $this->preset(7, [[
            'source' => 'plex_title',
            'field' => 'title',
            'operator' => 'eq',
            'values' => [],
            'compare_to' => ['field' => 'title', 'source' => 'title'],
        ]]);

        $resolved = $resolver->resolveFilterRulesWithErrorsFromContext(
            $this->contextWithTemp($preset, []),
        );

        self::assertCount(1, $resolved['rules']);
        self::assertSame(['A field comparison needs a connection that is not set up: Plex.'], $resolved['errors']);
    }

    /** A missing value matches `neq` alone, so a source with no connection would match every file. */
    public function testANotEqualComparisonWithAnUnavailableSourceMatchesNothing(): void
    {
        $resolver = new MediaFilterRuleResolver(
            $this->mediaManagerLookupRepository,
            self::createStub(LoggerInterface::class),
            $this->extensionGroups(),
            new MediaServerGroupVisibility(StubConnectionRegistry::empty()->providers()),
        );
        $rule = ['source' => 'title', 'field' => 'title', 'operator' => 'neq', 'values' => [], 'compare_to' => ['source' => 'plex_title', 'field' => 'title']];

        $conditions = (new FilterConditionBuilder())->buildFilterConditions($resolver->resolveStandaloneRules([$rule]), new SqlPlaceholderAllocator());

        self::assertSame(['1 = 0'], array_map(static fn(SqlFragment $condition): string => $condition->sql, $conditions));
    }

    /** A standalone rule set has no one to refuse it, so an invalid comparison in it matches nothing. */
    public function testAnInvalidComparisonInAStandaloneRuleSetMatchesNothing(): void
    {
        $rules = $this->resolver->resolveStandaloneRules([
            ['source' => 'file', 'field' => 'file_size', 'operator' => 'percent_above_gte', 'values' => [], 'percent' => '10'],
            ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']],
        ]);

        self::assertSame(['1 = 0'], self::compiled($rules));
    }

    /** A date with no time is the app zone's day, and a value that says its own time or zone stays. */
    public function testDatesNameTheAppsTimeZone(): void
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnMap([['general.timezone', 'Asia/Tokyo'], ['general.date_format', 'iso']]);
        $resolver = new MediaFilterRuleResolver(
            $this->mediaManagerLookupRepository,
            self::createStub(LoggerInterface::class),
            $this->extensionGroups(),
            $this->visibility(),
            dateFormatterFactory: new DateFormatterFactory($config, new AutomaticSettings()),
        );
        $rule = ['source' => 'file', 'field' => 'file_mtime', 'operator' => 'eq', 'values' => ['2025-08-31', '2025-08-31 14:30', '7 days ago', '2025-08-31 UTC', '1756598400']];

        $expected = ['2025-08-31[Asia/Tokyo]', '2025-08-31 14:30[Asia/Tokyo]', '7 days ago[Asia/Tokyo]', '2025-08-31 UTC', '1756598400'];
        self::assertSame($expected, $resolver->resolveStandaloneRules([$rule])[0]['values']);
        self::assertSame($expected, $resolver->authoredGroups([$rule])[0][0]['values']);
        self::assertSame(['2025-08-31'], $resolver->resolveStandaloneRules([['field' => 'filename', 'values' => ['2025-08-31']] + $rule])[0]['values']);
    }

    /**
     * @param array<int, array<string, mixed>> $rules
     * @return list<string>
     */
    private static function compiled(array $rules): array
    {
        return array_map(
            static fn(SqlFragment $condition): string => $condition->sql,
            (new FilterConditionBuilder())->buildFilterConditions($rules, new SqlPlaceholderAllocator()),
        );
    }

    public function testErrorsDoNotLeakBetweenRequestsOnTheSameResolver(): void
    {
        $bad = $this->resolver->resolveFilterRulesWithErrorsFromContext([
            'filter_presets' => [],
            'resolved_filter_preset_id' => MediaTableMetadata::SHOW_ALL_FILTER_PRESET_ID,
            'temp_filter_rules' => [],
            'temp_filter_errors' => ['Invalid temporary filter.'],
        ]);
        $good = $this->resolver->resolveFilterRulesWithErrorsFromContext(
            $this->contextWithTemp(null, [[
                'source' => 'file', 'field' => 'filename', 'operator' => 'eq', 'values' => ['movie.mkv'],
            ]]),
        );

        self::assertSame(['Invalid temporary filter.'], $bad['errors']);
        self::assertSame([], $good['errors']);
        self::assertCount(1, $good['rules']);
    }
}
