/**
 * The faces an ASS preview loads: Liberation Sans always, and the bundled face of each family
 * the script's styles and overrides name.
 *
 * Mirrors: web/assets/js/app/subtitle-fonts.js
 */
import {describe, expect, it} from 'vitest';
import {bundledFamily, facesFor, fontNamesIn, SUBTITLE_FONT_FACES} from 'app/subtitle-fonts';

const LIBERATION = SUBTITLE_FONT_FACES['liberation sans'];

/** @param {string} font @param {string} [text] */
function script(font, text = 'Hello') {
    return `[V4+ Styles]\nFormat: Name, Fontname, Fontsize\nStyle: Default,${font},20\n\n[Events]\nDialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,${text}\n`;
}

describe('the faces a script loads', () => {
    it('reads the font of every style and every override', () => {
        expect(fontNamesIn(script('Noto Sans', '{\\fnDejaVu Sans}Hi {\\b1\\fn@Roboto}there'))).toEqual(new Set(['noto sans', 'dejavu sans', 'roboto']));
    });

    it('loads Liberation Sans, in both weights, for Arial and for a font the app lacks', () => {
        expect(facesFor(script('Arial'))).toEqual(LIBERATION);
        expect(facesFor(script('Comic Neue'))).toEqual(LIBERATION);
        expect(LIBERATION).toHaveLength(2);
    });

    it('adds the faces of each bundled family the script names, once', () => {
        expect(facesFor(script('Noto Sans', '{\\fnNOTO SANS}Hi'))).toEqual([...LIBERATION, ...SUBTITLE_FONT_FACES['noto sans']]);
    });

    it('loads only the fallback for a script read from a URL', () => {
        expect(facesFor(null)).toEqual(LIBERATION);
    });

    it('names the bundled family a font draws with', () => {
        expect([bundledFamily(' Arial '), bundledFamily('DejaVu Sans'), bundledFamily('Comic Neue')]).toEqual(['liberation sans', 'dejavu sans', '']);
    });
});
