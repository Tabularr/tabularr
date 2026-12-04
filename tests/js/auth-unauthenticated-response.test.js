/**
 * Tests for handleUnauthenticatedResponse(). The shared 401 handler for the app's
 * hand-rolled fetch() call sites.
 *
 * Mirrors: web/assets/js/app/core.js
 *
 * Why this matters: the app has ~20 fetch() call sites that predate HTMX covering
 * their area. Without this helper an expired session turns each of them into a generic
 * "request failed" toast and the user has no idea they simply need to sign in again.
 */

import { describe, it, expect, beforeEach, vi } from 'vitest';
import { handleUnauthenticatedResponse, installFetchGuard } from 'app/core';

/**
 * jsdom refuses real navigation, so window.location is replaced with a recording stub.
 * @returns {{assign: import('vitest').Mock}}
 */
function stubLocation() {
    const assign = vi.fn();
    Object.defineProperty(window, 'location', {
        configurable: true,
        writable: true,
        value: { assign, href: 'http://localhost/media' },
    });
    return { assign };
}

/**
 * @param {number} status
 * @param {Record<string, string>} headers
 * @returns {Response}
 */
function responseWith(status, headers = {}) {
    return /** @type {Response} */ ({
        status,
        headers: { get: (name) => headers[name] ?? null },
    });
}

describe('handleUnauthenticatedResponse()', () => {
    let assign;

    beforeEach(() => {
        ({ assign } = stubLocation());
    });

    it('redirects to the HX-Redirect target on a 401', () => {
        const handled = handleUnauthenticatedResponse(
            responseWith(401, { 'HX-Redirect': '/login?returnUrl=%2Fmedia' }),
        );

        expect(handled).toBe(true);
        expect(assign).toHaveBeenCalledWith('/login?returnUrl=%2Fmedia');
    });

    it('falls back to /login when the 401 carries no header', () => {
        expect(handleUnauthenticatedResponse(responseWith(401))).toBe(true);
        expect(assign).toHaveBeenCalledWith('/login');
    });

    // The caller uses the return value to bail out before parsing a body that is not
    // there; a false negative here means a JSON.parse error on top of the logout.
    it('reports that it took over so the caller stops', () => {
        expect(handleUnauthenticatedResponse(responseWith(401))).toBe(true);
    });

    it('ignores a successful response', () => {
        expect(handleUnauthenticatedResponse(responseWith(200))).toBe(false);
        expect(assign).not.toHaveBeenCalled();
    });

    // 403 is a CSRF/permission failure, not an expired session. Redirecting there
    // would bounce the user to a login page they are already past.
    it('ignores a 403', () => {
        expect(handleUnauthenticatedResponse(responseWith(403))).toBe(false);
        expect(assign).not.toHaveBeenCalled();
    });

    it('ignores a 500', () => {
        expect(handleUnauthenticatedResponse(responseWith(500))).toBe(false);
        expect(assign).not.toHaveBeenCalled();
    });

    it('tolerates a null or malformed response without throwing', () => {
        expect(handleUnauthenticatedResponse(/** @type {*} */ (null))).toBe(false);
        expect(handleUnauthenticatedResponse(/** @type {*} */ ({ status: 401 }))).toBe(true);
        expect(assign).toHaveBeenCalledWith('/login');
    });
});

describe('installFetchGuard()', () => {
    let assign;

    beforeEach(() => {
        ({ assign } = stubLocation());
        delete window.__fetchGuardInstalled;
    });

    it('redirects when any fetch() call site gets a 401', async () => {
        window.fetch = vi.fn().mockResolvedValue(
            responseWith(401, { 'HX-Redirect': '/login?returnUrl=%2Fapi%2Fmedia' }),
        );
        installFetchGuard();

        await window.fetch('/ui/media');

        expect(assign).toHaveBeenCalledWith('/login?returnUrl=%2Fapi%2Fmedia');
    });

    // The wrapper must not swallow the response. Callers still parse it, and a
    // guard that ate the body would break every ordinary request.
    it('passes a successful response through untouched', async () => {
        const ok = responseWith(200);
        window.fetch = vi.fn().mockResolvedValue(ok);
        installFetchGuard();

        await expect(window.fetch('/ui/media')).resolves.toBe(ok);
        expect(assign).not.toHaveBeenCalled();
    });

    it('returns the 401 response to the caller as well as redirecting', async () => {
        const unauthorized = responseWith(401);
        window.fetch = vi.fn().mockResolvedValue(unauthorized);
        installFetchGuard();

        await expect(window.fetch('/ui/media')).resolves.toBe(unauthorized);
    });

    it('forwards the caller arguments unchanged', async () => {
        const inner = vi.fn().mockResolvedValue(responseWith(200));
        window.fetch = inner;
        installFetchGuard();

        const init = { method: 'POST', headers: { 'X-CSRF-Token': 't' } };
        await window.fetch('/ui/media/scan-path', init);

        expect(inner).toHaveBeenCalledWith('/ui/media/scan-path', init);
    });

    // A double install would redirect twice and wrap the wrapper.
    it('is idempotent', async () => {
        const inner = vi.fn().mockResolvedValue(responseWith(401));
        window.fetch = inner;
        installFetchGuard();
        const afterFirst = window.fetch;
        installFetchGuard();

        expect(window.fetch).toBe(afterFirst);

        await window.fetch('/ui/media');
        expect(assign).toHaveBeenCalledTimes(1);
    });
});
