/**
 * Tests for clipboard.js. CopyTextToClipboard and its icon-flash feedback.
 *
 * Mirrors: web/assets/js/app/clipboard.js
 */

import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { copyText, copyTextToClipboard } from 'app/clipboard';
import {readFileSync, readdirSync} from 'node:fs';
import {join, relative} from 'node:path';

describe('copyTextToClipboard()', () => {
    let btn;

    beforeEach(() => {
        vi.useFakeTimers();
        btn = document.createElement('button');
        btn.innerHTML = '<i class="fa-solid fa-copy"></i>';
        document.body.appendChild(btn);
        // jsdom has neither execCommand nor a secure-context clipboard.
        document.execCommand = vi.fn(() => true);
        Object.defineProperty(window, 'isSecureContext', { configurable: true, value: false });
    });

    afterEach(() => {
        vi.useRealTimers();
        btn.remove();
        delete document.execCommand;
    });

    it('does nothing for empty text', () => {
        copyTextToClipboard(btn, '');
        expect(document.execCommand).not.toHaveBeenCalled();
        expect(btn.innerHTML).toContain('fa-copy');
    });

    it('falls back to execCommand in a non-secure context and flashes a check', () => {
        copyTextToClipboard(btn, 'hello');
        expect(document.execCommand).toHaveBeenCalledWith('copy');
        expect(btn.innerHTML).toContain('fa-check');

        vi.advanceTimersByTime(1500);
        expect(btn.innerHTML).toContain('fa-copy'); // original restored
    });

    it('flashes an X when the legacy copy fails', () => {
        document.execCommand = vi.fn(() => false);
        copyTextToClipboard(btn, 'hello');
        expect(btn.innerHTML).toContain('fa-xmark');

        vi.advanceTimersByTime(1500);
        expect(btn.innerHTML).toContain('fa-copy');
    });

    // Regression: the pre-flash innerHTML was captured per CALL, so a rapid
    // second click captured the check icon as the "original" and restored
    // THAT after its timer. The button stayed a checkmark forever.
    it('rapid double-click still restores the true original icon', () => {
        copyTextToClipboard(btn, 'hello');
        expect(btn.innerHTML).toContain('fa-check');

        vi.advanceTimersByTime(300);
        copyTextToClipboard(btn, 'hello'); // second click mid-flash

        vi.advanceTimersByTime(5000); // let every timer fire
        expect(btn.innerHTML).toContain('fa-copy');
        expect(btn.innerHTML).not.toContain('fa-check');
    });

    it('leaves no stray textarea in the DOM after the legacy copy', () => {
        copyTextToClipboard(btn, 'hello');
        expect(document.querySelector('textarea')).toBeNull();
    });
});

/**
 * The primitive behind the button helper, for callers that report the outcome
 * themselves (the tag-export dialog writes it into the modal footer). Its whole
 * reason to exist is that reaching for `navigator.clipboard.writeText` directly
 * throws on a plain-HTTP LAN address, where `navigator.clipboard` is
 * `undefined`. So Copy did nothing at all and said nothing either.
 */
describe('copyText()', () => {
    beforeEach(() => {
        document.execCommand = vi.fn(() => true);
        Object.defineProperty(window, 'isSecureContext', { configurable: true, value: false });
    });

    afterEach(() => {
        delete document.execCommand;
    });

    it('returns false for empty text without touching the clipboard', async () => {
        await expect(copyText('')).resolves.toBe(false);
        expect(document.execCommand).not.toHaveBeenCalled();
    });

    it('falls back to execCommand outside a secure context', async () => {
        await expect(copyText('hello')).resolves.toBe(true);
        expect(document.execCommand).toHaveBeenCalledWith('copy');
    });

    it('reports failure rather than throwing when the fallback is refused', async () => {
        document.execCommand = vi.fn(() => false);
        await expect(copyText('hello')).resolves.toBe(false);
    });

    it('prefers the Clipboard API in a secure context', async () => {
        const writeText = vi.fn(() => Promise.resolve());
        Object.defineProperty(window, 'isSecureContext', { configurable: true, value: true });
        Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } });

        await expect(copyText('hello')).resolves.toBe(true);
        expect(writeText).toHaveBeenCalledWith('hello');
        expect(document.execCommand).not.toHaveBeenCalled();

        delete navigator.clipboard;
    });

    it('falls back when a secure-context write is rejected', async () => {
        const writeText = vi.fn(() => Promise.reject(new Error('denied')));
        Object.defineProperty(window, 'isSecureContext', { configurable: true, value: true });
        Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } });

        await expect(copyText('hello')).resolves.toBe(true);
        expect(document.execCommand).toHaveBeenCalledWith('copy');

        delete navigator.clipboard;
    });
});

describe('copyText() legacy cleanup', () => {
    beforeEach(() => {
        vi.stubGlobal('isSecureContext', false);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        delete document.execCommand;
    });

    it('reports the browser answer and leaves no scratch element behind', async () => {
        document.execCommand = vi.fn(() => {
            const textarea = document.querySelector('textarea');
            expect(textarea.value).toBe('hello');
            expect(document.activeElement).toBe(textarea);
            expect(textarea.selectionStart).toBe(0);
            expect(textarea.selectionEnd).toBe(5);
            return true;
        });
        await expect(copyText('hello')).resolves.toBe(true);
        expect(document.querySelector('textarea')).toBeNull();
    });

    it('reports a refusal rather than throwing', async () => {
        document.execCommand = vi.fn(() => { throw new Error('not allowed'); });
        await expect(copyText('hello')).resolves.toBe(false);
        expect(document.querySelector('textarea')).toBeNull();
    });
});

/** Collects every JavaScript module below the app directory. */
function appSources(directory) {
    return readdirSync(directory, {withFileTypes: true}).flatMap((entry) => {
        const path = join(directory, entry.name);
        if (entry.isDirectory()) return appSources(path);
        return entry.name.endsWith('.js') ? [path] : [];
    });
}

const TEXT_CLIPBOARD = /\bnavigator\s*\.\s*clipboard\s*\.\s*writeText\b|\.\s*execCommand\s*\(\s*["'`]copy["'`]/;

describe('text clipboard ownership', () => {
    const root = join(process.cwd(), 'web/assets/js/app');

    it('has app sources and finds the clipboard authority', () => {
        const sources = appSources(root);
        expect(sources.length).toBeGreaterThan(150);
        expect(sources).toContain(join(root, 'clipboard.js'));
        expect(TEXT_CLIPBOARD.test(readFileSync(join(root, 'clipboard.js'), 'utf8'))).toBe(true);
    });

    it.each([
        'navigator.clipboard.writeText("text");',
        "navigator . clipboard . writeText('text');",
        'document.execCommand("copy");',
        "document.execCommand('copy');",
        'document.execCommand(`copy`);',
    ])('detects a second text copy path: %s', (source) => {
        expect(TEXT_CLIPBOARD.test(source)).toBe(true);
    });

    it('keeps all text clipboard access in clipboard.js', () => {
        const offenders = appSources(root)
            .filter((path) => path !== join(root, 'clipboard.js'))
            .filter((path) => TEXT_CLIPBOARD.test(readFileSync(path, 'utf8')))
            .map((path) => relative(root, path));
        expect(offenders).toEqual([]);
    });
});
