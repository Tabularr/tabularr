import {describe, expect, it} from 'vitest';
import {
    cssFeatures,
    firstVersions,
    htmlFeatures,
    javascriptFeatures,
    missingAt,
    problems,
    readCompatData,
    readContract,
    usesInRepository,
} from '../../tools/browser-floor.mjs';
import {
    DETAILS_MARKER,
    FRAGMENT,
    missingResets,
    mixFaults,
    NO_HUE_IN_OKLCH,
    NONE_ELSEWHERE,
    summaryFaults,
    tokenColors,
} from '../../tools/browser-floor-faults.mjs';

const data = readCompatData();
const contract = readContract();

/** @param {Array<{id: string}>} uses the ids a browser at the floor lacks, each once */
function aboveFloor(uses) {
    return [...new Set(uses.map((use) => use.id))]
        .filter((id) => Object.keys(missingAt(firstVersions(data, id), contract.floor)).length > 0);
}

describe('the browser floor', () => {
    it('holds every feature the app uses, or the feature has a fallback', () => {
        const uses = usesInRepository(data);

        expect(uses.length).toBeGreaterThan(10_000);
        expect(problems(uses, data, contract)).toEqual([]);
    }, 120_000);

    it('reports a stylesheet feature above the floor', () => {
        expect(aboveFloor(cssFeatures('.a { anchor-name: --b; } .a:open { color: light-dark(red, blue); } @scope (.a) {}', data)).sort())
            .toEqual(['css/at-rules/scope', 'css/properties/anchor-name', 'css/selectors/open', 'css/types/color/light-dark']);
    });

    it('takes a fallback the stylesheet itself has', () => {
        expect(aboveFloor(cssFeatures('@supports (anchor-name: --b) { .a { anchor-name: --b; } }', data))).toEqual([]);
        expect(aboveFloor(cssFeatures('.a { -webkit-user-select: none; user-select: none; }', data))).toEqual([]);
        expect(aboveFloor(cssFeatures('.a { user-select: none; }', data))).toEqual(['css/properties/user-select']);
        expect(aboveFloor(cssFeatures('@supports not (color: red) { .a { user-select: none; } }', data))).toEqual(['css/properties/user-select']);
    });

    it('tells a relative color with a calculated hue, which Safari 17 does not read', () => {
        expect(aboveFloor(cssFeatures('.a { color: oklch(from red calc(l + 0.1) c h); }', data))).toEqual([]);
        expect(aboveFloor(cssFeatures('.a { color: oklch(from red l c calc(h + 5)); }', data)))
            .toEqual(['css/types/color/oklch/relative_syntax']);
        expect(aboveFloor(cssFeatures('.a { color: oklch(from red l c calc(h * 1) / alpha); }', data))).toEqual([]);
        expect(aboveFloor(cssFeatures('.a { color: oklch(from red l c calc(h + 5) / 0.5); }', data)))
            .toEqual(['css/types/color/oklch/relative_syntax']);
    });

    it('reads JavaScript through its types', () => {
        const found = aboveFloor(javascriptFeatures(data, ['tests/Fixtures/BrowserFloor/above-floor.js']));

        expect(found).toEqual(expect.arrayContaining([
            'api/Document/startViewTransition',
            'javascript/builtins/Iterator/from',
            'javascript/builtins/Iterator/toArray',
            'javascript/builtins/Promise/try',
            'javascript/regular_expressions/modifier',
        ]));
        expect(found.join(' ')).not.toMatch(/showPopover|toSorted|structuredClone|\/at(?: |$)/);
    }, 120_000);

    it('reports a lone fragment as an element\'s new children', () => {
        const lines = javascriptFeatures(data, ['tests/Fixtures/BrowserFloor/lone-fragment.js']).filter((use) => use.id === FRAGMENT).map((use) => use.line);

        expect(lines).toEqual([4, 5, 6]);
    }, 120_000);

    it('reports a color mix an older browser turns to another hue', () => {
        const tokens = tokenColors([
            ':root { --a: oklch(0.6 0.1 185); --white: oklch(100% 0 none); --ground: var(--white); --clear: transparent; --gray: oklch(0.6 0.0 0); --loop: var(--loop); }',
            '[data-theme="dark"] { --white: oklch(0.2 0.01 240); }',
        ]);
        /** @param {string} mix */
        const faults = (mix) => mixFaults(`.a { background: linear-gradient(${mix}, red); }`, tokens).map((use) => use.id);

        for (const end of ['transparent', 'white', '#fff', '#80808080', 'oklch(1 0 0)', 'var(--clear)', 'var(--gray)', 'black 20%']) {
            expect(faults(`color-mix(in oklch, var(--a) 20%, ${end})`), end).toEqual([NO_HUE_IN_OKLCH]);
            expect(faults(`color-mix(in oklab, var(--a) 20%, ${end})`), end).toEqual([]);
        }
        for (const end of ['var(--ground)', 'var(--white)', 'oklch(1 0 none)', 'oklch(1 0 none / 0.5)']) {
            expect(faults(`color-mix(in oklch, var(--a) 20%, ${end})`), end).toEqual([]);
            expect(faults(`color-mix(in oklab, var(--a) 20%, ${end})`), end).toEqual([NONE_ELSEWHERE]);
            expect(faults(`color-mix(in oklab, ${end} 20%, transparent)`), end).toEqual([]);
            expect(faults(`color-mix(in srgb, ${end} 20%, transparent)`), end).toEqual([NONE_ELSEWHERE]);
        }
        for (const end of ['var(--a)', 'var(--unknown)', 'var(--loop)', '#0f7', 'oklch(0.5 0.01 0)', 'oklch(from var(--a) l c calc(h * 1))']) {
            expect(faults(`color-mix(in oklch, var(--a) 20%, ${end})`), end).toEqual([]);
            expect(faults(`color-mix(in oklab, var(--a) 20%, ${end})`), end).toEqual([]);
        }
        expect(faults('color-mix(in oklab, color-mix(in oklch, red 10%, transparent) 50%, var(--a))')).toEqual([NO_HUE_IN_OKLCH]);
    });

    it('reports a summary whose mark Safari draws', () => {
        /** @param {string} css @param {string} [markup] */
        const faults = (css, markup = '<summary id="x" class="fold btn">') => summaryFaults(markup, [css]).map((use) => use.id);

        expect(faults('.fold { display: flex; }')).toEqual([DETAILS_MARKER]);
        expect(faults('.a > summary.fold { list-style: none; }')).toEqual([DETAILS_MARKER]);
        expect(faults('.fold { display: grid; } .btn::-webkit-details-marker { display: none; }')).toEqual([]);
        expect(faults('.fold { display: grid; }', 'html += "<summary class=\\"btn fold\\">"')).toEqual([DETAILS_MARKER]);
        expect(faults('.fold { color: red; } .fold::before { display: grid; } .fold .child { display: flex; }')).toEqual([]);
        expect(faults('.fold { display: flex; }', '<summary><div class="fold">')).toEqual([]);
    });

    it('holds the styles that take a browser\'s own back', () => {
        const reset = {file: 'web/a.css', selector: 'button', declaration: 'align-items: normal', reason: 'Why.'};
        /** @param {string} css */
        const lacking = (css) => missingResets([reset], () => css);

        expect(lacking('button { align-items: normal; }')).toEqual([]);
        expect(lacking('button { align-items: center; }')).toEqual(['web/a.css lacks `button { align-items: normal; }`. Why.']);
        expect(lacking('.a button { align-items: normal; }')).toHaveLength(1);
        expect(contract.resets.length).toBeGreaterThan(0);
    });

    it('holds a fault until the floor passes it', () => {
        const uses = [{id: FRAGMENT, file: 'web/a.js', line: 3}];
        /** @param {number} safari */
        const reported = (safari) => problems(uses, data, {floor: {...contract.floor, safari}, faults: contract.faults, degrades: {}});

        expect(reported(17)).toEqual([expect.stringContaining(`web/a.js:3 has ${FRAGMENT} in safari. `)]);
        expect(reported(17.4)).toEqual([]);
    });

    it('reads a view\'s markup, and not the PHP in it', () => {
        expect(aboveFloor(htmlFeatures('<div closedby="any" <?= "popover" ?>><dialog closedby="any" hidden></dialog></div>', data)))
            .toEqual(['html/elements/dialog/closedby']);
        expect(aboveFloor(htmlFeatures('<div popover title="a closedby b"></div>', data))).toEqual([]);
    });

    it('holds a fallback to the files that have one, and drops an entry nothing needs', () => {
        const uses = [{id: 'css/properties/anchor-name', file: 'web/a.css', line: 3}];
        /** @param {Record<string, {reason: string, files?: string[]}>} degrades */
        const reported = (degrades) => problems(uses, data, {floor: contract.floor, degrades});

        expect(reported({})[0]).toContain('web/a.css:3 uses css/properties/anchor-name, which needs chrome 125');
        expect(reported({'css/properties/anchor-name': {reason: 'r', files: ['web/a.css']}})).toEqual([]);
        expect(reported({'css/properties/anchor-name': {reason: 'r'}})).toEqual([]);
        expect(reported({'css/properties/anchor-name': {reason: 'r', files: ['web/b.css']}})).toHaveLength(2);
        expect(reported({'css/properties/anchor-name': {reason: 'r'}, 'api/Highlight': {reason: 'r'}})[0]).toContain('nothing uses');
    });
});
