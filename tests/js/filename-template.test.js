/**
 * Tests for filename-template.js. The pure filename template renderer.
 *
 * Mirrors: web/assets/js/app/filename-template.js
 * The renderFilenameTemplate cases run the SAME tests/Fixtures/filename-template-parity.json
 * the PHP renderer runs (tests/Unit/Library/Rename/FilenameTemplateParityTest.php).
 */

import {describe, expect, it} from 'vitest';
import parityFixture from '../Fixtures/filename-template-parity.json';
import sonarrFixture from '../Fixtures/sonarr-episode-titles.json';
import caseFixture from '../Fixtures/sonarr-token-case.json';
import cutFixture from '../Fixtures/title-token-cuts.json';
import {
    BLOCKED_ADDRESS_NAMES,
    BLOCKED_COLUMN_NAMES,
    BLOCKED_FIELDS,
    KNOWN_KEYS,
    NUMBER_KEYS,
    renderFilenameTemplate,
    requiredKeysFor,
    simplifyToken,
} from 'app/filename-template';

describe('renderFilenameTemplate — the case of a token', () => {
    it('changes the letters Sonarr changes, and no other', () => {
        for (const {title, upper, lower} of caseFixture.cases) {
            const context = {episodetitle: title};
            expect(renderFilenameTemplate('x{EPISODE TITLE}', context, {}).stem).toBe('x' + upper);
            expect(renderFilenameTemplate('x{episode title}', context, {}).stem).toBe('x' + lower);
            expect(renderFilenameTemplate('x{Episode Title}', context, {}).stem).toBe('x' + title);
        }
    });
});

describe('renderFilenameTemplate — a length in a token', () => {
    it('cuts a title where Sonarr and Radarr cut it', () => {
        for (const {token, key, value, written} of cutFixture) {
            expect(renderFilenameTemplate('x[' + token + ']x', {[key]: value}, {}).stem).toBe('x[' + written + ']x');
        }
    });
});

describe('renderFilenameTemplate — shared parity fixture', () => {
    for (const testCase of parityFixture.cases) {
        it(testCase.name, () => {
            const required = testCase.scope === null ? [] : parityFixture.required_by_scope[testCase.scope];
            const out = renderFilenameTemplate(testCase.template, testCase.context, {required});
            if (testCase.skip !== null) {
                expect(out.skipReason).toBe(testCase.skip);
                expect(out.stem).toBeNull();
                return;
            }
            expect(out.skipReason).toBeNull();
            expect(out.stem).toBe(testCase.expected);
        });
    }
});

describe('renderFilenameTemplate — the episode titles Sonarr writes', () => {
    // TemplateContextLoaderTest holds the PHP loader and renderer to the same contexts and names.
    for (const testCase of sonarrFixture.cases) {
        it(testCase.titles.join(' | '), () => {
            for (const [token, expected] of Object.entries(testCase.names)) {
                const out = renderFilenameTemplate('A x[' + token + ']x', testCase.context, {required: []});
                expect(out.stem ?? 'A xx', token).toBe(expected === '' ? 'A xx' : 'A x[' + expected + ']x');
            }
        });
    }
});

describe('KNOWN_KEYS', () => {
    // The fixture carries the PHP token table's keys. A token this set is missing stays
    // literal in the preview and resolves in the worker, so the two names differ.
    it('holds exactly the keys the PHP token table does', () => {
        expect([...KNOWN_KEYS].sort()).toEqual([...parityFixture.known_keys].sort());
    });
});

describe('BLOCKED_FIELDS and BLOCKED_COLUMN_NAMES', () => {
    // A field the worker refuses and the preview renders shows a name the run never writes.
    it('hold exactly the ids and columns the PHP token table blocks', () => {
        expect([...BLOCKED_FIELDS]).toEqual(parityFixture.blocked_fields);
        expect([...BLOCKED_COLUMN_NAMES]).toEqual(parityFixture.blocked_column_names);
        expect([...BLOCKED_ADDRESS_NAMES]).toEqual(parityFixture.blocked_address_names);
    });
});

describe('NUMBER_KEYS', () => {
    // A key padded in the worker and truncated in the preview renders two names.
    it('holds exactly the number keys the PHP token table does', () => {
        expect([...NUMBER_KEYS]).toEqual(parityFixture.number_keys);
    });
});

describe('requiredKeysFor', () => {
    const scopes = {series: {required: ['season', 'episode']}, movie: {required: []}, music: {}};

    it('reads a scope\'s required keys from the token table', () => {
        expect(requiredKeysFor(scopes, 'series')).toEqual(['season', 'episode']);
        expect(requiredKeysFor(scopes, 'movie')).toEqual([]);
    });

    it('requires nothing for a missing, unknown or listless scope', () => {
        expect(requiredKeysFor(scopes, '')).toEqual([]);
        expect(requiredKeysFor(scopes, 'audiobook')).toEqual([]);
        expect(requiredKeysFor(scopes, 'music')).toEqual([]);
        expect(requiredKeysFor({}, 'series')).toEqual([]);
    });
});

describe('simplifyToken', () => {
    it('strips spaces, case and punctuation the way Sonarr does', () => {
        expect(simplifyToken('Series Title')).toBe('seriestitle');
        expect(simplifyToken('MediaInfo VideoCodec')).toBe('mediainfovideocodec');
        expect(simplifyToken('Air-Date')).toBe('airdate');
    });
});
