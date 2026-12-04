/**
 * Tests for debug.js. Namespaced, leveled console logging with localStorage-backed
 * per-channel overrides.
 *
 * Mirrors: web/assets/js/app/debug.js
 */

import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import {
    createLogger,
    enableDebugChannel,
    disableDebugChannel,
    resetDebugChannels,
    listDebugChannels,
} from 'app/debug';

describe('debug logging channels', () => {
    /** @type {ReturnType<typeof vi.spyOn>} */
    let logSpy;
    /** @type {ReturnType<typeof vi.spyOn>} */
    let warnSpy;
    /** @type {ReturnType<typeof vi.spyOn>} */
    let errorSpy;
    /** @type {ReturnType<typeof vi.spyOn>} */
    let infoSpy;

    beforeEach(() => {
        resetDebugChannels();
        localStorage.clear();
        logSpy = vi.spyOn(console, 'log').mockImplementation(() => {});
        warnSpy = vi.spyOn(console, 'warn').mockImplementation(() => {});
        errorSpy = vi.spyOn(console, 'error').mockImplementation(() => {});
        infoSpy = vi.spyOn(console, 'info').mockImplementation(() => {});
    });

    afterEach(() => {
        vi.restoreAllMocks();
        resetDebugChannels();
    });

    it('a fresh channel is silent at debug/verbose/info but shows warning/error', () => {
        const log = createLogger('test-defaults', 'Default-level behavior');

        log.debug('should not appear');
        log.verbose('should not appear');
        log.info('should not appear');
        expect(logSpy).not.toHaveBeenCalled();
        expect(infoSpy).not.toHaveBeenCalled();

        log.warning('should appear');
        log.error('should appear');
        expect(warnSpy).toHaveBeenCalledWith('[test-defaults]', 'should appear');
        expect(errorSpy).toHaveBeenCalledWith('[test-defaults]', 'should appear');
    });

    it('enableDebugChannel(channel) makes debug-level logs visible', () => {
        const log = createLogger('test-enable');
        enableDebugChannel('test-enable');

        log.debug('now visible');

        expect(logSpy).toHaveBeenCalledWith('[test-enable]', 'now visible');
    });

    it('enableDebugChannel(channel, level) sets an explicit threshold', () => {
        const log = createLogger('test-explicit-level');
        enableDebugChannel('test-explicit-level', 'info');

        log.debug('below threshold, hidden');
        log.verbose('below threshold, hidden');
        log.info('at threshold, visible');

        expect(logSpy).not.toHaveBeenCalled();
        expect(infoSpy).toHaveBeenCalledWith('[test-explicit-level]', 'at threshold, visible');
    });

    it('rejects an unknown level name without throwing', () => {
        expect(() => enableDebugChannel('test-bad-level', 'not-a-real-level')).not.toThrow();
        expect(warnSpy).toHaveBeenCalled();
    });

    it('disableDebugChannel(channel) resets it back to the quiet default', () => {
        const log = createLogger('test-disable');
        enableDebugChannel('test-disable');
        log.debug('visible while enabled');
        expect(logSpy).toHaveBeenCalledTimes(1);

        disableDebugChannel('test-disable');
        log.debug('hidden again after disable');
        expect(logSpy).toHaveBeenCalledTimes(1); // no new call
    });

    it('resetDebugChannels() clears every override', () => {
        const logA = createLogger('test-reset-a');
        const logB = createLogger('test-reset-b');
        enableDebugChannel('test-reset-a');
        enableDebugChannel('test-reset-b');

        resetDebugChannels();

        logA.debug('hidden');
        logB.debug('hidden');
        expect(logSpy).not.toHaveBeenCalled();
    });

    it('enableDebugChannel writes the override to localStorage so it survives a reload', () => {
        enableDebugChannel('test-persist', 'verbose');

        const stored = JSON.parse(localStorage.getItem('jsDebugChannels'));
        expect(stored['test-persist']).toBe('verbose');
    });

    it('resetDebugChannels clears the localStorage entry, not just the in-memory cache', () => {
        enableDebugChannel('test-persist-reset', 'verbose');
        resetDebugChannels();

        const stored = JSON.parse(localStorage.getItem('jsDebugChannels'));
        expect(stored['test-persist-reset']).toBeUndefined();
    });

    it('listDebugChannels() reports the registered channel, its level, and whether it is overridden', () => {
        createLogger('test-list', 'A channel used only in this test');
        enableDebugChannel('test-list', 'verbose');

        const rows = listDebugChannels();
        const row = rows.find((r) => r.channel === 'test-list');

        expect(row).toEqual({
            channel: 'test-list',
            level: 'verbose',
            overridden: true,
            description: 'A channel used only in this test',
        });
    });

    it('listDebugChannels() marks an unconfigured channel as not overridden, at the default level', () => {
        createLogger('test-list-default');

        const rows = listDebugChannels();
        const row = rows.find((r) => r.channel === 'test-list-default');

        expect(row.overridden).toBe(false);
        expect(row.level).toBe('warning');
    });

    it('createLogger() called twice for the same channel keeps the first description', () => {
        createLogger('test-dup', 'first description');
        createLogger('test-dup', 'second description (ignored)');

        const row = listDebugChannels().find((r) => r.channel === 'test-dup');
        expect(row.description).toBe('first description');
    });
});
