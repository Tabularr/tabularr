/**
 * Tests for condition-catalog.js rule normalization helpers.
 */

import {describe, it, expect, vi} from "vitest";
import {requestJson} from "app/json-request";
import {
    applySourceChange,
    applyTrackChange,
    buildComparisonOperatorOptions,
    buildFieldOptions,
    buildTrackOptions,
    comparisonCatalog as comparableColumns,
    comparisonRuleError,
    createMediaSuggest,
    createEmptyRule as fbCreateEmptyRule,
    isMultiTrackSource,
    isNoValueOperator as fbIsNoValueOperator,
    MAX_TRACK_POSITION,
    normalizeRule as fbNormalizeRule,
    normalizeRuleValues as fbNormalizeRuleValues,
    normalizeTrack,
    trackLabel,
} from "app/condition-catalog";

vi.mock("app/json-request", () => ({requestJson: vi.fn()}));

const comparisonCatalog = [
    {group: "file", label: "File", fields: [
        {field: "file_size", label: "File size", comparison: {domain: "bytes", kind: "number", percent: true}},
        {field: "filename", label: "Filename", comparison: {domain: "text", kind: "text", percent: false}},
    ]},
    {group: "general", label: "General", fields: [
        {field: "file_size", label: "File size", comparison: {domain: "bytes", kind: "number", percent: true}},
        {field: "duration", label: "Duration", comparison: {domain: "seconds", kind: "number", percent: true}},
    ]},
];
describe('buildFieldOptions()', () => {
    it('gives a field its help text as the tooltip of its entry', () => {
        const catalog = [{group: 'calc_file', label: 'Calc: File', fields: [
            {field: 'entry_count', label: 'Episodes in File', help: 'Counts the episodes.'},
            {field: 'parse_state', label: 'Parse State'},
        ]}];
        expect(buildFieldOptions(catalog, 'calc_file', '', () => {}, false).slice(1)).toEqual([
            {value: 'entry_count', label: 'Episodes in File', title: 'Counts the episodes.'},
            {value: 'parse_state', label: 'Parse State'},
        ]);
    });
});

// fbNormalizeRuleValues

describe('fbNormalizeRuleValues()', () => {
    it('returns values array as strings', () => {
        const rule = { values: ['a', 123] };
        expect(fbNormalizeRuleValues(rule)).toEqual(['a', '123']);
    });

    it('filters out empty strings from array', () => {
        const rule = { values: ['a', '', 'b', ''] };
        expect(fbNormalizeRuleValues(rule)).toEqual(['a', 'b']);
    });

    it('wraps a single non-empty value in array', () => {
        const rule = { values: 'hello' };
        expect(fbNormalizeRuleValues(rule)).toEqual(['hello']);
    });

    it('wraps a numeric value in array', () => {
        const rule = { values: 42 };
        expect(fbNormalizeRuleValues(rule)).toEqual(['42']);
    });

    it('returns empty array when values is empty string', () => {
        const rule = { values: '' };
        expect(fbNormalizeRuleValues(rule)).toEqual([]);
    });

    it('returns empty array when values is null', () => {
        const rule = { values: null };
        expect(fbNormalizeRuleValues(rule)).toEqual([]);
    });

    it('returns empty array when values is undefined', () => {
        const rule = {};
        expect(fbNormalizeRuleValues(rule)).toEqual([]);
    });

    it('falls back to legacy value field', () => {
        const rule = { value: ['legacy', 'values'] };
        expect(fbNormalizeRuleValues(rule)).toEqual(['legacy', 'values']);
    });

    it('wraps single legacy value in array', () => {
        const rule = { value: 'single' };
        expect(fbNormalizeRuleValues(rule)).toEqual(['single']);
    });

    it('prefers values over value when both present', () => {
        const rule = { values: ['new'], value: 'old' };
        expect(fbNormalizeRuleValues(rule)).toEqual(['new']);
    });
});

// fbNormalizeRule

describe('fbNormalizeRule()', () => {
    it('normalizes a minimal rule', () => {
        const result = fbNormalizeRule({});
        expect(typeof result.id).toBe('string');
        expect(result.id.length).toBeGreaterThan(0);
        expect(result.source).toBe('');
        expect(result.field).toBe('');
        expect(result.operator).toBe('eq');
        expect(result.values).toEqual([]);
        expect(result.enabled).toBe(true);
    });

    it('preserves provided id', () => {
        const result = fbNormalizeRule({ id: 'my-rule' });
        expect(result.id).toBe('my-rule');
    });

    it('preserves provided source, field, operator', () => {
        const result = fbNormalizeRule({
            source: 'file', field: 'filename', operator: 'contains',
        });
        expect(result.source).toBe('file');
        expect(result.field).toBe('filename');
        expect(result.operator).toBe('contains');
    });

    it('defaults enabled to true when missing', () => {
        expect(fbNormalizeRule({}).enabled).toBe(true);
    });

    it('sets enabled to false when explicitly false', () => {
        expect(fbNormalizeRule({ enabled: false }).enabled).toBe(false);
    });

    it('normalizes values through fbNormalizeRuleValues', () => {
        const result = fbNormalizeRule({ values: ['a', '', 'b'] });
        expect(result.values).toEqual(['a', 'b']);
    });

    it('defaults connector to "and" when missing', () => {
        expect(fbNormalizeRule({}).connector).toBe('and');
    });

    it('preserves an "or" connector', () => {
        expect(fbNormalizeRule({ connector: 'or' }).connector).toBe('or');
    });

    it('normalizes an unknown connector to "and"', () => {
        expect(fbNormalizeRule({ connector: 'xor' }).connector).toBe('and');
    });

    it('preserves only the active field operand and clears literal values', () => {
        const result = fbNormalizeRule({
            source: 'file', field: 'file_size', operator: 'percent_below_gte', values: ['10'],
            compare_to: {source: 'general', field: 'file_size'}, percent: '50',
        });
        expect(result.values).toEqual([]);
        expect(result.compare_to).toEqual({source: 'general', field: 'file_size'});
        expect(result.percent).toBe('50');
    });

    it('omits an inactive percentage from an ordinary field comparison', () => {
        const result = fbNormalizeRule({
            source: 'file', field: 'file_size', operator: 'eq', values: [],
            compare_to: {source: 'general', field: 'file_size'}, percent: '',
        });

        expect(result).not.toHaveProperty('percent');
    });
});

describe('field comparison catalog', () => {
    it('offers only compatible right operands and excludes a new self comparison', () => {
        const keys = (selected) => comparableColumns(comparisonCatalog, 'file', 'file_size', selected)
            .flatMap((group) => group.fields.map((candidate) => group.group + '.' + candidate.field));
        expect(keys()).toEqual(['general.file_size']);
        expect(keys({source: 'file', field: 'filename'})).toEqual(['file.filename', 'general.file_size']);
    });

    it('offers percentage operators only for eligible numeric fields', () => {
        expect(buildComparisonOperatorOptions(comparisonCatalog, 'file', 'file_size').map((o) => o.value))
            .toContain('percent_difference_gt');
        expect(buildComparisonOperatorOptions(comparisonCatalog, 'file', 'filename').map((o) => o.value))
            .toEqual(['eq', 'neq']);
    });

    it('validates compatibility and percentage boundaries', () => {
        expect(comparisonRuleError(comparisonCatalog, {
            source: 'file', field: 'file_size', operator: 'percent_below_gte',
            compare_to: {source: 'general', field: 'file_size'}, percent: '100',
        })).toBeNull();
        expect(comparisonRuleError(comparisonCatalog, {
            source: 'file', field: 'file_size', operator: 'eq',
            compare_to: {source: 'general', field: 'duration'},
        })).toContain('compatible');
    });
});

// fbCreateEmptyRule

describe('fbCreateEmptyRule()', () => {
    it('returns a rule with empty strings and eq operator', () => {
        const rule = fbCreateEmptyRule();
        expect(rule.source).toBe('');
        expect(rule.field).toBe('');
        expect(rule.operator).toBe('eq');
        expect(rule.values).toEqual([]);
        expect(rule.enabled).toBe(true);
        expect(typeof rule.id).toBe('string');
    });

    it('returns a new rule each call with different id', () => {
        const a = fbCreateEmptyRule();
        const b = fbCreateEmptyRule();
        expect(a.id).not.toBe(b.id);
    });
});

// fbIsNoValueOperator

describe('fbIsNoValueOperator()', () => {
    it('returns true for is_null', () => {
        expect(fbIsNoValueOperator('is_null')).toBe(true);
    });

    it('returns true for is_not_null', () => {
        expect(fbIsNoValueOperator('is_not_null')).toBe(true);
    });

    it('returns false for other operators', () => {
        expect(fbIsNoValueOperator('eq')).toBe(false);
        expect(fbIsNoValueOperator('contains')).toBe(false);
        expect(fbIsNoValueOperator('gt')).toBe(false);
    });

    it('returns false for empty string', () => {
        expect(fbIsNoValueOperator('')).toBe(false);
    });
});

describe('track positions', () => {
    const trackCatalog = [
        {group: 'audio', label: 'Audio', multi_track: true, fields: [{field: 'language', label: 'Language', operators: ['eq']}]},
        {group: 'file', label: 'File', multi_track: false, fields: [{field: 'filename', label: 'Filename', operators: ['eq']}]},
    ];

    it('reads a position, the last track, or any track', () => {
        expect(normalizeTrack(2)).toBe(2);
        expect(normalizeTrack('3')).toBe(3);
        expect(normalizeTrack(' Last ')).toBe('last');
        expect(normalizeTrack(MAX_TRACK_POSITION)).toBe(MAX_TRACK_POSITION);
        expect(normalizeTrack(MAX_TRACK_POSITION + 1)).toBeUndefined();
        expect(normalizeTrack('0')).toBeUndefined();
        expect(normalizeTrack('02')).toBeUndefined();
        expect(normalizeTrack('second')).toBeUndefined();
        expect(normalizeTrack('')).toBeUndefined();
        expect(normalizeTrack(undefined)).toBeUndefined();
    });

    it('keeps a position through normalizeRule and leaves any track without the key', () => {
        expect(fbNormalizeRule({source: 'audio', field: 'language', track: '2'}).track).toBe(2);
        expect(fbNormalizeRule({source: 'audio', field: 'language'})).not.toHaveProperty('track');
        expect(fbNormalizeRule({source: 'audio', field: 'language', track: 'nope'})).not.toHaveProperty('track');
    });

    it('lists any track, the first ten, a stored higher position, and the last track', () => {
        const values = (track) => buildTrackOptions(track).map((option) => option.value);
        expect(values(undefined)).toEqual(['', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', 'last']);
        expect(values(14)).toEqual(['', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '14', 'last']);
        expect(buildTrackOptions(undefined)[0].label).toBe('Any');
    });

    it('names a position for a chip', () => {
        expect(trackLabel(2)).toBe('Track 2');
        expect(trackLabel('last')).toBe('Last track');
        expect(trackLabel(undefined)).toBe('');
    });

    it('lists Same beside Any only when asked, with a tooltip on each', () => {
        const options = buildTrackOptions(undefined, {same: true});
        expect(options.map((option) => option.value))
            .toEqual(['', 'same', 'none', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', 'last']);
        expect(options[1]).toEqual({value: 'same', label: 'Same', title: 'Every Same rule on this source must match one track'});
        expect(options[0].title).toBe('Each rule checks every track on its own');
        expect(buildTrackOptions(undefined).map((option) => option.value)).not.toContain('same');
    });

    it('lists No Track after Same, because both join the rules on one source', () => {
        const options = buildTrackOptions(undefined, {same: true});
        expect(options[2]).toEqual({value: 'none', label: 'No Track', title: 'Matches a file with no track that meets every No Track rule on this source'});
        expect(buildTrackOptions(undefined).map((option) => option.value)).not.toContain('none');
        expect(normalizeTrack(' None ')).toBe('none');
        expect(trackLabel('none')).toBe('No track');
        expect(fbNormalizeRule({source: 'text', field: 'language', track: 'none'}).track).toBe('none');
    });

    it('sets No Track through applyTrackChange only where Same is offered', () => {
        const rule = fbNormalizeRule({source: 'text', field: 'language'});
        applyTrackChange(rule, 'none');
        expect(rule).not.toHaveProperty('track');
        applyTrackChange(rule, 'none', {same: true});
        expect(rule.track).toBe('none');
    });

    it('names Same for a chip so it reads apart from any track', () => {
        expect(trackLabel('same')).toBe('Same track');
        expect(trackLabel('SAME')).toBe('Same track');
    });

    it('keeps Same through normalizeRule', () => {
        expect(fbNormalizeRule({source: 'audio', field: 'language', track: 'same'}).track).toBe('same');
    });

    it('sets Same through applyTrackChange only when Same is offered', () => {
        const rule = fbNormalizeRule({source: 'audio', field: 'language'});
        applyTrackChange(rule, 'same');
        expect(rule).not.toHaveProperty('track');
        applyTrackChange(rule, 'same', {same: true});
        expect(rule.track).toBe('same');
        applyTrackChange(rule, 'any', {same: true});
        expect(rule).not.toHaveProperty('track');
    });

    it('sets and clears the position through applyTrackChange', () => {
        const rule = fbNormalizeRule({source: 'audio', field: 'language'});
        applyTrackChange(rule, '2');
        expect(rule.track).toBe(2);
        applyTrackChange(rule, '');
        expect(rule).not.toHaveProperty('track');
    });

    it('keeps the position when the typed text names no track', () => {
        const rule = fbNormalizeRule({source: 'audio', field: 'language', track: 3});
        applyTrackChange(rule, '150');
        expect(rule.track).toBe(3);
        applyTrackChange(rule, '0');
        expect(rule.track).toBe(3);
        applyTrackChange(rule, 'second');
        expect(rule.track).toBe(3);
        applyTrackChange(rule, ' Last ');
        expect(rule.track).toBe('last');
        applyTrackChange(rule, 'Any');
        expect(rule).not.toHaveProperty('track');
    });

    it('drops the position when the source changes to one without tracks', () => {
        expect(isMultiTrackSource(trackCatalog, 'audio')).toBe(true);
        expect(isMultiTrackSource(trackCatalog, 'file')).toBe(false);

        const kept = fbNormalizeRule({source: 'audio', field: 'language', track: 2});
        applySourceChange(kept, trackCatalog, 'audio');
        expect(kept.track).toBe(2);

        const dropped = fbNormalizeRule({source: 'audio', field: 'language', track: 2});
        applySourceChange(dropped, trackCatalog, 'file');
        expect(dropped).not.toHaveProperty('track');
    });
});

describe('createMediaSuggest for the Library Folder field', () => {
    const lookup = {library_folders: [
        {id: 4, name: '/media/movies', library_id: 1, group: 'Movies'},
        {id: 9, name: '/media/kids', library_id: 2, group: 'Kids Shows'},
    ]};
    const suggest = createMediaSuggest({getCatalog: () => [], getLookupData: () => lookup});
    const meta = {value_type: 'id_map', lookup_type: 'library_folders'};

    it('offers every library folder by its path, with its library beside it', async () => {
        expect(await suggest({source: 'file', field: 'library_folder'}, meta, '')).toEqual([
            {value: '4', label: '/media/movies', group: 'Movies'},
            {value: '9', label: '/media/kids', group: 'Kids Shows'},
        ]);
    });

    it("finds a folder by its path or by its library's name", async () => {
        expect((await suggest({source: 'file', field: 'library_folder'}, meta, 'kids sh')).map((item) => item.value)).toEqual(['9']);
        expect((await suggest({source: 'file', field: 'library_folder'}, meta, '/media/mov')).map((item) => item.value)).toEqual(['4']);
    });
});

describe('createMediaSuggest for a year field', () => {
    const suggest = createMediaSuggest({getCatalog: () => [], getLookupData: () => ({})});
    const year = {type: 'integer', value_type: 'free', year: true};
    const thisYear = new Date().getFullYear();

    it('offers the years counted back from this one before the years the library holds, each with the year it names now', async () => {
        vi.mocked(requestJson).mockResolvedValue({ok: true, data: {ok: true, data: {values: [2019, 2024], over_limit: false}}});

        const items = await suggest({source: 'title', field: 'release_year'}, year, '');

        expect(items.slice(0, 3)).toEqual([
            {value: 'this year', label: 'this year', group: String(thisYear)},
            {value: 'last year', label: 'last year', group: String(thisYear - 1)},
            {value: '5 years ago', label: '5 years ago', group: String(thisYear - 5)},
        ]);
        expect(items.slice(5).map((item) => item.value)).toEqual(['2019', '2024']);
        expect(items.some((item) => item.isTemplate)).toBe(false);
    });

    it('offers only the words a query finds, and none on a field that holds no year', async () => {
        vi.mocked(requestJson).mockResolvedValue({ok: true, data: {ok: true, data: {values: [], over_limit: false}}});

        expect((await suggest({source: 'title', field: 'release_year'}, year, 'ago')).map((item) => item.value)).toEqual(['5 years ago', '10 years ago', '20 years ago']);
        expect(await suggest({source: 'video', field: 'width'}, {type: 'integer', value_type: 'free'}, '')).toEqual([]);
    });

    it('offers a year counted back that a person types in full, with the year it names now', async () => {
        vi.mocked(requestJson).mockResolvedValue({ok: true, data: {ok: true, data: {values: [], over_limit: false}}});

        expect(await suggest({source: 'title', field: 'release_year'}, year, '3 Years Ago')).toEqual([
            {value: '3 years ago', label: '3 years ago', group: String(thisYear - 3)},
        ]);
        expect((await suggest({source: 'title', field: 'release_year'}, year, '10 years ago')).map((item) => item.value)).toEqual(['10 years ago']);
    });
});
