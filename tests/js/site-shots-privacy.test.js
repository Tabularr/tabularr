/**
 * Tests for the website shot runner's privacy rules and its showcase check.
 *
 * Mirrors: site/shots/privacy.mjs and site/shots/showcase.mjs
 *
 * The addresses come from the documentation ranges of RFC 5737 and RFC 3849, and every name
 * and path is made up.
 */

import {describe, expect, it} from 'vitest';
import {findPrivateText, isAllowedHost, privacyFindings} from '../../site/shots/privacy.mjs';
import {SHOWCASE_MARKER, showcaseProblem} from '../../site/shots/showcase.mjs';

const rules = (text) => findPrivateText(text).map(({rule, match}) => `${rule}: ${match}`);

describe('findPrivateText', () => {
    it.each([
        ['Connected to 192.0.2.10.', 'an IPv4 address: 192.0.2.10'],
        ['http://198.51.100.7:8989/', 'an IPv4 address: 198.51.100.7'],
        ['Listening on 2001:db8:0:0:0:0:0:1', 'an IPv6 address: 2001:db8:0:0:0:0:0:1'],
        ['Bound to ::1 and fe80::1', 'an IPv6 address: ::1'],
        ['https://media-box.lan/web', 'a host name: media-box.lan'],
        ['Plex answers at plex-host:32400', 'a host name: plex-host:32400'],
        ['Mail admin@files.internal', 'a host name: files.internal'],
        ['Copied to D:\\Shows', 'a drive letter path: D:\\'],
        ['\\\\files\\shows\\Season 01', 'a network share path: \\\\files\\'],
        ['Saved in ~/Videos/', 'a personal path: ~/'],
        ['/home/viewer/show.mkv', 'a personal path: /home/viewer/show.mkv'],
        ['Data root /var/lib/app', 'a path outside /media: /var/lib/app'],
        ['(/Users/viewer)', 'a personal path: /Users/viewer)'],
        ['Folder/home/viewer/Movies', 'a personal path: Folder/home/viewer/Movies'],
        ['Movies/mnt/disk1/films', 'a path outside /media: Movies/mnt/disk1/films'],
        ['Path/Volumes/Shows', 'a path outside /media: Path/Volumes/Shows'],
        ['Library /media/Series, Folder/home/viewer', 'a personal path: Folder/home/viewer'],
        ['Open file:///home/viewer/show.mkv', 'a file address: file:///home/viewer/show.mkv'],
    ])('finds the private part of %j', (text, expected) => {
        expect(rules(text)).toContain(expected);
    });

    it.each([
        '/media/Series/Aster Station (2024) {tvdb-1}/Season 01/Aster Station - S01E01.mkv',
        '/media',
        'http://sonarr.example:8989 and https://example/ and http://localhost:7676/settings',
        'localhost:8811',
        'Aster.Station.S01E01.1080p.WEB-DL.x265-GROUP.mkv',
        '00:12:30,450 --> 00:12:33,100',
        '1920x960, 2:1 · 24 fps · BT.709 · 1.34 Mb/s · x265 3.5',
        'Version 0.1.0.8553-beta',
        'Series / TV Shows / Season 01',
        'Read and/or write, N/A, 3/4 done',
        'App\\Cache::add failed',
        'e.g. Dr. Who, U.S. release',
        'Folder/media/Series/Aster Station (2024)',
        '/media/Series/Aster Station/Users/notes',
        'file:///media/Series/show.mkv',
        'Sunrise/Sunset, Home/Away',
    ])('passes %j', (text) => {
        expect(rules(text)).toEqual([]);
    });

    it('names each finding once across the texts of a shot', () => {
        expect(privacyFindings(['http://media-box.lan:8989', 'media-box.lan', 'clean'])).toEqual([
            'a host name: "media-box.lan"',
        ]);
    });

    it('allows localhost and the reserved example domain only', () => {
        expect(['localhost', 'example', 'plex.example', 'Sonarr.Example.', 'example.com', 'tabularr.example.com', 'api.themoviedb.org'].every(isAllowedHost)).toBe(true);
        expect(['example.lan', 'notexample.com', 'example.com.lan', 'localhost.lan', 'media-box', 'themoviedb.org', 'api.themoviedb.org.lan'].some(isAllowedHost)).toBe(false);
    });
});

describe('showcaseProblem', () => {
    const status = (caller) => ({data: {version: '0.1.0', caller}});

    it('passes the showcase token', () => {
        expect(showcaseProblem(200, status({type: 'token', label: SHOWCASE_MARKER, scopes: ['system:read']}))).toBeNull();
    });

    it('passes the showcase token of an app that names the caller kind as kind', () => {
        expect(showcaseProblem(200, status({kind: 'token', label: SHOWCASE_MARKER, scopes: ['system:read']}))).toBeNull();
    });

    it.each([
        [401, null, /answered 401/],
        [403, null, /answered 403/],
        [200, status({type: 'token', label: 'Home scripts', scopes: []}), /label is "Home scripts"/],
        [200, status({type: 'session', label: SHOWCASE_MARKER, scopes: []}), /label is/],
        [200, status({kind: 'session', label: SHOWCASE_MARKER, scopes: []}), /label is/],
        [200, {data: {}}, /label is ""/],
        [200, null, /label is ""/],
    ])('refuses an answer of %i', (code, body, message) => {
        expect(showcaseProblem(code, body)).toMatch(message);
    });
});
