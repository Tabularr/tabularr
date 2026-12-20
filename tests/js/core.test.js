/**
 * Tests for core.js. EscapeHtml, extractErrorMessage, constants.
 *
 * Mirrors: web/assets/js/app/core.js
 */

import { afterEach, describe, it, expect } from 'vitest';
import {
    escapeHtml, groupedFieldName, isolate, isolatePath, nameHtml, partsHtml, partsHtmlOf, pathHtml, setParts,
    optionNameHtml, markedHtml, plainText,
    extractErrorMessage,
    playedUrl,
    getDefaultPresetId,
    SHOW_ALL_FILTER_PRESET_ID,
    SIMPLE_COLUMN_PRESET_ID,
    UNSAVED_COLUMN_PRESET_ID,
    DETAIL_REQUEST_TIMEOUT_MS, NOT_REACHED, NO_REASON,
    navigationPath, settingsLinkHtml, settingsPath } from 'app/core';

// navigation paths

describe('settingsPath()', () => {
    it('holds Settings, the arrow, and the page name together, as the server does', () => {
        expect(settingsPath('Media Table')).toBe('Settings\u00A0→\u00A0Media\u00A0Table');
        expect(navigationPath('System Settings', 'Privacy & Security')).toBe('System\u00A0Settings\u00A0→\u00A0Privacy\u00A0&\u00A0Security');
    });

    it('lets a later step start a line before its arrow but never after it', () => {
        expect(settingsPath('Desktop', 'Your Apps')).toBe('Settings\u00A0→\u00A0Desktop →\u00A0Your\u00A0Apps');
    });

    it('keeps the spaces of a step longer than a line holds, so it wraps inside itself', () => {
        const long = 'A Section Name Longer Than Any Box';
        expect(settingsPath('Trash', long)).toBe('Settings\u00A0→\u00A0Trash →\u00A0' + long);
        expect(settingsPath('Twenty Four Characters X')).toBe('Settings\u00A0→\u00A0Twenty\u00A0Four\u00A0Characters\u00A0X');
    });

    it('never leaves a plain space beside an arrow, whatever the steps', () => {
        const words = ['Settings', 'Media', 'Tools', 'A', 'Custom', 'Executable', 'Paths', '&', 'Extremely', 'Long'];
        let seed = 20261128;
        const next = (n) => {
            seed = (seed * 1103515245 + 12345) % 2147483648;
            return seed % n;
        };
        for (let run = 0; run < 60; run++) {
            const steps = Array.from({length: 2 + next(3)}, () => Array.from({length: 1 + next(6)}, () => words[next(words.length)]).join(' '));
            const path = navigationPath(...steps);
            expect(path).not.toMatch(/→ /);
            expect(path).not.toMatch(/ →(?!\u00A0)/);
            expect(path.replaceAll('\u00A0', ' ')).toBe(steps.join(' → '));
        }
    });
});

describe('markedHtml() and plainText()', () => {
    const marked = 'Press \u2061Install\u2062 beside \u2061Scan & Update\u2062, <b>not</b> a tag.';

    it('draws each name a text carries in its mark, as OptionName::marked() does in PHP', () => {
        expect(markedHtml(marked)).toBe('Press <span class="option-name">Install</span> beside <span class="option-name">Scan &amp; Update</span>, &lt;b&gt;not&lt;/b&gt; a tag.');
        expect(markedHtml('Plain & simple.')).toBe('Plain &amp; simple.');
    });

    it('reads the names as plain words for a toast, a tooltip, or an attribute', () => {
        expect(plainText(marked)).toBe('Press Install beside Scan & Update, <b>not</b> a tag.');
        expect(escapeHtml(marked)).toBe('Press Install beside Scan &amp; Update, &lt;b&gt;not&lt;/b&gt; a tag.');
    });
});

describe('optionNameHtml()', () => {
    it('sets the name in the option-name span, as OptionName::html() does in PHP', () => {
        expect(optionNameHtml('Quick Select Mode')).toBe('<span class="option-name">Quick Select Mode</span>');
    });

    it('escapes the name', () => {
        expect(optionNameHtml('Scan & Update')).toBe('<span class="option-name">Scan &amp; Update</span>');
    });

    it('keeps the no-break spaces of a Settings path', () => {
        expect(optionNameHtml(settingsPath('Media Table'))).toBe(`<span class="option-name">${settingsPath('Media Table')}</span>`);
    });
});

describe('settingsLinkHtml()', () => {
    it('draws the markup AppLink::html() draws, with the page name held inside the link', () => {
        expect(settingsLinkHtml('Media Table', '/settings/media-table?a=1&b=2')).toBe(
            '<span class="text-emphasis">Settings\u00A0→\u00A0<a class="reference-link" href="/settings/media-table?a=1&amp;b=2"'
            + ' aria-label="Settings\u00A0→\u00A0Media\u00A0Table">Media\u00A0Table</a></span>',
        );
    });
});

// escapeHtml

describe('isolate(), nameHtml() and pathHtml()', () => {
    it('wraps a name in a text between a first strong isolate and its pop', () => {
        expect(isolate('\u{202E}Films')).toBe('\u{2068}\u{202E}Films\u{2069}');
    });

    it('escapes a name inside an isolating element, as ViewEscape::name() does', () => {
        expect(nameHtml('\u{202E}Films <b>')).toBe('<bdi>\u{202E}Films &lt;b&gt;</bdi>');
    });

    it('isolates each name of a path and keeps its separators, as ViewEscape::shownPath() does', () => {
        expect(pathHtml('/media/\u{202E}Kids & Co/\u{2067}a.mkv'))
            .toBe('/<bdi>media</bdi>/<bdi>\u{202E}Kids &amp; Co</bdi>/<bdi data-bidi-close="\u{2069}">\u{2067}a.mkv</bdi>');
        expect(pathHtml('V:\\TV\\\\x')).toBe('<bdi>V:</bdi>\\<bdi>TV</bdi>\\\\<bdi>x</bdi>');
        expect(pathHtml('')).toBe('');
    });

    it('closes an isolate a name leaves open, and meets a stray pop, outside the text a reader copies', () => {
        expect(nameHtml('Mixed \u{202E}over and \u{2067}iso Folder'))
            .toBe('<bdi data-bidi-close="\u{2069}">Mixed \u{202E}over and \u{2067}iso Folder</bdi>');
        expect(nameHtml('\u{2066}a\u{2068}b')).toBe('<bdi data-bidi-close="\u{2069}\u{2069}">\u{2066}a\u{2068}b</bdi>');
        expect(nameHtml('a\u{2069}b')).toBe('<bdi data-bidi-open="\u{2068}">a\u{2069}b</bdi>');
        expect(nameHtml('\u{2067}a\u{2069}b')).toBe('<bdi>\u{2067}a\u{2069}b</bdi>');
        expect(pathHtml('/x/\u{202E}a\u{2067}b/c')).toBe('/<bdi>x</bdi>/<bdi data-bidi-close="\u{2069}">\u{202E}a\u{2067}b</bdi>/<bdi>c</bdi>');
    });

    it('closes an isolate a name in a text leaves open with marks of its own', () => {
        expect(isolate('a\u{2067}b')).toBe('\u{2068}a\u{2067}b\u{2069}\u{2069}');
        expect(isolate('a\u{2069}b')).toBe('\u{2068}\u{2068}a\u{2069}b\u{2069}');
    });

    it('isolates each name of a path in a text with its own marks', () => {
        expect(isolatePath('/a/\u{202E}b')).toBe('/\u{2068}a\u{2069}/\u{2068}\u{202E}b\u{2069}');
    });

    it('shows a path as it is once its markup is taken', () => {
        const path = '\\\\nas\\share/\u{202E}a\u{2067}b/<c>.srt';
        const holder = document.createElement('div');
        holder.innerHTML = pathHtml(path);
        expect(holder.textContent).toBe(path);
    });
});

describe('partsHtml() and setParts()', () => {
    it('writes each part as an escaped span with a space between, and leaves an empty part out', () => {
        expect(partsHtml(['2007', '', 'R&D', null, '3 files'])).toBe('<span>2007</span> <span>R&amp;D</span> <span>3 files</span>');
        expect(partsHtml([])).toBe('');
    });

    it('wraps parts that are already HTML, such as a chip, each in a span of its own, and leaves an empty part out', () => {
        expect(partsHtmlOf(['Drama', '', '<span class="badge">New</span>'])).toBe('<span>Drama</span> <span><span class="badge">New</span></span>');
    });

    it('fills an element with a line of its own that holds the parts, so the element keeps its own class', () => {
        const element = document.createElement('p');
        element.className = 'modal-header__subtitle';
        element.textContent = 'old';
        setParts(element, ['Sonarr', '', 'Media manager']);
        const line = element.firstElementChild;
        expect(element.className).toBe('modal-header__subtitle');
        expect(element.children).toHaveLength(1);
        expect(line?.className).toBe('parts');
        expect([...(line?.children ?? [])].map((span) => span.textContent)).toEqual(['Sonarr', 'Media manager']);
        expect(element.textContent).toBe('Sonarr Media manager');
        setParts(element, ['Sonarr'], {cut: true});
        expect(element.firstElementChild?.className).toBe('parts parts--cut');
        setParts(element, []);
        expect(element.childNodes).toHaveLength(0);
    });
});

describe('groupedFieldName()', () => {
    it('reads a field with its group as one name, and says a word at the seam once', () => {
        expect(groupedFieldName('Video', 'Width')).toBe('Video Width');
        expect(groupedFieldName('Audio', 'Track 2', 'Language')).toBe('Audio Track 2 Language');
        expect(groupedFieldName('File', 'File Size')).toBe('File Size');
        expect(groupedFieldName('Calc: Title', 'Title Avg Size')).toBe('Calc: Title Avg Size');
        expect(groupedFieldName('', 'Kind')).toBe('Kind');
        expect(groupedFieldName('File', 'Filename')).toBe('File Filename');
    });
});

describe('escapeHtml()', () => {
    it('escapes & as &amp;', () => {
        expect(escapeHtml('a & b')).toBe('a &amp; b');
    });

    it('escapes < as &lt;', () => {
        expect(escapeHtml('a < b')).toBe('a &lt; b');
    });

    it('escapes > as &gt;', () => {
        expect(escapeHtml('a > b')).toBe('a &gt; b');
    });

    it('escapes " as &quot;', () => {
        expect(escapeHtml('say "hello"')).toBe('say &quot;hello&quot;');
    });

    it("escapes ' as &#39;", () => {
        expect(escapeHtml("it's")).toBe('it&#39;s');
    });

    it('escapes all special characters in one string', () => {
        const input = '<div class="test">&</div>';
        const output = '&lt;div class=&quot;test&quot;&gt;&amp;&lt;/div&gt;';
        expect(escapeHtml(input)).toBe(output);
    });

    it('returns empty string for empty input', () => {
        expect(escapeHtml('')).toBe('');
    });

    it('converts numbers to strings without escaping', () => {
        expect(escapeHtml(42)).toBe('42');
    });

    it('does not double-escape already-escaped text', () => {
        // The function doesn't know about already-escaped text.
        // it re-escapes. This test documents that behavior.
        expect(escapeHtml('&amp;')).toBe('&amp;amp;');
    });

    it('handles strings with no special characters', () => {
        expect(escapeHtml('hello world')).toBe('hello world');
    });

    it('converts non-string values via String()', () => {
        expect(escapeHtml(null)).toBe('null');
        expect(escapeHtml(undefined)).toBe('undefined');
        expect(escapeHtml(true)).toBe('true');
    });
});

// extractErrorMessage

describe('extractErrorMessage()', () => {
    it('reads the message from a refused application request', () => {
        expect(extractErrorMessage({ok: false, message: 'Folder refused.'})).toBe('Folder refused.');
        expect(extractErrorMessage({ok: false, error: 'Primary error.', message: 'Secondary error.'})).toBe('Primary error.');
    });

    it('keeps a success message out of the error fallback', () => {
        expect(extractErrorMessage({ok: true, message: 'Saved.'}, 'Fallback.')).toBe('Fallback.');
    });

    it.each([{}, '<html>Bad gateway</html>'])('returns the fallback for an empty or non-JSON payload: %j', (payload) => {
        expect(extractErrorMessage(payload, 'The request could not be completed.')).toBe('The request could not be completed.');
    });

    it('says in whole sentences what happened and what to do, with no bare "Request failed."', () => {
        expect(NOT_REACHED).toBe('Tabularr’s server could not be reached. Check that Tabularr is still running and that this computer can reach it, then try again.');
        expect(NO_REASON).toBe('Tabularr’s server answered without saying what went wrong. Try again, and if it fails again, look on the Settings\u00A0→\u00A0Events page for the reason.');
    });

    it('keeps the page name Settings → Events on one line', () => {
        expect(NO_REASON).toContain(settingsPath('Events'));
    });

    it('returns fallback when payload is null', () => {
        expect(extractErrorMessage(null)).toBe(NOT_REACHED);
    });

    it('returns fallback when payload is undefined', () => {
        expect(extractErrorMessage(undefined)).toBe(NOT_REACHED);
    });

    it('returns fallback when payload is 0 (falsy)', () => {
        expect(extractErrorMessage(0)).toBe(NOT_REACHED);
    });

    it('returns string error property', () => {
        expect(extractErrorMessage({ error: 'Something went wrong' })).toBe('Something went wrong');
    });

    it('returns nested error.message', () => {
        expect(extractErrorMessage({ error: { message: 'Network timeout' } })).toBe('Network timeout');
    });

    it('returns fallback when error is empty string', () => {
        expect(extractErrorMessage({ error: '' })).toBe(NO_REASON);
    });

    it('returns fallback when error object has no message', () => {
        expect(extractErrorMessage({ error: {} })).toBe(NO_REASON);
    });

    it('uses custom fallback', () => {
        expect(extractErrorMessage(null, 'Custom error')).toBe('Custom error');
    });

    it('prefers error string over fallback', () => {
        expect(extractErrorMessage({ error: 'Real error' }, 'Fallback')).toBe('Real error');
    });

    it('returns nested message as string even when it is a number', () => {
        expect(extractErrorMessage({ error: { message: 404 } })).toBe('404');
    });

    it('returns fallback for a plain object without error key', () => {
        expect(extractErrorMessage({ status: 500 })).toBe(NO_REASON);
    });
});

// getDefaultPresetId

describe('getDefaultPresetId()', () => {
    afterEach(() => {
        delete window.mediaUiBootstrap;
    });

    /**
     * The one authority for "which preset is the default": the setting Settings, Media Table
     * holds, so the builders and the toolbar tag the same preset.
     */
    it('returns "" when the gate is "last_used"', () => {
        window.mediaUiBootstrap = { controlGates: { 'ui.default_filter_preset': 'last_used' } };
        expect(getDefaultPresetId('ui.default_filter_preset')).toBe('');
    });

    it('returns "" for the built-in sentinels and for an unset gate', () => {
        window.mediaUiBootstrap = {
            controlGates: { a: '__none__', b: '__all__', c: '' },
        };
        expect(getDefaultPresetId('a')).toBe('');
        expect(getDefaultPresetId('b')).toBe('');
        expect(getDefaultPresetId('c')).toBe('');
        expect(getDefaultPresetId('never-set')).toBe('');
    });

    it('returns "" when no bootstrap has been published at all', () => {
        expect(getDefaultPresetId('ui.default_column_preset')).toBe('');
    });

    it('returns the preset id the gate names', () => {
        window.mediaUiBootstrap = { controlGates: { 'ui.default_column_preset': '42' } };
        expect(getDefaultPresetId('ui.default_column_preset')).toBe('42');
    });
});

// Constants

describe('core constants', () => {
    it('SHOW_ALL_FILTER_PRESET_ID is "__none__"', () => {
        expect(SHOW_ALL_FILTER_PRESET_ID).toBe('__none__');
    });

    it('SIMPLE_COLUMN_PRESET_ID is "__none__"', () => {
        expect(SIMPLE_COLUMN_PRESET_ID).toBe('__none__');
    });

    it('UNSAVED_COLUMN_PRESET_ID is "__unsaved__"', () => {
        expect(UNSAVED_COLUMN_PRESET_ID).toBe('__unsaved__');
    });

    it('DETAIL_REQUEST_TIMEOUT_MS is 15000', () => {
        expect(DETAIL_REQUEST_TIMEOUT_MS).toBe(15000);
    });
});

describe('playedUrl', () => {
    it('says that a player asks, beside what the address already says', () => {
        expect(playedUrl('/ui/files/7/serve')).toBe('/ui/files/7/serve?play=1');
        expect(playedUrl('/ui/trash-copies/7/serve?v=2')).toBe('/ui/trash-copies/7/serve?v=2&play=1');
    });
});
