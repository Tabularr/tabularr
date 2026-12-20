/**
 * Tests for settings-version-tag.js. Wrap labels follow the prefix, and the
 * naming formats' Automatic / Pull pair fills the form without persisting.
 *
 * Mirrors: web/assets/js/app/settings-version-tag.js
 * src/Web/Views/pages/settings/file-naming.php
 * src/Web/Views/partials/settings/file-naming/section-naming-formats.php
 * src/Web/Controllers/VersionTagSettingsController.php::pullJson()
 *
 * Every fixture below is the markup that partial actually emits: the ids
 * (`version-tag-prefix`, `naming-format-standardepisode-automatic`,
 * `sonarr-layout-pull-status`), the `data-layout-pull="sonarr"` button, the
 * `data-naming-format` and `data-naming-format-field` a Pull fills a format by,
 * and the hidden source input beside each format, which the module finds in the
 * format's own row.
 *
 * The invariant under test throughout: the textarea's Manual/Automatic source
 * marker tracks who last wrote the layout. A human keystroke means Manual; the
 * Pull button filling the same textarea means Automatic, and the only thing
 * separating those two identical `input` events is the `data-layout-filling`
 * guard.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {initVersionTagSettings, wrapOptionsForPrefix} from 'app/settings-version-tag';
import {getCombobox} from 'app/combobox';
import {iconHtml} from 'app/icons';
import {postForm} from 'app/csrf';
import {updateSaveButtonState} from 'app/settings-defaults';

vi.mock('app/combobox', () => ({getCombobox: vi.fn(() => null)}));
vi.mock('app/csrf', () => ({postForm: vi.fn()}));
vi.mock('app/icons', () => ({iconHtml: vi.fn(() => '<i></i>')}));
vi.mock('app/settings-defaults', () => ({updateSaveButtonState: vi.fn()}));
vi.mock('app/core', async (importOriginal) => ({...await importOriginal(), escapeHtml: (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;')}));

/**
 * The prefix control as the version-tag section renders it, carrying
 * `data-default-prefix` (file-naming.php passes AppVersion::INITIALS).
 *
 * @param {{value?: string, defaultPrefix?: string|null}} [opts]
 */
function renderPrefixField(opts = {}) {
    const value = opts.value ?? 'MB';
    const dflt = opts.defaultPrefix === null ? '' : ` data-default-prefix="${opts.defaultPrefix ?? 'MB'}"`;
    return `<input type="text" name="tasks.version_tag.prefix" id="version-tag-prefix"
                   class="js-version-tag-field" maxlength="8" value="${value}"${dflt}>`;
}

/**
 * One naming format field, exactly as the Naming Formats partial emits it.
 *
 * @param {{service?: 'sonarr'|'radarr', source?: 'automatic'|'manual', layout?: string, format?: string}} [opts]
 */
function renderLayoutField(opts = {}) {
    const service = opts.service ?? 'sonarr';
    const source = opts.source ?? 'automatic';
    const layout = opts.layout ?? '';
    const format = opts.format ?? (service === 'radarr' ? 'standardmovie' : 'standardepisode');
    const fields = {standardepisode: 'standardEpisodeFormat', standardmovie: 'standardMovieFormat', seriesfolder: 'seriesFolderFormat'};
    const names = {standardepisode: 'library.sonarr_episode_filename_layout', standardmovie: 'library.radarr_movie_filename_layout', seriesfolder: 'library.sonarr_series_folder_format'};
    const sources = {standardepisode: `library.${service}_layout_source`, standardmovie: `library.${service}_layout_source`, seriesfolder: 'library.sonarr_series_folder_format_source'};
    const id = `naming-format-${format}`;
    const first = format.startsWith('standard');
    const field = first
        ? `<textarea name="${names[format]}" id="${id}" data-naming-format="${service}" data-naming-format-field="${fields[format]}"
                  class="settings-input-path js-version-tag-field" rows="3">${layout}</textarea>`
        : `<input type="text" name="${names[format]}" id="${id}" data-naming-format="${service}" data-naming-format-field="${fields[format]}"
                  class="settings-input-path" value="${layout}">`;

    return `<div class="settings-row-value settings-row-value--stack">
        <input type="hidden" name="${sources[format]}" value="${source}">
        ${field}
        <div class="settings-row-actions">
            <label class="settings-check">
                <input type="checkbox" id="${id}-automatic"${source !== 'manual' ? ' checked' : ''}>
                <span>Automatic</span>
            </label>
            ${first ? `<button type="button" class="btn" data-layout-pull="${service}">Copy Formats from Sonarr</button>
            <div id="${service}-layout-pull-status" class="filename-layout-pull-status" role="status" aria-live="polite"></div>` : ''}
        </div>
    </div>`;
}

/** The whole settings form, so `textarea.closest('form')` resolves like it does on the page. */
function renderPage(inner) {
    document.body.innerHTML = `<form class="settings-page" method="post">${inner}</form>`;
}

/**
 * The JSON body VersionTagSettingsController::pullJson() returns, whose `formats` carry the
 * layout as both Standard formats unless the test names its own.
 *
 * @param {object} extra
 */
function pullResponse(extra) {
    const formats = typeof extra.layout === 'string'
        ? {standardEpisodeFormat: extra.layout, standardMovieFormat: extra.layout}
        : undefined;
    return {ok: true, status: 200,
        json: () => Promise.resolve({
            ok: true,
            message: 'Copied from Sonarr HD.',
            calloutHtml: '<div class="callout callout--success">Copied from Sonarr HD.</div>',
            connectionName: 'Sonarr HD',
            warning: '',
            formats,
            ...extra,
        }),
    };
}

/** Let the awaited postForm/json chain inside the click handler settle. */
function flush() {
    return new Promise((resolve) => setTimeout(resolve, 0));
}

const hidden = (service = 'sonarr') => document.querySelector(`input[name="library.${service}_layout_source"]`);
const formatId = (service) => (service === 'radarr' ? 'naming-format-standardmovie' : 'naming-format-standardepisode');
const textarea = (id = formatId('sonarr')) => document.getElementById(id);
const autoCb = (service = 'sonarr') => document.getElementById(`${formatId(service)}-automatic`);
const pullBtn = (service = 'sonarr') => document.querySelector(`[data-layout-pull="${service}"]`);
const status = (service = 'sonarr') => document.getElementById(`${service}-layout-pull-status`);

beforeEach(() => {
    window.location.hash = '';
});

afterEach(() => {
    document.body.innerHTML = '';
    vi.clearAllMocks();
});

// wrapOptionsForPrefix

/** The wrap menu's options as the version-tag section renders them, with the built-in prefix in their examples. */
const wrapOptions = () => [
    {value: 'automatic', label: 'Automatic', description: 'Follows the Custom Formats token.'},
    {value: 'brackets', label: 'Brackets', description: 'Writes [TBv1].'},
    {value: 'parens', label: 'Parentheses', description: 'Writes (TBv1).'},
    {value: 'dotted', label: 'Dotted', description: 'Writes TBv1 between two dots.'},
];

describe('wrapOptionsForPrefix()', () => {
    it('writes the prefix into every example and keeps each value, name, and sentence', () => {
        expect(wrapOptionsForPrefix(wrapOptions(), 'TB', 'CM')).toEqual([
            {value: 'automatic', label: 'Automatic', description: 'Follows the Custom Formats token.'},
            {value: 'brackets', label: 'Brackets', description: 'Writes [CMv1].'},
            {value: 'parens', label: 'Parentheses', description: 'Writes (CMv1).'},
            {value: 'dotted', label: 'Dotted', description: 'Writes CMv1 between two dots.'},
        ]);
    });

    it('leaves an option without a description as it is', () => {
        expect(wrapOptionsForPrefix([{value: 'space', label: 'Space'}], 'TB', 'CM')).toEqual([{value: 'space', label: 'Space'}]);
    });
});

// the prefix input re-labeling the wrap combobox

describe('the wrap menu follows the prefix input', () => {
    /** A stand-in for the real combobox, holding the options the page rendered. */
    function fakeCombo(value = 'brackets') {
        return {getOptions: vi.fn(() => wrapOptions()), setOptions: vi.fn(), getValue: vi.fn(() => value)};
    }

    /** The example of Brackets in the menu's last redraw. */
    const bracketsExample = (combo) => combo.setOptions.mock.lastCall[0].find((o) => o.value === 'brackets').description;

    /** Types a prefix into the field. */
    function typePrefix(value) {
        const input = document.getElementById('version-tag-prefix');
        input.value = value;
        input.dispatchEvent(new Event('input', {bubbles: true}));
    }

    it('keeps every option\'s description and writes the typed prefix into it, with the choice unchanged', () => {
        const combo = fakeCombo('parens');
        vi.mocked(getCombobox).mockReturnValue(combo);
        renderPage(renderPrefixField({value: 'TB', defaultPrefix: 'TB'}));

        initVersionTagSettings();
        typePrefix('XY');
        typePrefix('QZ');

        expect(getCombobox).toHaveBeenCalledWith('version-tag-wrap');
        const [options, selected] = combo.setOptions.mock.lastCall;
        expect(options.map((o) => o.description)).toEqual(['Follows the Custom Formats token.', 'Writes [QZv1].', 'Writes (QZv1).', 'Writes QZv1 between two dots.']);
        expect(selected).toBe('parens');
    });

    it('shows the saved prefix in the examples when the page opens', () => {
        const combo = fakeCombo();
        vi.mocked(getCombobox).mockReturnValue(combo);
        renderPage(renderPrefixField({value: 'CM', defaultPrefix: 'TB'}));

        initVersionTagSettings();

        expect(bracketsExample(combo)).toBe('Writes [CMv1].');
    });

    it('leaves the menu alone when the saved prefix is the built-in one', () => {
        const combo = fakeCombo();
        vi.mocked(getCombobox).mockReturnValue(combo);
        renderPage(renderPrefixField({value: 'TB', defaultPrefix: 'TB'}));

        initVersionTagSettings();

        expect(combo.setOptions).not.toHaveBeenCalled();
    });

    // The field takes letters only, and a half-typed or pasted value passes through on its way
    // to being valid, so the examples show the built-in prefix rather than one no tag can have.
    it.each(['has spaces', '!!!', ''])('shows the built-in prefix while "%s" is typed', (typed) => {
        const combo = fakeCombo();
        vi.mocked(getCombobox).mockReturnValue(combo);
        renderPage(renderPrefixField({value: 'CM', defaultPrefix: 'TB'}));

        initVersionTagSettings();
        typePrefix(typed);

        expect(bracketsExample(combo)).toBe('Writes [TBv1].');
    });

    it('trims the typed prefix', () => {
        const combo = fakeCombo();
        vi.mocked(getCombobox).mockReturnValue(combo);
        renderPage(renderPrefixField({value: 'TB', defaultPrefix: 'TB'}));

        initVersionTagSettings();
        typePrefix('  CM  ');

        expect(bracketsExample(combo)).toBe('Writes [CMv1].');
    });

    it('does nothing when the wrap menu is not on the page', () => {
        vi.mocked(getCombobox).mockReturnValue(null);
        renderPage(renderPrefixField());

        initVersionTagSettings();
        expect(() => typePrefix('CM')).not.toThrow();
    });

    it('does nothing on a page with no prefix field, as the other settings pages are', () => {
        renderPage('<input type="text" name="something.else">');
        expect(() => initVersionTagSettings()).not.toThrow();
        expect(getCombobox).not.toHaveBeenCalled();
    });
});

// Automatic checkbox ⇄ hidden source marker

describe('the Automatic checkbox writes the hidden source marker', () => {
    it('records "manual" when the user unchecks Automatic', () => {
        renderPage(renderLayoutField({source: 'automatic'}));
        initVersionTagSettings();

        autoCb().checked = false;
        autoCb().dispatchEvent(new Event('change', {bubbles: true}));

        expect(hidden().value).toBe('manual');
    });

    it('records "automatic" when the user checks it back on', () => {
        renderPage(renderLayoutField({source: 'manual'}));
        initVersionTagSettings();

        autoCb().checked = true;
        autoCb().dispatchEvent(new Event('change', {bubbles: true}));

        expect(hidden().value).toBe('automatic');
    });

    // The hidden input is a plain `<input type="hidden">`: assigning `.value`
    // fires nothing. Save-button dirty tracking (settings-defaults) listens for
    // input/change on the form, so without these re-dispatches the marker
    // changes and Save stays grayed out. The user's choice is never written.
    it('announces the change so form dirty-tracking notices', () => {
        renderPage(renderLayoutField({source: 'automatic'}));
        initVersionTagSettings();

        const seen = [];
        hidden().addEventListener('input', () => seen.push('input'));
        hidden().addEventListener('change', () => seen.push('change'));

        autoCb().checked = false;
        autoCb().dispatchEvent(new Event('change', {bubbles: true}));

        expect(seen).toEqual(['input', 'change']);
    });

    it('wires both services independently', () => {
        renderPage(renderLayoutField({service: 'sonarr'}) + renderLayoutField({service: 'radarr'}));
        initVersionTagSettings();

        autoCb('radarr').checked = false;
        autoCb('radarr').dispatchEvent(new Event('change', {bubbles: true}));

        expect(hidden('radarr').value).toBe('manual');
        expect(hidden('sonarr').value).toBe('automatic');
    });
});

// a hand-edit demotes the layout to Manual

describe('typing in the layout textarea', () => {
    it('grows to fit its initial and edited contents', () => {
        renderPage(renderLayoutField({source: 'automatic', layout: '{Series Title}'}));
        const field = textarea();
        Object.defineProperty(field, 'scrollHeight', {value: 120, configurable: true});

        initVersionTagSettings();
        expect(field.style.height).toBe('120px');

        Object.defineProperty(field, 'scrollHeight', {value: 184, configurable: true});
        field.value += '\n{Episode Title}';
        field.dispatchEvent(new Event('input', {bubbles: true}));

        expect(field.style.height).toBe('184px');
    });

    it('drops Automatic the moment the user edits the layout by hand', () => {
        renderPage(renderLayoutField({source: 'automatic', layout: '{Series Title}'}));
        initVersionTagSettings();

        textarea().value = '{Series Title} - S{season:00}E{episode:00}';
        textarea().dispatchEvent(new Event('input', {bubbles: true}));

        expect(autoCb().checked).toBe(false);
        expect(hidden().value).toBe('manual');
    });

    it('leaves an already-manual layout alone (no redundant re-dispatch)', () => {
        renderPage(renderLayoutField({source: 'manual'}));
        initVersionTagSettings();

        let announced = 0;
        hidden().addEventListener('change', () => {
            announced++;
        });

        textarea().value = 'edited again';
        textarea().dispatchEvent(new Event('input', {bubbles: true}));

        expect(announced).toBe(0);
        expect(hidden().value).toBe('manual');
    });
});

// Pull from Sonarr/Radarr

describe('Pull from <service>', () => {
    it('fills the textarea, re-asserts Automatic and marks the form dirty', async () => {
        vi.mocked(postForm).mockResolvedValue(pullResponse({layout: '{Series Title} - S{season:00}E{episode:00}'}));
        renderPage(renderLayoutField({source: 'manual'}));
        initVersionTagSettings();

        pullBtn().click();
        await flush();

        expect(postForm).toHaveBeenCalledWith('/settings/task-config/pull-filename-layout', {type: 'sonarr'}, {}, expect.any(Function));
        expect(textarea().value).toBe('{Series Title} - S{season:00}E{episode:00}');
        expect(autoCb().checked).toBe(true);
        expect(hidden().value).toBe('automatic');
        expect(updateSaveButtonState).toHaveBeenCalledWith(document.querySelector('form'));
    });

    /**
     * THE guard. Pull writes the textarea and fires `input` on it so anything
     * watching the field (character counters, dirty tracking) updates, but
     * that is the same event a keystroke fires, and the keystroke handler
     * above demotes the field to Manual. `data-layout-filling` is what tells
     * the two apart.
     *
     * Note the END state cannot prove this: the lines after the dispatch
     * re-assert "automatic" unconditionally, so a pull with the guard deleted
     * still finishes Automatic. What the guard actually buys is that the
     * source never PASSES THROUGH manual on the way. No spurious
     * automatic→manual→automatic flap for form dirty-tracking to record, and
     * no dependence on those re-asserting lines staying below the dispatch.
     * So the assertion is on the transitions, not the resting value.
     */
    it('does not let its own synthetic input event demote the layout to Manual', async () => {
        vi.mocked(postForm).mockResolvedValue(pullResponse({layout: '{Movie Title} ({Release Year})'}));
        renderPage(renderLayoutField({service: 'radarr', source: 'automatic'}));
        initVersionTagSettings();

        const seen = [];
        hidden('radarr').addEventListener('change', () => seen.push(hidden('radarr').value));

        pullBtn('radarr').click();
        await flush();

        expect(seen).not.toContain('manual');
        expect(autoCb('radarr').checked).toBe(true);
        expect(hidden('radarr').value).toBe('automatic');
    });

    // Same guard seen from the checkbox's side: the fill must not visibly
    // uncheck Automatic even for the instant between the two statements.
    it('never unchecks Automatic while filling an already-automatic field', async () => {
        vi.mocked(postForm).mockResolvedValue(pullResponse({layout: '{Series Title}'}));
        renderPage(renderLayoutField({source: 'automatic'}));
        initVersionTagSettings();

        const seen = [];
        textarea().addEventListener('input', () => seen.push(autoCb().checked));

        pullBtn().click();
        await flush();

        expect(seen).toEqual([true]);
    });

    it('clears the filling guard afterwards so the next real keystroke still demotes', async () => {
        vi.mocked(postForm).mockResolvedValue(pullResponse({layout: '{Series Title}'}));
        renderPage(renderLayoutField({source: 'automatic'}));
        initVersionTagSettings();

        pullBtn().click();
        await flush();

        expect(textarea().dataset.layoutFilling).toBeUndefined();

        textarea().value = '{Series Title} hand-edited';
        textarea().dispatchEvent(new Event('input', {bubbles: true}));

        expect(autoCb().checked).toBe(false);
        expect(hidden().value).toBe('manual');
    });

    // A service that does not answer keeps the request open for up to half a minute.
    it('is off, says it is busy, and shows no earlier result while the service has not answered', async () => {
        let answer;
        vi.mocked(postForm).mockReturnValue(new Promise((resolve) => {
            answer = resolve;
        }));
        renderPage(renderLayoutField());
        status().innerHTML = '<div class="callout callout--success">Copied from Sonarr HD.</div>';
        initVersionTagSettings();

        pullBtn().click();
        await flush();

        expect([pullBtn().disabled, pullBtn().getAttribute('aria-busy'), status().textContent]).toEqual([true, 'true', '']);

        answer(pullResponse({layout: '{Series Title}'}));
        await flush();

        expect([pullBtn().disabled, pullBtn().getAttribute('aria-busy'), status().textContent]).toEqual([false, null, 'Copied from Sonarr HD.']);
    });

    it('renders the server-built callout into the status region', async () => {
        vi.mocked(postForm).mockResolvedValue(pullResponse({
            layout: '{Series Title}',
            calloutHtml: '<div class="callout callout--warning">Copied from Sonarr HD. No Custom Formats token.</div>',
        }));
        renderPage(renderLayoutField());
        initVersionTagSettings();

        pullBtn().click();
        await flush();

        expect(status().innerHTML).toContain('callout--warning');
        expect(status().textContent).toContain('No Custom Formats token');
    });

    // The controller always sends calloutHtml, but an older/absent one must not
    // leave the user staring at an unexplained no-op.
    it('builds its own callout when the response carries only a message', async () => {
        vi.mocked(postForm).mockResolvedValue({ok: true, status: 200,
            json: () => Promise.resolve({ok: false, message: 'No usable Sonarr connection.'}),
        });
        renderPage(renderLayoutField());
        initVersionTagSettings();

        pullBtn().click();
        await flush();

        expect(status().innerHTML).toContain('callout--danger');
        expect(status().textContent).toContain('No usable Sonarr connection.');
        // The danger tone draws the same icon as StatusCallout on the server.
        expect(vi.mocked(iconHtml).mock.lastCall).toEqual(['status-error']);
    });

    it('escapes a server message rather than injecting it as markup', async () => {
        vi.mocked(postForm).mockResolvedValue({ok: true, status: 200,
            json: () => Promise.resolve({ok: false, message: '<img src=x> & failed'}),
        });
        renderPage(renderLayoutField());
        initVersionTagSettings();

        pullBtn().click();
        await flush();

        expect(status().querySelector('img')).toBeNull();
        expect(status().innerHTML).toContain('&lt;img');
    });

    it('reports an unreachable server without touching the form', async () => {
        vi.mocked(postForm).mockRejectedValue(new Error('offline'));
        renderPage(renderLayoutField({source: 'manual', layout: 'untouched'}));
        initVersionTagSettings();

        pullBtn().click();
        await flush();

        expect(status().textContent.replace(/ /g, ' ')).toContain('Tabularr’s server could not be reached. Check that Tabularr is still running and that this computer can reach it, then try again.');
        expect(textarea().value).toBe('untouched');
        expect(hidden().value).toBe('manual');
        expect(updateSaveButtonState).not.toHaveBeenCalled();
    });

    it('reports an unparseable body without touching the form', async () => {
        vi.mocked(postForm).mockResolvedValue({ok: true, status: 200, json: () => Promise.reject(new Error('not json'))});
        renderPage(renderLayoutField({source: 'manual', layout: 'untouched'}));
        initVersionTagSettings();

        pullBtn().click();
        await flush();

        expect(status().textContent.replace(/ /g, ' ')).toContain('Tabularr’s server answered without saying what went wrong. Try again, and if it fails again, look on the Settings → Events page for the reason.');
        expect(textarea().value).toBe('untouched');
    });

    // ok:false is a *reported* failure, not a fill. The callout goes up; the
    // form must be exactly as the user left it.
    it('shows the failure callout but leaves the layout and its source alone', async () => {
        vi.mocked(postForm).mockResolvedValue({ok: true, status: 200,
            json: () => Promise.resolve({
                ok: false,
                message: 'Sonarr returned 401.',
                calloutHtml: '<div class="callout callout--danger">Sonarr returned 401.</div>',
            }),
        });
        renderPage(renderLayoutField({source: 'manual', layout: 'mine'}));
        initVersionTagSettings();

        pullBtn().click();
        await flush();

        expect(status().innerHTML).toContain('callout--danger');
        expect(textarea().value).toBe('mine');
        expect(autoCb().checked).toBe(false);
        expect(hidden().value).toBe('manual');
        expect(updateSaveButtonState).not.toHaveBeenCalled();
    });

    it('fills every format of its app, a folder format included, and marks each Automatic', async () => {
        vi.mocked(postForm).mockResolvedValue(pullResponse({formats: {standardEpisodeFormat: '{Series Title}', seriesFolderFormat: '{Series TitleYear} {tvdb-{TvdbId}}'}}));
        renderPage(renderLayoutField({source: 'manual'})
            + renderLayoutField({source: 'manual', format: 'seriesfolder', layout: 'typed'})
            + renderLayoutField({service: 'radarr', source: 'manual', layout: 'mine'}));
        initVersionTagSettings();

        pullBtn().click();
        await flush();

        expect(textarea().value).toBe('{Series Title}');
        expect(textarea('naming-format-seriesfolder').value).toBe('{Series TitleYear} {tvdb-{TvdbId}}');
        expect(document.getElementById('naming-format-seriesfolder-automatic').checked).toBe(true);
        expect(document.querySelector('input[name="library.sonarr_series_folder_format_source"]').value).toBe('automatic');
        expect(textarea(formatId('radarr')).value).toBe('mine');
        expect(hidden('radarr').value).toBe('manual');
    });

    it('treats ok:true with no layout string as nothing to fill', async () => {
        vi.mocked(postForm).mockResolvedValue(pullResponse({layout: null}));
        renderPage(renderLayoutField({source: 'manual', layout: 'mine'}));
        initVersionTagSettings();

        pullBtn().click();
        await flush();

        expect(textarea().value).toBe('mine');
        expect(hidden().value).toBe('manual');
    });

    // The layouts section renders the button `disabled` when no connection is
    // configured, so the wiring must survive a page that has the textarea and
    // checkbox but never a usable button.
    it('still wires the checkbox and textarea when the Pull button is absent', () => {
        renderPage(renderLayoutField().replace(/<button[^>]*data-layout-pull[^>]*>.*?<\/button>/, ''));
        initVersionTagSettings();

        expect(pullBtn()).toBeNull();
        autoCb().checked = false;
        autoCb().dispatchEvent(new Event('change', {bubbles: true}));
        expect(hidden().value).toBe('manual');
    });
});

// deep link to a section

describe('hash target', () => {
    it('scrolls the anchored section into view on load', () => {
        renderPage('<div id="version-tag-section">Version tag</div>');
        const section = document.getElementById('version-tag-section');
        const spy = vi.spyOn(section, 'scrollIntoView').mockImplementation(() => {});
        window.location.hash = '#version-tag-section';

        initVersionTagSettings();

        expect(spy).toHaveBeenCalledWith({block: 'start'});
    });

    it('does nothing for an empty hash', () => {
        renderPage('<div id="version-tag-section"></div>');
        const spy = vi.spyOn(document.getElementById('version-tag-section'), 'scrollIntoView')
            .mockImplementation(() => {});
        window.location.hash = '';

        initVersionTagSettings();

        expect(spy).not.toHaveBeenCalled();
    });

    it('does not throw when the hash names nothing on the page', () => {
        renderPage('<div id="version-tag-section"></div>');
        window.location.hash = '#no-such-section';

        expect(() => initVersionTagSettings()).not.toThrow();
    });
});
