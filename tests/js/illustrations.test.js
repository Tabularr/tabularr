/**
 * Tests for illustrations.js. The helper that picks a random URL from a
 * pool published by the server (SettingsRegistry::ILLUSTRATION_POOLS →
 * window.mediaUiBootstrap.illustrations).
 *
 * Mirrors: web/assets/js/app/illustrations.js
 */

import { describe, it, expect, afterEach } from 'vitest';
import { randomIllustration } from 'app/illustrations';

const POOL = {
    confirm_warning: ['/assets/img/robot/warning-box.svg', '/assets/img/robot/warning-tape.svg'],
};

afterEach(() => {
    // Restore the setup.js default (empty illustrations) between tests.
    window.mediaUiBootstrap.illustrations = {};
});

describe('randomIllustration', () => {
    it('returns a URL from the named pool', () => {
        window.mediaUiBootstrap.illustrations = POOL;
        for (let i = 0; i < 20; i++) {
            const url = randomIllustration('confirm_warning');
            expect(POOL.confirm_warning).toContain(url);
        }
    });

    it('returns "" for an unknown pool key', () => {
        window.mediaUiBootstrap.illustrations = POOL;
        expect(randomIllustration('not.a.real.pool')).toBe('');
    });

    it('returns "" for an empty pool', () => {
        window.mediaUiBootstrap.illustrations = { confirm_warning: [] };
        expect(randomIllustration('confirm_warning')).toBe('');
    });

    it('returns "" when illustrations is not published at all', () => {
        delete window.mediaUiBootstrap.illustrations;
        expect(randomIllustration('confirm_warning')).toBe('');
    });
});
