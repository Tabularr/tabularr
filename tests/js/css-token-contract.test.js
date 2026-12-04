import { describe, expect, it } from 'vitest';
import { validateRepository, validateTokenContract } from '../../tools/css-token-contract.mjs';

const TOKENS_FILE = 'tokens.css';
const THEME_FILE = 'themes/light.css';

function validate({
    tokens = ':root {}',
    theme = ':root { --base: white; }',
    extraSources = {},
    primitiveTokens = ['--base'],
    themeOverrideTokens = [],
} = {}) {
    return validateTokenContract({
        sourceEntries: Object.entries({
            [TOKENS_FILE]: tokens,
            [THEME_FILE]: theme,
            ...extraSources,
        }),
        tokensFile: TOKENS_FILE,
        themeFiles: [THEME_FILE],
        primitiveTokens,
        themeOverrideTokens,
        runtimeTokens: [],
    });
}

describe('CSS token contract', () => {
    it('accepts the repository token contract', () => {
        expect(validateRepository(process.cwd()).errors).toEqual([]);
    });

    it('accepts resolved references and intentional fallbacks', () => {
        const errors = validate({
            tokens: ':root { --role: var(--base); }',
            extraSources: {
                'components/example.css': '.example { color: var(--browser-owned, CanvasText); }',
            },
        });

        expect(errors).toEqual([]);
    });

    it('rejects missing or misspelled references without a fallback', () => {
        const errors = validate({
            extraSources: {
                'components/example.css': '.example { color: var(--baes); }',
            },
        });

        expect(errors).toEqual([
            'components/example.css:1: --baes is referenced without a definition or fallback',
        ]);
    });

    it('takes a second definition under @supports alone', () => {
        const once = ':root { --role: var(--base); }';

        expect(validate({tokens: once + ' @supports not (gap: 1px) { :root { --role: var(--base); } }'})).toEqual([]);
        expect(validate({tokens: once + ' :root { --role: var(--base); }'}).join(' ')).toContain('defined more than once');
    });

    it('rejects cyclic derived tokens', () => {
        const errors = validate({
            tokens: ':root { --role-a: var(--role-b); --role-b: var(--role-a); }',
        });

        expect(errors).toContain(
            'tokens.css: cyclic token reference: --role-a -> --role-b -> --role-a',
        );
    });

    it('requires primitive parity in every theme', () => {
        const errors = validate({
            primitiveTokens: ['--base', '--accent'],
        });

        expect(errors).toContain('themes/light.css: missing theme primitives: --accent');
    });

    it('rejects role tokens placed in a theme', () => {
        const errors = validate({
            tokens: ':root { --role: var(--base); }',
            theme: ':root { --base: white; --role: black; }',
        });

        expect(errors).toContain(
            'themes/light.css:1: --role is not an allowed theme token',
        );
    });

    it('accepts an intentional theme role override that depends on a derived token', () => {
        const errors = validate({
            tokens: ':root { --derived: var(--base); --role: var(--derived); }',
            theme: ':root { --base: white; --role: var(--derived); }',
            themeOverrideTokens: ['--role'],
        });

        expect(errors).toEqual([]);
    });

    it('rejects primitives that depend on role tokens even with a fallback', () => {
        const errors = validate({
            tokens: ':root { --role: black; }',
            theme: ':root { --base: var(--role, white); }',
        });

        expect(errors).toContain(
            'themes/light.css:1: primitive --base depends on non-primitive --role',
        );
    });

    it('ignores third-party and minified token references', () => {
        const errors = validate({
            extraSources: {
                'vendor/widget.css': '.widget { color: var(--vendor-private); }',
                'components/widget.min.css': '.widget{color:var(--minified-private)}',
            },
        });

        expect(errors).toEqual([]);
    });
});
