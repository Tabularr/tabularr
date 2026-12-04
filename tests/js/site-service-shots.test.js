/**
 * The privacy gate over the shots the website takes from another service, such as a Discord or
 * ntfy message, which no showcase scenario takes.
 *
 * Mirrors: site/shots/service-shots.json
 *
 * Each entry records the text its card showed when it was taken, so the website's privacy rules
 * read it here on every run, as the runner reads a scenario's page before its capture.
 */

import fs from 'node:fs';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {describe, expect, it} from 'vitest';
import {privacyFindings} from '../../site/shots/privacy.mjs';

const LIST = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../site/shots/service-shots.json');
const entries = JSON.parse(fs.readFileSync(LIST, 'utf8'));

describe('service-shots.json', () => {
    it('lists at least one shot', () => {
        expect(entries.length).toBeGreaterThan(0);
    });

    it.each(entries.map((entry) => [entry.name, entry]))('%s shows nothing the website may never show', (name, entry) => {
        expect(typeof entry.text).toBe('string');
        expect(entry.text.trim()).not.toBe('');
        expect(privacyFindings([entry.text])).toEqual([]);
    });

    it('would fail an entry whose text names a host or a path outside /media', () => {
        expect(privacyFindings(['Open http://media-box.lan:7676/ for /home/viewer/show.mkv'])).not.toEqual([]);
    });
});
