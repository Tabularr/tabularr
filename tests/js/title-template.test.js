/**
 * Tests for title-template.js. The pure Edit Tracks title renderer.
 *
 * Mirrors: web/assets/js/app/title-template.js
 * The renderTemplate cases run the SAME tests/Fixtures/title-format-parity.json
 * the PHP renderer runs (tests/Unit/Tasks/TrackEdit/TitleFormat/TitleFormatParityTest.php),
 * so a drift between the two implementations turns a gate red.
 */

import {describe, expect, it} from 'vitest';
import parityFixture from '../Fixtures/title-format-parity.json';
import {
    renderTemplate,
    combineTitle,
    blankTitleReason,
    languageName,
    trackTokenContext,
    exampleTokenContext,
} from 'app/title-template';

describe('renderTemplate — shared parity fixture', () => {
    for (const testCase of parityFixture.cases) {
        it(testCase.name, () => {
            const out = renderTemplate(testCase.template, testCase.context);
            expect(out).toBe(testCase.expected);
            // Idempotent: rendering the output again does not change it.
            expect(renderTemplate(out, testCase.context)).toBe(testCase.expected);
        });
    }
});

describe('combineTitle', () => {
    it('overwrite returns the text', () => {
        expect(combineTitle('overwrite', 'Orig', 'New')).toBe('New');
    });
    it('append joins after original, or text alone when original blank', () => {
        expect(combineTitle('append', 'Orig', 'New')).toBe('Orig New');
        expect(combineTitle('append', '', 'New')).toBe('New');
    });
    it('prepend joins before original, or text alone when original blank', () => {
        expect(combineTitle('prepend', 'Orig', 'New')).toBe('New Orig');
        expect(combineTitle('prepend', '', 'New')).toBe('New');
    });
    it('keep_if_nonblank keeps the original unless it is blank', () => {
        expect(combineTitle('keep_if_nonblank', 'Orig', 'New')).toBe('Orig');
        expect(combineTitle('keep_if_nonblank', '', 'New')).toBe('New');
    });
    it('clear blanks the title regardless of original or text (mass-remove)', () => {
        expect(combineTitle('clear', 'Orig', 'New')).toBe('');
        expect(combineTitle('clear', 'Orig', '')).toBe('');
        expect(combineTitle('clear', '', '')).toBe('');
    });
    it('leave / unknown returns the original', () => {
        expect(combineTitle('leave', 'Orig', 'New')).toBe('Orig');
        expect(combineTitle('???', 'Orig', 'New')).toBe('Orig');
    });
});

describe('languageName', () => {
    const names = {EN: 'English', 'es-419': 'Spanish (Latin America)', 'pt-BR': 'Portuguese (Brazil)'};
    it('resolves case-insensitively', () => {
        expect(languageName(names, 'en')).toBe('English');
        expect(languageName(names, 'EN')).toBe('English');
        expect(languageName(names, 'pt-br')).toBe('Portuguese (Brazil)');
        expect(languageName(names, 'es-419')).toBe('Spanish (Latin America)');
    });
    it('und and blank render empty', () => {
        expect(languageName(names, 'und')).toBe('');
        expect(languageName(names, '')).toBe('');
    });
    it('unknown code falls back to itself', () => {
        expect(languageName(names, 'qqq')).toBe('qqq');
    });
});

describe('exampleTokenContext', () => {
    it('gives every catalog token a non-empty sample value', () => {
        const ctx = exampleTokenContext();
        expect(ctx.language_name).toBe('English');
        expect(ctx.properties).toBe('SDH');
        expect(Object.values(ctx).every((value) => String(value).trim() !== '')).toBe(true);
        expect(renderTemplate('{language_name} ({properties})', ctx)).toBe('English (SDH)');
    });
});

describe('blankTitleReason', () => {
    const catalog = [
        {id: 'language_name', label: 'Language name'},
        {id: 'properties', label: 'Flags'},
        {id: 'codec', label: 'Codec'},
    ];

    it('names a single empty token when the whole template renders blank', () => {
        expect(blankTitleReason('{language_name}', {language_name: ''}, catalog))
            .toBe('This track has no language name.');
        expect(blankTitleReason('{properties}', {properties: ''}, catalog))
            .toBe('This track has no flags.');
    });

    it('names every empty token, de-duplicated, in order', () => {
        expect(blankTitleReason('{language_name} ({properties})', {language_name: '', properties: ''}, catalog))
            .toBe('This track has no language name, flags.');
    });

    it('returns "" when the template renders to something', () => {
        expect(blankTitleReason('{language_name}', {language_name: 'English'}, catalog)).toBe('');
        // One empty token but another fills in → non-blank → no complaint.
        expect(blankTitleReason('{language_name} ({properties})', {language_name: 'English', properties: ''}, catalog)).toBe('');
    });

    it('returns "" for an empty or literal-only template (no token to blame)', () => {
        expect(blankTitleReason('', {}, catalog)).toBe('');
        expect(blankTitleReason('HD', {}, catalog)).toBe('');
    });

    it('falls back to the token id when the catalog lacks a label', () => {
        expect(blankTitleReason('{bitrate}', {bitrate: ''}, catalog)).toBe('This track has no bitrate.');
    });

    it('names or-chain alternatives with "or" when every alternative is empty', () => {
        expect(blankTitleReason('{properties|language_name}', {properties: '', language_name: ''}, catalog))
            .toBe('This track has no flags or language name.');
    });

    it('returns "" when an or-chain has one non-empty alternative', () => {
        expect(blankTitleReason('{properties|language_name}', {properties: '', language_name: 'English'}, catalog)).toBe('');
    });
});

describe('trackTokenContext', () => {
    /** A track's record as app/track-editor-model builds it, with each flag left alone at its source state. */
    function track(flags = {forced: 'on', hearing_impaired: 'on', commentary: 'off', visual_impaired: 'off', original: 'off'}) {
        return {
            type: 'audio',
            language: 'es-419',
            originalTitle: 'Original Title',
            title: 'Old',
            tokens: {
                codecDisplay: 'AC-3',
                codecFull: 'Dolby Digital',
                channels: '5.1',
                channelMode: 'Surround',
                channelLayout: 'L R C LFE Ls Rs',
                bitrate: '640 kbps',
                sampleRate: '48 kHz',
                bitDepth: '24-bit',
                resolution: '',
                hdr: '',
            },
            view: {place: 2},
            flags: Object.fromEntries(Object.entries(flags).map(([field, source]) => [field, {source, decision: 'leave'}])),
        };
    }

    it('builds a resolved context from the track: language, flags, position, original title, and facts', () => {
        const ctx = trackTokenContext(track(), {'es-419': 'Spanish (Latin America)'});
        expect(ctx.language_code).toBe('es-419');
        expect(ctx.language_code_upper).toBe('ES-419');
        expect(ctx.language_name).toBe('Spanish (Latin America)');
        // Fixed order Forced SDH, only the flags that are on.
        expect(ctx.properties).toBe('Forced SDH');
        expect(ctx.codec).toBe('AC-3');
        expect(ctx.codec_full).toBe('Dolby Digital');
        expect(ctx.channels).toBe('5.1');
        expect(ctx.channel_mode).toBe('Surround');
        expect(ctx.channel_layout).toBe('L R C LFE Ls Rs');
        expect(ctx.bitrate).toBe('640 kbps');
        expect(ctx.sample_rate).toBe('48 kHz');
        expect(ctx.bit_depth).toBe('24-bit');
        expect(ctx.position).toBe('2');
        expect(ctx.source_title).toBe('Original Title');
    });

    it('renders a full template end-to-end from a track context', () => {
        const ctx = trackTokenContext(track(), {'es-419': 'Spanish (Latin America)'});
        expect(renderTemplate('{language_name} ({properties})', ctx))
            .toBe('Spanish (Latin America) (Forced SDH)');
    });

    it('a flag whose source state is unknown does not count toward properties', () => {
        const ctx = trackTokenContext(track({forced: 'unknown', hearing_impaired: 'on'}), {});
        expect(ctx.properties).toBe('SDH');
    });

    it('a decision "on" counts toward properties over a source state of off', () => {
        const record = track();
        record.flags.commentary.decision = 'on';
        expect(trackTokenContext(record, {}).properties).toBe('Forced SDH Commentary');
    });

    it('a decision "off" removes a flag from properties over a source state of on', () => {
        const record = track();
        record.flags.forced.decision = 'off';
        expect(trackTokenContext(record, {}).properties).toBe('SDH');
    });

    it('an undecided ("leave") flag counts by its source state, unknown counting as off', () => {
        const record = track({forced: 'on', hearing_impaired: 'on', commentary: 'unknown'});
        expect(trackTokenContext(record, {}).properties).toBe('Forced SDH');
    });

    it('leaves the position empty for a removed track, which has no place', () => {
        const record = track();
        record.view.place = null;
        expect(trackTokenContext(record, {}).position).toBe('');
    });
});
