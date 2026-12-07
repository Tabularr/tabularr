import {openBuilderFromFixture} from "./builder-catalog-fixture";
/**
 * Tests for style-builder.js. Exported pure helper functions.
 *
 * Mirrors: web/assets/js/app/style-builder.js
 *
 * Note: sbHintValues, sbSvgIconUrl, sbIsNoValueOperator, and sbTokenHtml are
 * internal-only but have deterministic logic. If they were exported, they'd be
 * testable too. Consider exporting them when they next need changes.
 */

import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import {
    sbNormalizeStyle,
    sbRenderStyleDecorationPreview,
    saveStylePreset,
    openStyleBuilder,
    closeStyleBuilder,
    renderStyleBuilderRows,
    renderStylePresetSelect,
    startNewStylePreset,
    updateColorTrigger,
    duplicateSelectedStylePreset,
    deleteSelectedStylePreset,
} from 'app/style-builder';
import { createComboBox } from 'app/combobox';
import { appState } from 'app/state';
import {toast} from 'app/toast';
import {confirmDialog} from 'app/confirm';

vi.mock('app/confirm', {spy: true});

describe('Font Awesome decoration prefixes', () => {
    it('renders the long prefix as a local solid glyph', () => {
        const html = sbRenderStyleDecorationPreview(sbNormalizeStyle({decoration: {icon: 'fa-solid-film'}}));
        expect(html).toContain('<i class="fa-solid fa-film" aria-hidden="true"></i>');
    });
});

describe('a stored style with parts the app does not know', () => {
    const texts = ['#fff"><a href="https://example.invalid">x</a><span x="', '#f00;position:fixed;inset:0', 'x);--y:url(/z', 'style-red);--y:url(/z'];

    it.each(['iconColor', 'borderColor', 'fillColor', 'textColor'])('holds and draws no text as its %s', (key) => {
        for (const text of texts) {
            const style = sbNormalizeStyle({decoration: {icon: 'fa-star', [key]: text}});
            expect(style.decoration[key]).toBe('');
            const unchecked = {decoration: {icon: 'fa-star', [key]: text}};
            for (const soft of [true, false]) {
                const html = sbRenderStyleDecorationPreview({decoration: {...unchecked.decoration, fillSoft: soft}});
                expect(html).not.toMatch(/<a |example|position|url\(|--y/);
            }
        }
    });

    it('holds and draws no text as its icon, its shape, or its scale', () => {
        for (const text of [...texts.map((text) => 'fa-star-' + text), 'fa-skull modal-overlay is-open', 'utf:SIGN IN', 'utf:\u202Egpj', 'star']) {
            expect(sbNormalizeStyle({decoration: {icon: text, iconOnly: true}}).decoration).toMatchObject({icon: '', iconOnly: false});
            expect(sbRenderStyleDecorationPreview({decoration: {icon: text, textColor: 'red'}})).not.toMatch(/modal|SIGN|gpj|position|example|--y/);
        }
        for (const text of texts) {
            const style = sbNormalizeStyle({decoration: {display: {as: 'bar', from: '0', to: '1', color: text}}});
            expect(style.decoration.display.color).toBe('style-teal');
            expect(sbNormalizeStyle({decoration: {display: {as: 'value', scale: [text, text]}}}).decoration.display).toBeUndefined();
        }
    });

    it('takes an id the rows can be found by', () => {
        expect(sbNormalizeStyle({id: 'style_a-1.b'}).id).toBe('style_a-1.b');
        for (const id of ['a b', 'a"', '<i>', 'x'.repeat(81)]) {
            expect(sbNormalizeStyle({id}).id).toMatch(/^style_[a-z0-9]+$/);
        }
    });

    it('draws the color an earlier version stored on a Font Awesome name', () => {
        expect(sbRenderStyleDecorationPreview({decoration: {icon: 'fa-star-#f0a000'}})).toContain('<i class="fa-solid fa-star" style="color:#f0a000" aria-hidden="true"></i>');
    });
});

describe('what a stored preset lost', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('is said while the builder edits the preset, and for no other', async () => {
        document.body.innerHTML = `
            <div id="style-builder-modal" hidden>
                <div id="style-builder-notes" hidden></div>
                <input id="style-builder-name" />
                <input id="style-builder-preset-id" />
                <div id="style-builder-rows"></div>
            </div>
            <input id="style-preset-ids" />
        `;
        const styles = [{id: 'a', columns: [{source: 'audio', field: 'format'}], operator: 'eq', values: ['x'], decoration: {}}];
        appState.stylePresets = [
            {id: '6', name: 'Changed', styles, notes: ['Style 1: “x;” is not a color. Its text color was removed.']},
            {id: '7', name: 'Whole', styles},
        ];
        appState.activeStylePresetIds = ['6'];
        appState.styleBuilderCatalog = [{group: 'audio', label: 'Audio', fields: [{field: 'format', label: 'Format', operators: ['eq']}]}];
        const notes = document.getElementById('style-builder-notes');

        await openBuilderFromFixture('style', () => openStyleBuilder('6'));
        expect(notes.hidden).toBe(false);
        expect(notes.textContent.replaceAll('\u00A0', ' ')).toContain('“x;” is not a color. Its text color was removed.');

        startNewStylePreset();
        expect(notes.hidden).toBe(true);

        await openBuilderFromFixture('style', () => openStyleBuilder('7'));
        expect(notes.hidden).toBe(true);
    });
});

describe('duplicated boolean styles', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it.each(['default', 'forced'])('saves the displayed Yes after changing an audio %s rule to subtitles', async (field) => {
        document.body.innerHTML = `
            <div id="style-builder-modal" hidden>
                <input id="style-builder-name" />
                <input id="style-builder-preset-id" />
                <div id="style-builder-rows"></div>
            </div>
            <input id="style-preset-ids" />
        `;
        const original = {
            id: '6', name: 'Dots Audio', styles: [sbNormalizeStyle({
                id: 'audio-yes', columns: [{source: 'audio', field}], operator: 'eq', values: ['1'],
                decoration: {icon: 'utf:⏺', iconColor: 'style-green', iconOnly: true},
            })],
        };
        const copy = {...JSON.parse(JSON.stringify(original)), id: '7', name: 'Dots Audio (Copy)'};
        appState.stylePresets = [original];
        appState.activeStylePresetIds = ['__all__'];
        appState.styleBuilderCatalog = ['audio', 'text'].map((group) => ({
            group, label: group === 'audio' ? 'Audio' : 'Subtitle',
            fields: [{field, label: field, value_type: 'bool_select', operators: ['eq', 'neq']}],
        }));
        appState.fieldPopulation = {[`audio.${field}`]: true, [`text.${field}`]: true};
        const request = vi.fn().mockResolvedValue({
            ok: true, status: 200, headers: {get: () => 'application/json'},
            json: async () => ({ok: true, data: {saved_preset_id: '7', presets: [original, copy]}}),
        });
        vi.stubGlobal('fetch', request);
        await openBuilderFromFixture("style", () => openStyleBuilder('6'));

        await duplicateSelectedStylePreset();
        expect(appState.styleBuilderRules[0].values).toEqual(['1']);
        document.querySelector('[data-action="open-columns"]').click();
        document.querySelector('[data-columns-source="text"]').click();
        document.querySelector(`[data-columns-only="text.${field}"]`).click();
        expect(document.querySelector('[data-role="bool-combo"] .combobox-input').value).toBe('Yes');

        await saveStylePreset();
        const saveCall = request.mock.calls.find(([url]) => url === '/ui/media/style-presets/save');
        const saved = JSON.parse(new URLSearchParams(saveCall[1].body).get('config_json'));
        expect(saved.styles[0]).toMatchObject({columns: [{source: 'text', field}], values: ['1'], decoration: {...original.styles[0].decoration, fillSoft: false}});
        expect(original.styles[0].columns).toEqual([{source: 'audio', field}]);
        expect(original.styles[0].values).toEqual(['1']);
    });
});

describe('renderStylePresetSelect()', () => {
    it('keeps unchanged toolbar and builder menus intact on a live refresh', () => {
        document.body.innerHTML = `
            <input id="style-builder-preset-id" value="6">
            <div id="style-preset-combo"></div>
            <div id="style-builder-preset-combo"></div>
        `;
        const toolbarCombo = createComboBox({
            container: document.getElementById('style-preset-combo'),
            options: [],
            selectedValue: [],
            multiSelect: true,
            registryId: 'style-preset-combo',
        });
        const builderCombo = createComboBox({
            container: document.getElementById('style-builder-preset-combo'),
            options: [],
            selectedValue: '6',
            registryId: 'style-builder-preset-combo',
        });
        appState.stylePresets = [{id: '6', name: 'Builder preset'}];
        appState.activeStylePresetIds = ['6'];

        renderStylePresetSelect();
        toolbarCombo.open();
        const toolbarOption = document.querySelector('#style-preset-combo .combobox-option[data-value="6"]');
        expect(toolbarOption).not.toBeNull();
        builderCombo.open();
        const builderOption = document.querySelector('#style-builder-preset-combo .combobox-option[data-value="6"]');
        renderStylePresetSelect();
        expect(toolbarOption.isConnected).toBe(true);
        expect(builderOption.isConnected).toBe(true);
        toolbarCombo.destroy();
        builderCombo.destroy();
        document.body.innerHTML = '';
    });
});

describe('unavailable style sources', () => {
    it('marks the style row and shows the source warning', () => {
        document.body.innerHTML = `
            <div id="style-builder-source-warning" hidden></div>
            <div id="style-builder-rows"></div>
        `;
        appState.styleBuilderCatalog = [{
            group: 'plex_title',
            label: 'Plex Title',
            available: false,
            required_connection: 'Plex',
            fields: [{field: 'title', label: 'Title', value_type: 'free', operators: ['eq']}],
        }];
        appState._fieldPopulationFetching = new Set();
        appState.fieldPopulation = {'plex_title.title': true};
        appState.styleBuilderRules = [sbNormalizeStyle({
            id: 'plex-style',
            columns: [{source: 'plex_title', field: 'title'}],
            operator: 'eq',
            values: ['Alien'],
        })];

        renderStyleBuilderRows();

        expect(document.querySelector('.style-builder-row').classList.contains('is-source-unavailable')).toBe(true);
        const warning = document.getElementById('style-builder-source-warning');
        expect(warning.hidden).toBe(false);
        expect(warning.textContent).toBe('This preset uses fields from Plex, so the styles that use those fields stay inactive until a Plex connection is added in Settings\u00A0→\u00A0Connections.');
    });

    it('raises no note for a style that also uses columns of a source that is set up', () => {
        document.body.innerHTML = `
            <div id="style-builder-source-warning" hidden></div>
            <div id="style-builder-rows"></div>
        `;
        appState.styleBuilderCatalog = [
            {group: 'plex_title', label: 'Plex Title', available: false, required_connection: 'Plex',
                fields: [{field: 'title', label: 'Title', value_type: 'free', operators: ['eq']}]},
            {group: 'video', label: 'Video', available: true,
                fields: [{field: 'format', label: 'Format', value_type: 'free', operators: ['eq']}]},
        ];
        appState._fieldPopulationFetching = new Set();
        appState.fieldPopulation = {'plex_title.title': true, 'video.format': true};
        appState.styleBuilderRules = [sbNormalizeStyle({
            id: 'mixed-style',
            columns: [{source: 'plex_title', field: 'title'}, {source: 'video', field: 'format'}],
            operator: 'eq',
            values: ['Alien'],
        })];

        renderStyleBuilderRows();

        expect(document.getElementById('style-builder-source-warning').hidden).toBe(true);
    });
});

describe('sbNormalizeStyle()', () => {
    it('normalizes a minimal empty rule', () => {
        const result = sbNormalizeStyle({});
        expect(typeof result.id).toBe('string');
        expect(result.id.startsWith('style_')).toBe(true);
        expect(result.enabled).toBe(true);
        expect(result.columns).toEqual([]);
        expect(result.when).toEqual([]);
        expect(result.operator).toBe('eq');
        expect(result.values).toEqual([]);
    });

    it('keeps a track position and leaves any track without the key', () => {
        expect(sbNormalizeStyle({columns: [{source: 'audio', field: 'language'}], track: 2}).track).toBe(2);
        expect(sbNormalizeStyle({columns: [{source: 'audio', field: 'language'}]})).not.toHaveProperty('track');
    });

    it('reads Same as any track, because a style has no rules to share a track with', () => {
        expect(sbNormalizeStyle({columns: [{source: 'audio', field: 'language'}], track: 'same'})).not.toHaveProperty('track');
        expect(sbNormalizeStyle({columns: [{source: 'text', field: 'language'}], track: 'none'})).not.toHaveProperty('track');
    });

    it('preserves a provided id', () => {
        const result = sbNormalizeStyle({ id: 'my-style-123' });
        expect(result.id).toBe('my-style-123');
    });

    it('keeps its complete columns once each, and its first column reads as source and field', () => {
        const result = sbNormalizeStyle({
            columns: [{source: 'video', field: 'codec_id'}, 'junk', {source: 'audio'}, {source: 'audio', field: 'codec_id'}, {source: 'video', field: 'codec_id'}],
            operator: 'contains',
        });
        expect(result.columns).toEqual([{source: 'video', field: 'codec_id'}, {source: 'audio', field: 'codec_id'}]);
        expect([result.source, result.field]).toEqual(['video', 'codec_id']);
        expect(result.operator).toBe('contains');
        expect(JSON.parse(JSON.stringify(result))).not.toHaveProperty('source');
    });

    it('reads the old one-column shape as no column', () => {
        expect(sbNormalizeStyle({source: 'audio', field: 'language', operator: 'eq'}).columns).toEqual([]);
    });

    it('normalizes its Only When rules as filter rules', () => {
        const result = sbNormalizeStyle({when: [{source: 'audio', field: 'default', operator: 'eq', values: [1], track: 'same', connector: 'or'}]});
        expect(result.when).toMatchObject([{source: 'audio', field: 'default', values: ['1'], track: 'same', connector: 'or', enabled: true}]);
        expect(sbNormalizeStyle({when: 'x'}).when).toEqual([]);
    });

    it('normalizes values array to strings, filters empties', () => {
        const result = sbNormalizeStyle({ values: ['h264', '', 'h265', ''] });
        expect(result.values).toEqual(['h264', 'h265']);
    });

    it('returns empty values array when values is not an array', () => {
        const result = sbNormalizeStyle({ values: 'not-an-array' });
        expect(result.values).toEqual([]);
    });

    it('returns empty values array when values is missing', () => {
        const result = sbNormalizeStyle({});
        expect(result.values).toEqual([]);
    });

    it('defaults enabled to true when missing', () => {
        expect(sbNormalizeStyle({}).enabled).toBe(true);
    });

    it('sets enabled to false when explicitly false', () => {
        expect(sbNormalizeStyle({ enabled: false }).enabled).toBe(false);
    });

    it('sets enabled to true when true', () => {
        expect(sbNormalizeStyle({ enabled: true }).enabled).toBe(true);
    });

    it('normalizes decoration defaults', () => {
        const result = sbNormalizeStyle({});
        expect(result.decoration).toEqual({
            icon: '',
            iconColor: '',
            borderColor: '',
            fillColor: '',
            fillSoft: true,
            textColor: '',
            iconOnly: false,
        });
    });

    it('preserves provided decoration values', () => {
        const result = sbNormalizeStyle({
            decoration: {
                icon: 'fa-star',
                iconColor: '#ff0',
                borderColor: '#0f0',
                fillColor: '#f80',
                textColor: '#00f',
            },
        });
        expect(result.decoration.icon).toBe('fa-star');
        expect(result.decoration.iconColor).toBe('#ff0');
        expect(result.decoration.borderColor).toBe('#0f0');
        expect(result.decoration.fillColor).toBe('#f80');
        expect(result.decoration.textColor).toBe('#00f');
    });

    it('fills missing decoration keys with empty strings', () => {
        const result = sbNormalizeStyle({ decoration: { icon: 'fa-check' } });
        expect(result.decoration.icon).toBe('fa-check');
        expect(result.decoration.iconColor).toBe('');
        expect(result.decoration.borderColor).toBe('');
        expect(result.decoration.fillColor).toBe('');
        expect(result.decoration.textColor).toBe('');
    });

    it('handles null decoration gracefully', () => {
        const result = sbNormalizeStyle({ decoration: null });
        expect(result.decoration.icon).toBe('');
        expect(result.decoration.iconColor).toBe('');
    });

    it('handles missing decoration gracefully', () => {
        const result = sbNormalizeStyle({});
        expect(result.decoration.icon).toBe('');
    });

    it('keeps icon only when an icon is specified', () => {
        expect(sbNormalizeStyle({decoration: {icon: 'fa-star', iconOnly: true}}).decoration.iconOnly).toBe(true);
        expect(sbNormalizeStyle({decoration: {icon: '', iconOnly: true}}).decoration.iconOnly).toBe(false);
    });

    it('generates unique ids across calls', () => {
        const a = sbNormalizeStyle({});
        const b = sbNormalizeStyle({});
        expect(a.id).not.toBe(b.id);
    });

    it('defaults operator to "eq" when missing', () => {
        expect(sbNormalizeStyle({}).operator).toBe('eq');
    });

    it('defaults operator to "eq" for null operator', () => {
        expect(sbNormalizeStyle({ operator: null }).operator).toBe('eq');
    });

    it('coerces numeric values to strings', () => {
        const result = sbNormalizeStyle({ values: [1, 2, 3] });
        expect(result.values).toEqual(['1', '2', '3']);
    });

    it('coerces a number source to string', () => {
        expect(sbNormalizeStyle({ columns: [{source: 42, field: 'x'}] }).source).toBe('42');
    });
});

// saveStylePreset() "All Styles" guard
//
// Regression guard: saving a style preset must not force-select it
// alongside "All Styles". If the filter is already showing everything,
// narrowing it down to just the saved preset would be surprising. But if
// a specific (non-"__all__") selection is active, the saved preset should
// still be auto-added, same as before.

describe('sbRenderStyleDecorationPreview()', () => {
    it('shows only the icon with the hidden value in a title', () => {
        const html = sbRenderStyleDecorationPreview({decoration: {icon: 'fa-star', iconOnly: true}});
        expect(html).toContain('data-style-icon-only="true" data-tooltip="Value"');
        expect(html).toContain('fa-star');
        expect(html).not.toContain('style-deco-text');
    });
    it('renders an empty decoration without an HTMX placeholder', () => {
        const html = sbRenderStyleDecorationPreview({decoration: {}});

        expect(html).toBe('<span class="style-deco-empty">&mdash;</span>');
        expect(html).not.toContain('hx-get');
    });

    it('renders a configured decoration from the local style data', () => {
        const html = sbRenderStyleDecorationPreview({
            decoration: {
                icon: 'md-film',
                iconColor: 'style-blue',
                borderColor: '#ff0000',
                textColor: 'style-white',
            },
        });

        expect(html).toContain('class="style-deco"');
        expect(html).toContain('data-style-border="true"');
        expect(html).toContain('--style-deco-icon-color:var(--style-blue)');
        expect(html).toContain('--style-deco-border-color:#ff0000');
        expect(html).toContain('--style-deco-text-color:var(--style-white-text)');
        expect(html).toContain('style-deco-icon-mask');
        expect(html).toContain('style-deco-text');
        expect(html).not.toContain('hx-get');
    });

    it('renders named colors in the preview with readable solid-fill text', () => {
        const html = sbRenderStyleDecorationPreview({
            decoration: {iconColor: 'navy', borderColor: 'aquamarine', fillColor: 'navy', textColor: 'aquamarine'},
        });

        expect(html).toContain('--style-deco-icon-color:navy');
        expect(html).toContain('--style-deco-border-color:aquamarine');
        expect(html).toContain('--style-deco-fill-color:navy');
        expect(html).toContain('--style-deco-fill-ink:#ffffff');
        expect(html).toContain('--style-deco-text-color:aquamarine');
    });

    it('omits the inner text span when there is no icon', () => {
        const html = sbRenderStyleDecorationPreview({
            decoration: {textColor: 'style-white'},
        });

        expect(html).toContain('class="style-deco"');
        expect(html).toContain('>Value</span>');
        expect(html).not.toContain('class="style-deco-text"');
        expect(html).not.toContain('style-deco-icon-wrap');
    });

    it('addresses a selfhst icon on this origin rather than a CDN', () => {
        const html = sbRenderStyleDecorationPreview({
            decoration: {icon: 'sh-sonarr'},
        });

        expect(html).toContain('src="/ui/icons/selfhst/sonarr"');
        expect(html).not.toContain('jsdelivr');
        expect(html).not.toContain('https://');
    });

    it('addresses an Iconify mask on this origin rather than the API', () => {
        const html = sbRenderStyleDecorationPreview({
            decoration: {icon: 'md-movie'},
        });

        expect(html).toContain('/ui/icons/iconify/mdi/movie');
        expect(html).not.toContain('iconify.design');
        expect(html).not.toContain('https://');
    });

    it('renders flag UTF icons through the vendored Twemoji image', () => {
        const html = sbRenderStyleDecorationPreview({
            decoration: {icon: 'utf:🇺🇸'},
        });

        expect(html).toContain('class="utf-flag-img"');
        expect(html).toContain('/assets/flags/1f1fa-1f1f8.svg');
        expect(html).not.toContain('jsdelivr');
        expect(html).not.toContain('class="utf-icon"');
    });
});

describe('saveStylePreset() "All Styles" guard', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <input id="style-builder-name" value="My Style" />
            <input id="style-builder-preset-id" value="16" />
            <input id="style-preset-ids" value="" />
        `;
        appState.styleBuilderRules = [];
        appState.stylePresets = [{ id: '16', name: 'My Style' }];

        global.fetch = vi.fn().mockResolvedValue({
            ok: true,
            status: 200,
            headers: { get: () => 'application/json' },
            json: () => Promise.resolve({
                ok: true,
                data: {
                    saved_preset_id: '16',
                    presets: [{ id: '16', name: 'My Style' }],
                },
            }),
        });
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('does not add the saved preset when already on "All Styles"', async () => {
        appState.activeStylePresetIds = ['__all__'];

        await saveStylePreset();

        expect(appState.activeStylePresetIds).toEqual(['__all__']);
    });

    it('still adds the saved preset when not on "All Styles"', async () => {
        appState.activeStylePresetIds = ['5'];

        await saveStylePreset();

        expect(appState.activeStylePresetIds).toEqual(['5', '16']);
    });
});

// preset combo enable/disable across builder modes
//
// Regression guard: "New preset" disables the preset combo so an in-progress
// draft can't be silently discarded by switching presets. The modal is only
// hidden, never destroyed, so nothing re-creates the combo on reopen. Loading
// a saved preset has to re-enable it. Otherwise Save (which ends by closing
// the modal) strands the combo disabled for the rest of the page's life, and
// every later open shows a preset you cannot switch away from.

describe('style builder preset combo mode', () => {
    const trigger = () => document.querySelector('#style-builder-preset-combo .combobox-toggle');

    beforeEach(() => {
        document.body.innerHTML = `
            <div id="style-builder-modal" hidden>
                <button class="btn btn--danger" id="style-builder-delete-btn"></button>
                <input id="style-builder-name" value="" />
                <input id="style-builder-preset-id" value="" />
                <div id="style-builder-preset-combo"></div>
                <div id="style-builder-rows"></div>
            </div>
        `;
        createComboBox({
            container: document.getElementById('style-builder-preset-combo'),
            options: [{ value: '16', label: 'Judas' }],
            selectedValue: '16',
            registryId: 'style-builder-preset-combo',
        });
        appState.stylePresets = [{ id: '16', name: 'Judas', styles: [], is_system: false }];
        appState.activeStylePresetIds = [];
        appState.styleBuilderRules = [];
    });

    it('disables the combo while composing a new preset', async () => {
        await openBuilderFromFixture("style", () => openStyleBuilder('16'));
        expect(trigger().disabled).toBe(false);

        startNewStylePreset();

        expect(trigger().disabled).toBe(true);
    });

    it('re-enables the combo when the builder is reopened after a new-preset save', async () => {
        await openBuilderFromFixture("style", () => openStyleBuilder('16'));
        startNewStylePreset();
        expect(trigger().disabled).toBe(true);

        // saveStylePreset() ends by closing the modal; reopening is the user's next step.
        await closeStyleBuilder(true);
        await openBuilderFromFixture("style", () => openStyleBuilder('16'));

        expect(trigger().disabled).toBe(false);
    });
});

describe('deleting the style preset the table shows', () => {
    const presets = [{id: '16', name: 'Judas', styles: []}, {id: '17', name: 'Other', styles: []}];

    beforeEach(() => {
        document.body.innerHTML = `
            <input type="hidden" id="style-preset-ids" value="16,17">
            <div id="style-builder-modal" hidden>
                <button class="btn btn--danger" id="style-builder-delete-btn"></button>
                <input id="style-builder-name" value="" />
                <input id="style-builder-preset-id" value="16" />
                <div id="style-builder-rows"></div>
            </div>`;
        appState.stylePresets = presets;
        appState.activeStylePresetIds = ['16', '17'];
        window.mediaUiBootstrap = {activeStylePresetIds: ['16', '17'], stylePresets: presets};
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        delete window.mediaUiBootstrap;
    });

    it('takes it out of the styles the table names', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ok: true, data: {presets: [presets[1]], saved_preset_id: ''}}), {headers: {'Content-Type': 'application/json'}})));

        vi.mocked(confirmDialog).mockResolvedValueOnce(true);

        await deleteSelectedStylePreset();

        expect(appState.activeStylePresetIds).toEqual(['17']);
        expect(document.getElementById('style-preset-ids').value).toBe('17');
        expect(window.mediaUiBootstrap.activeStylePresetIds).toEqual(['17']);
    });
});

describe('style builder compact icon picker', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="style-builder-rows"></div>';
        appState.styleBuilderCatalog = [];
        appState.styleBuilderRules = [sbNormalizeStyle({
            id: 'style-icon',
            decoration: {icon: 'fa-film'},
        })];
        appState.styleBuilderDirty = false;
        renderStyleBuilderRows();
    });

    it('shows six compact appearance controls and keeps the raw code hidden', () => {
        const row = document.querySelector('.style-builder-row');
        const input = row.querySelector('.style-builder-icon-input');
        expect(input.type).toBe('hidden');
        expect(row.querySelectorAll('.style-builder-deco-group > button')).toHaveLength(6);
        expect(row.querySelector('.style-builder-display-trigger').disabled).toBe(true);
        expect(row.querySelector('.style-builder-icon-trigger i').className).toContain('fa-film');
        expect(row.querySelector('.style-builder-icon-trigger').classList).toContain('is-selected');
        expect(row.querySelector('[data-color-target="iconColor"] i').className).toContain('fa-fill-drip');
        expect(row.querySelector('.style-builder-pill-swatch')).not.toBeNull();
        expect(row.querySelector('[data-color-target="textColor"] .style-builder-text-icon').textContent).toBe('A');
        expect(row.querySelector('.style-builder-icon-only-trigger i').className).toContain('fa-text-slash');
    });

    it('draws a star placeholder and disables icon only for an empty icon', () => {
        appState.styleBuilderRules = [sbNormalizeStyle({id: 'empty-style-icon', decoration: {icon: ''}})];
        renderStyleBuilderRows();

        const trigger = document.querySelector('.style-builder-icon-trigger');
        expect(trigger.querySelector('.fa-star')).not.toBeNull();
        expect(trigger.classList.contains('is-selected')).toBe(false);
        expect(trigger.querySelector('.icon-picker-trigger-preview').classList).toContain('is-empty');
        expect(document.querySelector('.style-builder-icon-only-trigger').disabled).toBe(true);
    });

    it('keeps icon only available but unselected when an icon exists', () => {
        const trigger = document.querySelector('.style-builder-icon-only-trigger');
        expect(trigger.disabled).toBe(false);
        expect(trigger.classList.contains('is-selected')).toBe(false);
        expect(trigger.getAttribute('aria-pressed')).toBe('false');
    });

    it('keeps the icon picker glyph in sync with the icon color', () => {
        appState.styleBuilderRules = [sbNormalizeStyle({
            id: 'colored-style-icon',
            decoration: {icon: 'fa-film', iconColor: 'style-blue'},
        })];
        renderStyleBuilderRows();

        const iconTrigger = document.querySelector('.style-builder-icon-trigger');
        const colorTrigger = document.querySelector('[data-color-target="iconColor"]');
        expect(iconTrigger.style.getPropertyValue('--style-deco-icon-color')).toBe('var(--style-blue)');

        colorTrigger.click();
        document.querySelector('.color-popover [data-color="style-red"]').click();
        expect(iconTrigger.style.getPropertyValue('--style-deco-icon-color')).toBe('var(--style-red)');

        colorTrigger.click();
        document.querySelector('.color-popover [data-action="reset-color"]').click();
        expect(iconTrigger.style.getPropertyValue('--style-deco-icon-color')).toBe('');
    });

    it('shows a typed CSS color name on the icon color button and after rerendering', () => {
        const colorTrigger = document.querySelector('[data-color-target="iconColor"]');
        colorTrigger.click();

        const input = document.querySelector('.color-popover .color-hex-input');
        input.value = 'aquamarine';
        input.dispatchEvent(new Event('input', {bubbles: true}));

        expect(document.querySelector('.style-builder-icon-trigger').style.getPropertyValue('--style-deco-icon-color')).toBe('aquamarine');
        expect(colorTrigger.querySelector('.color-trigger-symbol').style.color).toBe('aquamarine');

        renderStyleBuilderRows();
        expect(document.querySelector('[data-color-target="iconColor"] .color-trigger-symbol').style.color).toBe('aquamarine');
    });

    it('edits fill and border from one pill control', () => {
        const pill = document.querySelector('.style-builder-pill-trigger');
        const swatch = pill.querySelector('.style-builder-pill-swatch');
        pill.click();

        const popover = document.querySelector('.color-popover');
        expect(popover.querySelector('[data-pill-target="fillColor"]').getAttribute('aria-selected')).toBe('true');
        popover.querySelector('[data-color="style-yellow"]').click();
        expect(appState.styleBuilderRules[0].decoration.fillColor).toBe('style-yellow');
        expect(swatch.style.getPropertyValue('--style-builder-pill-fill')).toBe('var(--style-yellow-fill)');
        expect(document.querySelector('.style-builder-deco-preview .style-deco').getAttribute('data-style-fill')).toBe('true');

        pill.click();
        popover.querySelector('[data-pill-target="borderColor"]').click();
        expect(popover.querySelector('[data-pill-target="borderColor"]').getAttribute('aria-selected')).toBe('true');
        popover.querySelector('[data-color="style-blue"]').click();
        expect(appState.styleBuilderRules[0].decoration.borderColor).toBe('style-blue');
        expect(swatch.style.getPropertyValue('--style-builder-pill-border')).toBe('var(--style-blue)');

        pill.click();
        expect(popover.querySelector('[data-pill-target="borderColor"]').getAttribute('aria-selected')).toBe('true');
        popover.querySelector('[data-action="reset-color"]').click();
        expect(appState.styleBuilderRules[0].decoration.fillColor).toBe('style-yellow');
        expect(appState.styleBuilderRules[0].decoration.borderColor).toBe('');
    });

    /** The colors a popover offers. @param {Element} popover */
    const offered = (popover) => [...popover.querySelectorAll('[data-color]')].map((option) => option.getAttribute('data-color'));

    /** Draws one style and opens one of its color pickers. @param {*} decoration @param {string} target */
    function openPicker(decoration, target) {
        appState.styleBuilderRules = [sbNormalizeStyle({id: 'pill-style', decoration})];
        renderStyleBuilderRows();
        document.querySelector(`[data-color-target="${target}"]`).click();

        return document.querySelector('.color-popover');
    }

    it('starts a new pill Soft and keeps a saved one Solid', () => {
        expect(sbNormalizeStyle({decoration: {fillSoft: false}}).decoration.fillSoft).toBe(true);
        expect(sbNormalizeStyle({decoration: {fillColor: 'style-red'}}).decoration.fillSoft).toBe(false);
        expect(sbNormalizeStyle({decoration: {fillColor: 'style-red', fillSoft: true}}).decoration.fillSoft).toBe(true);
    });

    it('switches a fill between Soft and Solid in the button, the preview, and the swatches', () => {
        const popover = openPicker({fillColor: 'style-red'}, 'fillColor');
        const shade = (name) => popover.querySelector(`[data-fill-shade="${name}"]`);
        expect(shade('solid').getAttribute('aria-pressed')).toBe('true');
        expect(offered(popover)).toContain('#ffffff');

        appState.styleBuilderDirty = false;
        shade('soft').click();
        expect(appState.styleBuilderRules[0].decoration).toMatchObject({fillColor: 'style-red', fillSoft: true});
        expect(appState.styleBuilderDirty).toBe(true);
        expect(popover.hidden).toBe(false);
        expect(shade('soft').getAttribute('aria-pressed')).toBe('true');
        expect(offered(popover)).not.toContain('#ffffff');
        const pill = document.querySelector('.style-builder-pill-trigger');
        expect(pill.dataset.tooltip).toBe('Pill colors: fill soft red, border none');
        expect(pill.querySelector('.style-builder-pill-swatch').style.getPropertyValue('--style-builder-pill-fill')).toBe('var(--style-red-fill)');
        expect(document.querySelector('.style-builder-deco-preview .style-deco').getAttribute('style')).toContain('--style-deco-fill-ink:var(--text-emphasis)');

        shade('solid').click();
        expect(pill.dataset.tooltip).toBe('Pill colors: fill solid red, border none');
        expect(document.querySelector('.style-builder-deco-preview .style-deco').getAttribute('style')).toContain('--style-deco-fill-color:var(--style-red-solid)');
    });

    it('keeps Solid for a pill that has no fill color yet', () => {
        appState.styleBuilderDirty = false;
        const popover = openPicker({}, 'fillColor');
        popover.querySelector('[data-fill-shade="solid"]').click();
        expect(appState.styleBuilderDirty).toBe(false);
        popover.querySelector('[data-color="style-teal"]').click();

        expect(appState.styleBuilderRules[0].decoration).toMatchObject({fillColor: 'style-teal', fillSoft: false});
    });

    it('shows Soft and Solid on the Fill tab alone', () => {
        const popover = openPicker({fillColor: 'style-red'}, 'fillColor');
        const shades = popover.querySelector('.style-builder-fill-shades');
        expect(shades.hidden).toBe(false);
        popover.querySelector('[data-pill-target="borderColor"]').click();

        expect(shades.hidden).toBe(true);
        expect(offered(popover)).toContain('style-white');
        expect(offered(popover)).toContain('#ffffff');
    });

    it('offers Automatic, White, and Black for the text and the icon of a filled pill', () => {
        for (const target of ['textColor', 'iconColor']) {
            expect(offered(openPicker({icon: 'fa-star', fillColor: 'style-red'}, target))).toEqual(['', '#ffffff', '#000000']);
            expect(offered(openPicker({icon: 'fa-star'}, target))).toContain('style-red');
        }
    });

    it('sets White and back to Automatic on a filled pill', () => {
        openPicker({fillColor: 'style-red'}, 'textColor').querySelector('[data-color="#ffffff"]').click();
        expect(appState.styleBuilderRules[0].decoration.textColor).toBe('#ffffff');

        const trigger = document.querySelector('[data-color-target="textColor"]');
        trigger.click();
        document.querySelector('.color-popover [data-color=""]').click();
        expect(appState.styleBuilderRules[0].decoration.textColor).toBe('');
        expect(trigger.dataset.tooltip).toBe('Automatic text color');
    });

    it('reads a typed name as its CSS color on a filled pill', () => {
        const popover = openPicker({fillColor: 'style-red'}, 'textColor');
        const input = popover.querySelector('.color-hex-input');
        input.value = 'white';
        input.dispatchEvent(new Event('input', {bubbles: true}));

        expect(appState.styleBuilderRules[0].decoration.textColor).toBe('white');
        expect(popover.querySelector('[data-color="#ffffff"]').classList).toContain('is-selected');
    });

    it('keeps Automatic for a typed name that is no fixed color', () => {
        const popover = openPicker({fillColor: 'style-red', textColor: '#ffffff'}, 'textColor');
        const input = popover.querySelector('.color-hex-input');
        for (const value of ['slate', 'style-blue', '#12']) {
            input.value = value;
            input.dispatchEvent(new Event('input', {bubbles: true}));
            expect(appState.styleBuilderRules[0].decoration.textColor, value).toBe('');
        }
        expect(popover.querySelector('[data-color=""]').classList).toContain('is-selected');
    });

    it('starts Soft again when a fill is cleared and chosen anew', () => {
        const popover = openPicker({fillColor: 'style-red'}, 'fillColor');
        popover.querySelector('[data-action="reset-color"]').click();
        document.querySelector('[data-color-target="fillColor"]').click();
        popover.querySelector('[data-color="style-teal"]').click();

        expect(appState.styleBuilderRules[0].decoration).toMatchObject({fillColor: 'style-teal', fillSoft: true});
    });

    it('marks the controls of a filled pill, so White and Black draw as the pill draws them', () => {
        const popover = openPicker({}, 'fillColor');
        const group = document.querySelector('.style-builder-deco-group');
        expect(group.classList).not.toContain('is-filled');
        popover.querySelector('[data-color="style-red"]').click();
        expect(group.classList).toContain('is-filled');

        appState.styleBuilderRules = [sbNormalizeStyle({id: 'saved', decoration: {fillColor: 'style-red'}})];
        renderStyleBuilderRows();
        expect(document.querySelector('.style-builder-deco-group').classList).toContain('is-filled');
    });

    it('sets an adaptive text or icon color to Automatic when a fill is turned on', () => {
        const colors = {icon: 'fa-star', iconColor: 'accent2-icon', textColor: 'style-blue'};
        openPicker(colors, 'fillColor').querySelector('[data-color="style-red"]').click();

        expect(appState.styleBuilderRules[0].decoration).toMatchObject({iconColor: '', textColor: ''});
        expect(document.querySelector('[data-color-target="textColor"]').dataset.tooltip).toBe('Automatic text color');
        expect(document.querySelector('[data-color-target="textColor"] .color-trigger-symbol')).toBeNull();
        expect(document.querySelector('.style-builder-icon-trigger').style.getPropertyValue('--style-deco-icon-color')).toBe('');
    });

    it('waits for a whole typed color before it sets Automatic, and keeps a fixed color', () => {
        const popover = openPicker({icon: 'fa-star', iconColor: '#123456', textColor: 'style-blue'}, 'fillColor');
        const type = (value) => {
            const input = popover.querySelector('.color-hex-input');
            input.value = value;
            input.dispatchEvent(new Event('input', {bubbles: true}));
        };
        type('nav');
        expect(appState.styleBuilderRules[0].decoration.textColor).toBe('style-blue');
        type('navy');
        expect(appState.styleBuilderRules[0].decoration).toMatchObject({fillColor: 'navy', fillSoft: true, iconColor: '#123456', textColor: ''});
    });

    it('still sets Automatic when Solid is chosen halfway through typing the fill', () => {
        const popover = openPicker({textColor: 'style-blue'}, 'fillColor');
        const input = popover.querySelector('.color-hex-input');
        input.value = '#11';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        popover.querySelector('[data-fill-shade="solid"]').click();
        input.value = '#112233';
        input.dispatchEvent(new Event('input', {bubbles: true}));

        expect(appState.styleBuilderRules[0].decoration).toMatchObject({fillColor: '#112233', fillSoft: false, textColor: ''});
    });

    it('leaves a saved adaptive text color alone while its fill is edited', () => {
        const popover = openPicker({fillColor: '#112233', textColor: 'style-white'}, 'fillColor');
        const input = popover.querySelector('.color-hex-input');
        for (const value of ['#11223', '#112234']) {
            input.value = value;
            input.dispatchEvent(new Event('input', {bubbles: true}));
        }
        popover.querySelector('[data-color="style-red"]').click();
        expect(appState.styleBuilderRules[0].decoration).toMatchObject({fillColor: 'style-red', textColor: 'style-white'});

        document.querySelector('[data-color-target="textColor"]').click();
        expect(popover.querySelector('.color-hex-input').value).toBe('style-white');
        expect(popover.querySelector('.is-selected[data-color]')).toBeNull();
    });

    it('names a theme color by its name on the trigger and in the field, and takes that name back', () => {
        const popover = openPicker({icon: 'fa-star', iconColor: 'warning-icon'}, 'iconColor');
        const trigger = document.querySelector('[data-color-target="iconColor"]');
        expect(trigger.dataset.tooltip).toBe('amber (deeper)');
        const input = popover.querySelector('.color-hex-input');
        expect(input.value).toBe('amber (deeper)');
        input.value = 'Gold (deeper)';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        expect(appState.styleBuilderRules[0].decoration.iconColor).toBe('accent2-icon');
        input.value = 'warning-icon';
        input.dispatchEvent(new Event('input', {bubbles: true}));
        expect(appState.styleBuilderRules[0].decoration.iconColor).toBe('warning-icon');

        const pill = openPicker({fillColor: 'style-red', borderColor: 'warning-icon'}, 'fillColor');
        expect(document.querySelector('.style-builder-pill-trigger').dataset.tooltip).toBe('Pill colors: fill solid red, border amber (deeper)');
        pill.querySelector('[data-pill-target="borderColor"]').click();
        expect(pill.querySelector('.color-hex-input').value).toBe('amber (deeper)');
    });

    it('opens a saved border-only pill on the border tab', () => {
        appState.styleBuilderRules = [sbNormalizeStyle({
            id: 'border-style',
            decoration: {borderColor: 'style-blue'},
        })];
        renderStyleBuilderRows();

        document.querySelector('.style-builder-pill-trigger').click();
        const popover = document.querySelector('.color-popover');
        expect(popover.querySelector('[data-pill-target="borderColor"]').getAttribute('aria-selected')).toBe('true');
        expect(popover.querySelector('.color-hex-input').value).toBe('blue');
    });

    it('toggles icon only and restores the value when the icon is cleared', () => {
        const trigger = document.querySelector('.style-builder-icon-only-trigger');
        trigger.click();
        expect(appState.styleBuilderRules[0].decoration.iconOnly).toBe(true);
        expect(trigger.getAttribute('aria-pressed')).toBe('true');
        expect(document.querySelector('.style-builder-deco-preview').textContent).not.toContain('Value');

        document.querySelector('.style-builder-icon-trigger').click();
        const iconInput = document.querySelector('.style-builder-icon-input');
        iconInput.value = '';
        iconInput.dispatchEvent(new Event('input', {bubbles: true}));
        expect(appState.styleBuilderRules[0].decoration.iconOnly).toBe(false);
        expect(trigger.disabled).toBe(true);
        expect(trigger.getAttribute('aria-pressed')).toBe('false');
        expect(document.querySelector('.style-builder-deco-preview .style-deco-empty')).not.toBeNull();
    });

    /**
     * The placeholder is the only thing in the button while the value is empty,
     * and `syncVisibleState()` marks the preview `is-empty` at the same moment.
     * The sibling `.icon-picker-more-preview.is-empty` is display none, so the
     * style builder's own preview class must carry no such rule.
     */
    it('leaves the empty placeholder visible rather than hiding it', () => {
        const css = readFileSync('web/assets/css/app/icon-picker.css', 'utf8')
            .replace(/\/\*[\s\S]*?\*\//g, '');
        document.querySelector('.style-builder-icon-trigger').click();
        const input = document.querySelector('.style-builder-icon-input');
        input.value = '';
        input.dispatchEvent(new Event('input', {bubbles: true}));

        const preview = document.querySelector('.style-builder-icon-trigger .icon-picker-trigger-preview');
        expect(preview.classList.contains('is-empty')).toBe(true);
        expect(preview.querySelector('i.fa-star')).not.toBeNull();

        const hidden = css.split('}')
            .filter((block) => /\.icon-picker-(trigger-preview|empty-glyph)\b/.test(block))
            .filter((block) => /display:\s*none/.test(block));
        expect(hidden).toEqual([]);
    });

    it('opens on Recommended and updates state plus both previews on selection', () => {
        document.querySelector('.style-builder-icon-trigger').click();
        const panel = document.querySelector('.icon-picker-panel');
        expect(panel.querySelector('[data-icon-picker-tab="recommended"]').classList).toContain('is-active');
        expect(Array.from(panel.querySelectorAll('.icon-picker-section h3'), (h3) => h3.textContent)
            .filter((label) => label !== 'Recent')).toEqual([]);

        panel.querySelector('[data-spec="fa-camera"]').click();

        expect(appState.styleBuilderRules[0].decoration.icon).toBe('fa-camera');
        expect(document.querySelector('.style-builder-icon-trigger i').className).toContain('fa-camera');
        expect(document.querySelector('.style-builder-icon-trigger').classList).toContain('is-selected');
        expect(document.querySelector('.style-builder-deco-preview i').className).toContain('fa-camera');
    });

    it('clears a chosen icon through the picker and disables icon only', () => {
        const iconOnly = document.querySelector('.style-builder-icon-only-trigger');
        iconOnly.click();
        const iconTrigger = document.querySelector('.style-builder-icon-trigger');
        iconTrigger.click();
        document.querySelector('[data-icon-picker-panel-clear]').click();

        expect(appState.styleBuilderRules[0].decoration.icon).toBe('');
        expect(appState.styleBuilderRules[0].decoration.iconOnly).toBe(false);
        expect(iconOnly.disabled).toBe(true);
        expect(iconTrigger.classList.contains('is-selected')).toBe(false);
        expect(iconTrigger.querySelector('.fa-star')).not.toBeNull();
    });

    /**
     * An icon color shows nothing while the style has no icon, so its button is disabled with a
     * tooltip that says to choose an icon first, and it comes back as soon as one is chosen. It is
     * disabled through `aria-disabled`, which keeps it in the tab order so its tooltip says why.
     */
    it('disables the icon color while no icon is chosen and enables it once one is', () => {
        const color = () => /** @type {HTMLButtonElement} */ (document.querySelector('[data-color-target="iconColor"]'));
        expect(color().getAttribute('aria-disabled')).toBeNull();
        expect(color().dataset.tooltip).toBe('Pick icon color');

        const iconTrigger = document.querySelector('.style-builder-icon-trigger');
        iconTrigger.click();
        document.querySelector('[data-icon-picker-panel-clear]').click();

        expect(color().getAttribute('aria-disabled')).toBe('true');
        expect(color().disabled).toBe(false);
        expect(color().dataset.tooltip).toBe('The icon color colors the icon, so choose an icon first.');
        expect(color().getAttribute('aria-label')).toBe('The icon color colors the icon, so choose an icon first.');

        iconTrigger.click();
        document.querySelector('.icon-picker-panel [data-spec="fa-camera"]').click();

        expect(color().getAttribute('aria-disabled')).toBeNull();
        expect(color().dataset.tooltip).toBe('Pick icon color');
    });

    it('draws a style saved without an icon with its icon color disabled and uncolored, keeps the color it saved, and opens no popover', () => {
        appState.styleBuilderRules = [sbNormalizeStyle({id: 'color-without-icon', decoration: {icon: '', iconColor: 'style-green'}})];
        renderStyleBuilderRows();

        const color = /** @type {HTMLButtonElement} */ (document.querySelector('[data-color-target="iconColor"]'));
        expect(color.getAttribute('aria-disabled')).toBe('true');
        expect(color.dataset.tooltip).toBe('The icon color colors the icon, so choose an icon first.');
        expect(color.querySelector('.color-trigger-symbol')).toBeNull();
        expect(appState.styleBuilderRules[0].decoration.iconColor).toBe('style-green');
        expect(document.querySelector('[data-color-target="textColor"]').getAttribute('aria-disabled')).toBeNull();

        color.click();
        expect(document.querySelector('.style-builder-color-popover:not([hidden])')).toBeNull();
    });

    it('gives its saved color back to the icon color once an icon is chosen', () => {
        appState.styleBuilderRules = [sbNormalizeStyle({id: 'color-comes-back', decoration: {icon: '', iconColor: 'style-green'}})];
        renderStyleBuilderRows();

        document.querySelector('.style-builder-icon-trigger').click();
        document.querySelector('.icon-picker-panel [data-spec="fa-camera"]').click();

        const color = document.querySelector('[data-color-target="iconColor"]');
        expect(color.getAttribute('aria-disabled')).toBeNull();
        expect(color.querySelector('.color-trigger-symbol')).not.toBeNull();
    });

    it('never lights the icon color under the pointer while it waits, and draws it in the disabled text', () => {
        const css = readFileSync('web/assets/css/app/color-picker.css', 'utf8');
        expect(css).toMatch(/\n\.color-trigger:hover:not\(:disabled, \[aria-disabled="true"\]\) \{/);
        expect(css).toMatch(/\n\.color-trigger:disabled,\n\.color-trigger\[aria-disabled="true"\] \{\s+color: var\(--ctl-disabled-text\);/);
    });

    it('destroys body-mounted icon pickers when the builder closes', async () => {
        document.querySelector('.style-builder-icon-trigger').click();
        expect(document.querySelector('.icon-picker-panel')).not.toBeNull();

        await closeStyleBuilder(true);
        expect(document.querySelector('.icon-picker-panel')).toBeNull();
    });
});

// drag-and-drop reorder via the handle
//
// Positive coverage for the row-reorder drag. Only the drag handle is
// draggable="true" and the handlers are delegated on the container; this
// dispatches dragstart on the handle then dragover/drop on a target row.

describe('style builder handle drag reorder', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <div id="style-builder-modal" hidden>
                <button class="btn btn--danger" id="style-builder-delete-btn"></button>
                <input id="style-builder-name" value="" />
                <input id="style-builder-preset-id" value="" />
                <div id="style-builder-preset-combo"></div>
                <div id="style-builder-rows"></div>
            </div>
        `;
        createComboBox({
            container: document.getElementById('style-builder-preset-combo'),
            options: [{ value: '16', label: 'Judas' }],
            selectedValue: '16',
            registryId: 'style-builder-preset-combo',
        });
        appState.stylePresets = [{
            id: '16',
            name: 'Judas',
            is_system: false,
            styles: [
                sbNormalizeStyle({ id: 's1', columns: [{source: 'video', field: 'codec_id'}], operator: 'eq', values: ['h264'] }),
                sbNormalizeStyle({ id: 's2', columns: [{source: 'audio', field: 'codec_id'}], operator: 'eq', values: ['aac'] }),
                sbNormalizeStyle({ id: 's3', columns: [{source: 'file', field: 'file_extension'}], operator: 'eq', values: ['mkv'] }),
            ],
        }];
        appState.activeStylePresetIds = [];
        appState.styleBuilderCatalog = [];
        appState.styleBuilderDirty = false;
    });

    /** @param {string} type @param {{target?: Element, dataTransfer?: unknown}} [opts] */
    function dragEvent(type, opts = {}) {
        const event = new Event(type, {bubbles: true, cancelable: true});
        if (opts.target) {
            Object.defineProperty(event, 'target', {value: opts.target});
        }
        Object.defineProperty(event, 'dataTransfer', {value: opts.dataTransfer ?? null});
        return event;
    }

    it('moves a row dragged by its handle onto a later row', async () => {
        await openBuilderFromFixture("style", () => openStyleBuilder('16'));
        const rows = () => [...document.querySelectorAll('#style-builder-rows .style-builder-row')];
        expect(rows().length).toBe(3);

        const handle0 = /** @type {HTMLElement} */ (rows()[0].querySelector('.shared-builder-drag-handle'));
        expect(handle0.getAttribute('draggable')).toBe('true');
        expect(rows()[0].getAttribute('draggable')).toBe(null);

        const transfer = {effectAllowed: '', dropEffect: '', setData() {}};
        handle0.dispatchEvent(dragEvent('dragstart', {target: handle0, dataTransfer: transfer}));
        expect(appState.styleBuilderDragIndex).toBe(0);
        expect(rows()[0].classList.contains('is-dragging')).toBe(true);

        rows()[2].dispatchEvent(dragEvent('dragover', {target: rows()[2], dataTransfer: transfer}));
        rows()[2].dispatchEvent(dragEvent('drop', {target: rows()[2], dataTransfer: transfer}));

        expect(appState.styleBuilderRules.map((r) => r.id)).toEqual(['s2', 's3', 's1']);
        expect(appState.styleBuilderDirty).toBe(true);
        // After the re-render no row carries the dragging/drag-over classes.
        expect(document.querySelector('#style-builder-rows .is-dragging')).toBeNull();
        expect(document.querySelector('#style-builder-rows .is-drag-over-after')).toBeNull();
        expect(appState.styleBuilderDragIndex).toBe(null);
    });

    it('sets transfer data on dragstart so Firefox starts the drag', async () => {
        // Firefox refuses to begin a drag when dragstart sets no transfer data.
        // track-editor-ordering.js, the model this builder mirrors, sets it.
        await openBuilderFromFixture("style", () => openStyleBuilder('16'));
        const rows = [...document.querySelectorAll('#style-builder-rows .style-builder-row')];
        const handle1 = /** @type {HTMLElement} */ (rows[1].querySelector('.shared-builder-drag-handle'));
        /** @type {[string, string][]} */
        const set = [];
        const transfer = {effectAllowed: '', dropEffect: '', setData(type, value) { set.push([type, value]); }};

        handle1.dispatchEvent(dragEvent('dragstart', {target: handle1, dataTransfer: transfer}));

        expect(transfer.effectAllowed).toBe('move');
        expect(set).toEqual([['text/plain', '1']]);
        expect(appState.styleBuilderDragIndex).toBe(1);
    });

    it('does not reorder when dragend fires without a drop on a row', async () => {
        await openBuilderFromFixture("style", () => openStyleBuilder('16'));
        const rows = () => [...document.querySelectorAll('#style-builder-rows .style-builder-row')];
        const before = appState.styleBuilderRules.map((r) => r.id);
        const handle0 = /** @type {HTMLElement} */ (rows()[0].querySelector('.shared-builder-drag-handle'));
        const transfer = {effectAllowed: '', dropEffect: '', setData() {}};

        handle0.dispatchEvent(dragEvent('dragstart', {target: handle0, dataTransfer: transfer}));
        handle0.dispatchEvent(dragEvent('dragend', {target: handle0}));

        expect(appState.styleBuilderRules.map((r) => r.id)).toEqual(before);
        expect(document.querySelector('#style-builder-rows .is-dragging')).toBeNull();
        expect(appState.styleBuilderDragIndex).toBe(null);
    });
});

// updateColorTrigger() icon consistency

describe('updateColorTrigger()', () => {
    /**
     * Build a minimal row containing one color trigger for the given target,
     * matching sbRenderColorTrigger()'s uncolored markup.
     * @param {string} target
     * @param {string} innerHtml
     */
    function makeRow(target, innerHtml) {
        const row = document.createElement('div');
        row.innerHTML = `<button class="color-trigger" data-color-target="${target}">${innerHtml}</button>`;
        return row;
    }

    it('restores the fill-drip glyph sbRenderColorTrigger uses when an icon color is reset', () => {
        // Regression class: reset once injected a glyph sbRenderColorTrigger()
        // never renders, so a reset trigger looked unlike a freshly-rendered
        // one. The invariant is the MIRROR, not any particular icon: both
        // sites currently use fa-fill-drip.
        const row = makeRow(
            'iconColor',
            '<span class="color-trigger-symbol" style="color:var(--style-red)"><i class="fa-solid fa-fill-drip"></i></span>',
        );
        updateColorTrigger(row, 'r1', 'iconColor', '');

        const trigger = row.querySelector('.color-trigger');
        expect(trigger.innerHTML).toContain('fa-fill-drip');
        expect(trigger.innerHTML).not.toContain('fa-star');
    });

    it('keeps the border square glyph when a border color is reset', () => {
        const row = makeRow(
            'borderColor',
            '<span class="color-trigger-symbol" style="color:var(--style-blue)"><i class="fa-regular fa-square"></i></span>',
        );
        updateColorTrigger(row, 'r1', 'borderColor', '');

        const trigger = row.querySelector('.color-trigger');
        expect(trigger.innerHTML).toContain('fa-square');
    });

    it('applies the color to the symbol wrapper when a color is set', () => {
        const row = makeRow('iconColor', '<i class="fa-solid fa-fill-drip"></i>');
        updateColorTrigger(row, 'r1', 'iconColor', 'style-red');

        const symbol = row.querySelector('.color-trigger-symbol');
        expect(symbol).not.toBeNull();
        expect(symbol.style.color).toBe('var(--style-red)');
    });

    it('draws a text color as the row draws it, and as itself on a filled pill', () => {
        const color = () => {
            const row = makeRow('textColor', '<span class="style-builder-text-icon">A</span>');
            updateColorTrigger(row, 'r1', 'textColor', 'style-red');
            return row.querySelector('.color-trigger-symbol').style.color;
        };
        expect(color()).toBe('var(--style-red-text)');

        appState.styleBuilderRules = [{id: 'r1', decoration: {fillColor: 'style-blue'}}];
        expect(color()).toBe('var(--style-red)');
        appState.styleBuilderRules = [];
    });
});

// updateColorTrigger() and a hostile color
//
// The color comes from a saved style preset, which is user data arriving in a response. It
// used to be interpolated into a `style=` attribute inside a template literal, so a color
// carrying a quote closed the attribute and opened whatever came after it. The span is a node
// now and the color is set on it, which takes the value out of markup rather than escaping it
// on the way in.

describe('updateColorTrigger() and a hostile color', () => {
    /** @returns {{row: HTMLElement, trigger: HTMLElement}} */
    function buildRow() {
        const row = document.createElement('div');
        row.innerHTML = '<button class="color-trigger" data-color-target="textColor">'
            + '<i class="fa-solid fa-font"></i></button>';
        document.body.appendChild(row);

        return {row, trigger: /** @type {HTMLElement} */ (row.querySelector('.color-trigger'))};
    }

    afterEach(() => {
        document.body.replaceChildren();
    });

    it('does not let a color break out of the attribute it used to be written into', () => {
        const {row, trigger} = buildRow();

        updateColorTrigger(row, 'style_1', 'textColor', '#fff" onmouseover="alert(1)');

        expect(trigger.innerHTML).not.toContain('onmouseover');
        expect(trigger.querySelector('[onmouseover]')).toBeNull();
    });

    // The value still appears in the markup this reads back, and it appears the only place it
    // can now: inside the span's own style property, where a browser parses it as a color and
    // rejects it. What it can no longer do is become a node, which is the whole difference
    // between a value set on an element and a value interpolated into a template literal.
    it('does not let a color become an element', () => {
        const {row, trigger} = buildRow();

        updateColorTrigger(row, 'style_1', 'textColor', '<img src=x onerror=alert(1)>');

        const symbol = /** @type {HTMLElement} */ (trigger.querySelector('.color-trigger-symbol'));
        expect(trigger.querySelector('img')).toBeNull();
        expect(symbol.children.length).toBe(1);
        expect(symbol.children[0].className).toBe('fa-solid fa-font');
    });

    it('still wraps the icon that was there and colors the wrapper', () => {
        const {row, trigger} = buildRow();

        updateColorTrigger(row, 'style_1', 'textColor', '#ff0000');

        const symbol = /** @type {HTMLElement} */ (trigger.querySelector('.color-trigger-symbol'));
        expect(symbol).not.toBeNull();
        expect(symbol.style.color).toBe('rgb(255, 0, 0)');
        expect(symbol.querySelector('.fa-font')).not.toBeNull();
    });
});


describe('style preset save failures', () => {
    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it.each([
        ['string', 'The preset could not be saved.'],
        ['structured', {code: 'save_failed', message: 'The preset could not be saved.', meta: {}}],
    ])('shows the server message in a toast for a %s error without an alert', async (_shape, error) => {
        document.body.innerHTML = `
            <div id="style-builder-modal">
                <input id="style-builder-name" value="My preset">
                <input id="style-builder-preset-id" value="7">
                <div id="style-builder-rows"></div>
            </div>
        `;
        appState.styleBuilderDirty = true;
        appState.styleBuilderRules = [];
        const request = vi.fn().mockResolvedValue({
            ok: false, status: 400, headers: {get: () => 'application/json'},
            json: async () => ({ok: false, error}),
        });
        vi.stubGlobal('fetch', request);
        const alertSpy = vi.spyOn(window, 'alert').mockImplementation(() => {});
        const toastSpy = vi.spyOn(toast, 'error');

        await saveStylePreset();

        expect(request).toHaveBeenCalledWith('/ui/media/style-presets/save', expect.any(Object));
        expect(toastSpy).toHaveBeenCalledWith('The preset could not be saved.');
        expect(document.body.textContent).toContain('The preset could not be saved.');
        expect(document.getElementById('style-builder-modal').hidden).toBe(false);
        expect(appState.styleBuilderDirty).toBe(true);
        expect(alertSpy).not.toHaveBeenCalled();
    });
});

describe('duplicateSelectedStylePreset() builder identity', () => {
    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
        appState.activeStylePresetIds = [];
    });

    it.each(['', '81'])('uses only the builder id "%s" while the table uses 12', async (builderId) => {
        document.body.innerHTML = '<input id="style-builder-preset-id">';
        document.getElementById('style-builder-preset-id').value = builderId;
        appState.activeStylePresetIds = ['12'];
        const request = vi.fn().mockResolvedValue({
            ok: false, status: 400, headers: {get: () => 'application/json'},
            text: async () => JSON.stringify({ok: false, error: 'Duplicate refused.'}),
        });
        vi.stubGlobal('fetch', request);
        const warning = vi.spyOn(toast, 'warning');
        vi.spyOn(toast, 'error');

        await duplicateSelectedStylePreset();

        if (builderId === '') {
            expect(request).not.toHaveBeenCalled();
            expect(warning).toHaveBeenCalledWith('Save the current preset before duplicating.');
            return;
        }
        expect(request).toHaveBeenCalledTimes(1);
        const [url, init] = request.mock.calls[0];
        expect(url).toBe('/ui/media/style-presets/duplicate');
        expect(new URLSearchParams(init.body).get('preset_id')).toBe('81');
    });
});

describe('style builder Track list', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="style-builder-rows"></div>';
        appState.styleBuilderCatalog = [
            {group: 'audio', label: 'Audio', multi_track: true, fields: [{field: 'language', label: 'Language', operators: ['eq']}]},
        ];
        appState.styleBuilderRules = [sbNormalizeStyle({id: 'audio-style', columns: [{source: 'audio', field: 'language'}], operator: 'eq', values: ['en']})];
        appState.styleBuilderDirty = false;
        renderStyleBuilderRows();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('offers any track and the positions but not Same', () => {
        const input = document.querySelector('.style-builder-row [data-role="track-combo"] input');
        input.dispatchEvent(new MouseEvent('mousedown', {bubbles: true}));
        input.click();
        input.focus();
        const values = Array.from(document.querySelectorAll('.combobox-option')).map((option) => option.dataset.value);

        expect(values).toContain('last');
        expect(values).not.toContain('same');
    });
});
