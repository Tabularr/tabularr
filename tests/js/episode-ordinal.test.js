import {describe, expect, it} from 'vitest';
import cases from '../Fixtures/episode-codes.json';
import {episodeOrdinalLabel, episodeOrdinalValue} from '../../web/assets/js/app/episode-ordinal.js';

describe('episode ordinal', () => {
    it.each(cases.episode)('writes season %s episode %s as %s, as EpisodeCode does', (season, episode, code) => {
        expect(episodeOrdinalLabel(episodeOrdinalValue(code))).toBe(code);
        expect(episodeOrdinalValue(code)).not.toBe(code);
    });

    it('leaves a value that is no packed number as it is', () => {
        expect(episodeOrdinalLabel('Pilot')).toBe('Pilot');
    });
});
