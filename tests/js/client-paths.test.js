/**
 * Tests for client-paths.js. The browser mirror of MountMap / PathDisplay.
 *
 * The distinction under test: `toClientPath()` always translates (it backs the explicit
 * "Copy client path" action), while `displayPath()` only translates when the user chose
 * client-form display. Conflating the two would either break the copy action or make the
 * display setting do nothing.
 *
 * Mirrors: web/assets/js/app/client-paths.js
 */

import { describe, it, expect, afterEach } from 'vitest';
import {
    normalizeServerPath,
    pathBaseName,
    pathSegments,
    clientFilesystem,
    clientMounts,
    displayPath,
    displaySeparator,
    forDisplay,
    hasClientMounts,
    isClientPathDisplay,
    browserSystemName,
    clientPathHeading,
    toClientPath,
} from 'app/client-paths';
import pathDisplayVectors from '../Fixtures/path-display-vectors.json';
import pathDisplayVectorsPosix from '../Fixtures/path-display-vectors-posix.json';

/** @param {Record<string,string>|string} map */
const publishMounts = (map) => {
    document.body.dataset.clientMounts = typeof map === 'string' ? map : JSON.stringify(map);
};

/** @param {string} mode */
const publishMode = (mode) => {
    document.body.dataset.pathDisplay = mode;
};

/** @param {string} filesystem */
const publishFilesystem = (filesystem) => {
    document.body.dataset.clientFilesystem = filesystem;
};

afterEach(() => {
    delete document.body.dataset.clientMounts;
    delete document.body.dataset.clientFilesystem;
    delete document.body.dataset.pathDisplay;
});

describe('clientMounts()', () => {
    it('returns an empty map when the layout published none', () => {
        expect(clientMounts()).toEqual({});
        expect(hasClientMounts()).toBe(false);
    });

    it('reads the map published by the layout', () => {
        publishMounts({ 'z:': '/srv/library/media' });
        expect(clientMounts()).toEqual({ 'z:': '/srv/library/media' });
        expect(hasClientMounts()).toBe(true);
    });

    it('survives malformed JSON without throwing', () => {
        publishMounts('{not json');
        expect(clientMounts()).toEqual({});
    });
});

describe('toClientPath()', () => {
    it('translates regardless of the display mode', () => {
        publishMounts({ 'z:': '/srv/library/media' });
        publishMode('server');
        // The "Copy client path" action means "client form" whatever the display says.
        expect(toClientPath('/srv/library/media/Movies/X')).toBe('z:\\Movies\\X');
    });

    it('leaves an unmapped path untouched', () => {
        publishMounts({ 'z:': '/srv/library/media' });
        expect(toClientPath('/srv/other/X')).toBe('/srv/other/X');
    });

    // The same rule is implemented in PHP (MountMap::mapServerToClient); both sides
    // assert every case in the shared fixture so they cannot drift apart. Editing the
    // rule here without editing the fixture, or vice versa, fails one of the suites.
    it('matches the shared PHP/JS translation vectors', () => {
        publishMounts(pathDisplayVectors.mounts);
        publishFilesystem(pathDisplayVectors.client_filesystem);
        for (const { why, server, client } of pathDisplayVectors.cases) {
            expect(toClientPath(server), `${why} (${server})`).toBe(client);
        }
    });

    it('uses POSIX roots and separators when configured', () => {
        publishFilesystem('posix');
        publishMounts({'/mnt/media': '/srv/media'});

        expect(clientFilesystem()).toBe('posix');
        expect(toClientPath('/srv/media/Movies/X')).toBe('/mnt/media/Movies/X');
    });

    // The posix companion of the fixture above. Same anti-drift gate for the
    // client_filesystem=posix rules (forward-slash output, no case folding).
    it('matches the shared PHP/JS posix translation vectors', () => {
        publishMounts(pathDisplayVectorsPosix.mounts);
        publishFilesystem(pathDisplayVectorsPosix.client_filesystem);
        for (const { why, server, client } of pathDisplayVectorsPosix.cases) {
            expect(toClientPath(server), `${why} (${server})`).toBe(client);
        }
    });
});

describe('isClientPathDisplay()', () => {
    it('is false when the layout published nothing', () => {
        expect(isClientPathDisplay()).toBe(false);
    });

    it('is false in server mode and true in client mode', () => {
        publishMode('server');
        expect(isClientPathDisplay()).toBe(false);
        publishMode('client');
        expect(isClientPathDisplay()).toBe(true);
    });
});

// The JS half of PathNormalizer::forDisplay(). The two implementations decide the
// same way, so a path rendered by a server partial and the same path rebuilt by
// path-nav.js read identically.
describe('forDisplay()', () => {
    it('settles a Windows path on one separator', () => {
        expect(forDisplay('C:\\ProgramData\\Tabularr/logs')).toBe('C:\\ProgramData\\Tabularr\\logs');
        expect(forDisplay('D:/Media/Movies')).toBe('D:\\Media\\Movies');
        expect(forDisplay('\\\\nas\\media/Movies')).toBe('\\\\nas\\media\\Movies');
    });

    it('is idempotent', () => {
        expect(forDisplay(forDisplay('D:/Media/Movies'))).toBe('D:\\Media\\Movies');
    });

    // One-way on purpose: a backslash is a legal POSIX filename character, so
    // rewriting one would name a different file.
    it('never rewrites a POSIX path', () => {
        expect(forDisplay('/media/tv/Show')).toBe('/media/tv/Show');
        expect(forDisplay('/media/AC\\DC/Live.mkv')).toBe('/media/AC\\DC/Live.mkv');
        expect(forDisplay('//nas/media/Movies')).toBe('//nas/media/Movies');
        expect(forDisplay('media/tv/Show')).toBe('media/tv/Show');
    });

    // A server on Windows stores a share typed as \\nas\media as //nas/media, so the page shows
    // it with backslashes again. Anywhere else a // path is a path of its own.
    it('shows a // share with backslashes where the server runs on Windows', () => {
        document.body.dataset.serverWindows = '1';
        try {
            expect(forDisplay('//nas/media/Movies')).toBe('\\\\nas\\media\\Movies');
            expect(displaySeparator('//nas/media')).toBe('\\');
            expect(forDisplay('/media/tv')).toBe('/media/tv');
        } finally {
            document.body.dataset.serverWindows = '0';
        }
        expect(forDisplay('//nas/media/Movies')).toBe('//nas/media/Movies');
        expect(displaySeparator('//nas/media')).toBe('/');
    });

    it('handles empty and non-string input without throwing', () => {
        expect(forDisplay('')).toBe('');
        // @ts-expect-error deliberately passing a non-string, as a dataset read might.
        expect(forDisplay(null)).toBe('');
    });

    it('reports the separator a path should be shown with', () => {
        expect(displaySeparator('D:/Media')).toBe('\\');
        expect(displaySeparator('D:')).toBe('\\');
        expect(displaySeparator('\\\\nas\\media')).toBe('\\');
        expect(displaySeparator('/mnt/media')).toBe('/');
        expect(displaySeparator('media/tv')).toBe('/');
    });
});

describe('displayPath()', () => {
    it('is an identity in server mode', () => {
        publishMounts({ 'z:': '/srv/library/media' });
        publishMode('server');
        expect(displayPath('/srv/library/media/Movies/X')).toBe('/srv/library/media/Movies/X');
    });

    // Server mode is "do not translate", not "do not format": a Windows server's
    // own paths still have to read consistently.
    it('settles separators in server mode too', () => {
        publishMode('server');
        expect(displayPath('D:/Media/Movies')).toBe('D:\\Media\\Movies');
    });

    it('translates in client mode', () => {
        publishMounts({ 'z:': '/srv/library/media' });
        publishMode('client');
        expect(displayPath('/srv/library/media/Movies/X')).toBe('z:\\Movies\\X');
    });

    it('is an identity in client mode when no mounts are configured', () => {
        publishMode('client');
        expect(displayPath('/srv/library/media/Movies/X')).toBe('/srv/library/media/Movies/X');
    });

    it('is an identity when the layout published no mode at all', () => {
        publishMounts({ 'z:': '/srv/library/media' });
        expect(displayPath('/srv/library/media/Movies/X')).toBe('/srv/library/media/Movies/X');
    });

    it('uses native Windows separators without changing server-form navigation values', () => {
        publishMounts({ 'z:': '/srv/library/media' });
        publishMode('client');
        expect(displayPath('/srv/library/media/A/B')).toBe('z:\\A\\B');
    });

    it('handles empty and non-string input without throwing', () => {
        publishMode('client');
        expect(displayPath('')).toBe('');
        // @ts-expect-error deliberately passing a non-string, as a dataset read might.
        expect(displayPath(null)).toBe('');
    });
});

describe('canonical server paths', () => {
    it.each([
        [' T:\\Movies\\ ', 'T:/Movies'],
        ['/media/Movies///', '/media/Movies'],
        ['/', ''],
        ['', ''],
        ['/media/Movies.v1', '/media/Movies.v1'],
        ['//nas/media/', '//nas/media'],
    ])('normalizes %s to %s', (value, expected) => {
        expect(normalizeServerPath(value)).toBe(expected);
        expect(normalizeServerPath(expected)).toBe(expected);
    });
});

describe('clientPathHeading()', () => {
    it("names the browser's system from its own platform", () => {
        expect(browserSystemName({platform: 'Win32'})).toBe('Windows');
        expect(browserSystemName({platform: 'MacIntel'})).toBe('macOS');
        expect(browserSystemName({platform: 'Linux x86_64'})).toBe('Linux');
        expect(browserSystemName({userAgentData: {platform: 'Windows'}, platform: 'Linux x86_64'})).toBe('Windows');
        expect(browserSystemName({userAgentData: {platform: 'macOS'}})).toBe('macOS');
        expect(browserSystemName({platform: 'Linux armv8l', userAgentData: {platform: 'Android'}})).toBe('');
        expect(browserSystemName(undefined)).toBe('');
    });

    it("heads the client's paths with Client and the browser's system", () => {
        expect(clientPathHeading({platform: 'Win32'})).toBe('Client (Windows)');
        expect(clientPathHeading({platform: 'MacIntel'})).toBe('Client (macOS)');
        expect(clientPathHeading({platform: 'Linux x86_64'})).toBe('Client (Linux)');
    });

    it('reads Client alone for a browser whose system the platform does not name', () => {
        expect(clientPathHeading({platform: 'Linux armv8l', userAgentData: {platform: 'Android'}})).toBe('Client');
    });
});

/**
 * A backslash is a character a Linux or macOS name may hold, so a path the server stores with
 * forward slashes keeps it, while a path in the Windows form turns it into a slash, as
 * PathNormalizer::toUnix() does.
 */
describe('a backslash in a name', () => {
    it('stays in a POSIX path and turns in a Windows-form path', () => {
        expect(normalizeServerPath('/srv/tv/Back\\Slash Show/')).toBe('/srv/tv/Back\\Slash Show');
        expect(normalizeServerPath('C:\\Media\\TV\\')).toBe('C:/Media/TV');
        expect(normalizeServerPath('\\\\nas\\media')).toBe('//nas/media');
    });

    it('splits a path at its separators only', () => {
        expect(pathSegments('/srv/tv/Back\\Slash Show/Part\\One.mkv')).toEqual(['srv', 'tv', 'Back\\Slash Show', 'Part\\One.mkv']);
        expect(pathBaseName('/srv/tv/Back\\Slash Show/Part\\One.mkv')).toBe('Part\\One.mkv');
        expect(pathBaseName('C:\\TV\\Show\\')).toBe('Show');
        expect(pathBaseName('/')).toBe('');
        // A server on Windows reads every backslash as a separator, as PathNormalizer::toUnix() does there.
        document.body.dataset.serverWindows = '1';
        try {
            expect(pathBaseName('TV\\Show')).toBe('Show');
        } finally {
            delete document.body.dataset.serverWindows;
        }
    });
});
