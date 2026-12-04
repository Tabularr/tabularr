import {describe, expect, it, vi} from 'vitest';
import {countText, formatCount} from 'app/count-formatter';
import cases from '../Fixtures/count-formats.json';

describe('count formats shared with PHPUnit', () => {
    it.each(cases)('$count: $singular / $plural', ({count, formatted, singular, plural, text}) => {
        expect(formatCount(count)).toBe(formatted);
        expect(countText(count, singular, plural)).toBe(text);
    });
});

it('uses US grouping when the environment defaults to German', async () => {
    const NativeNumberFormat = Intl.NumberFormat;
    vi.resetModules();
    vi.spyOn(Intl, 'NumberFormat').mockImplementation(function (locale, options) {
        return new NativeNumberFormat(locale ?? 'de-DE', options);
    });
    try {
        expect(new Intl.NumberFormat().format(1234)).toBe('1.234');
        const localized = await import('app/count-formatter');
        expect(localized.formatCount(1234)).toBe('1,234');
        expect(localized.countText(1234, 'file', 'files')).toBe('1,234 files');
    } finally {
        vi.restoreAllMocks();
    }
});
