/**
 * Tests for rename-rules.js. The pure bulk-rename transform engine.
 *
 * Mirrors: web/assets/js/app/rename-rules.js
 * The expectations here are kept identical to the PHP mirror's PHPUnit test
 * (tests/Unit/Library/Rename/RenameRuleEngineTest.php).
 */

import {describe, it, expect} from 'vitest';
import vectorFixture from '../Fixtures/rename-rule-vectors.json';
import subtitleVectors from '../Fixtures/subtitle-rename-vectors.json';
import caseVocabularyFixture from '../Fixtures/rename-case-vocabulary.json';
import sidecarTargetVectors from '../Fixtures/sidecar-target-vectors.json';
import {
    EMPTIED_REASON,
    NO_NAME_REASON,
    leavesNoName,
    computeName,
    computeSubtitleName,
    restoreSubtitleTags,
    numberedConflictName,
    computeBatch,
    naturalCompare,
    numberIndexes,
    conflictKey,
    findConflicts,
    findSidecarConflicts,
    sidecarTarget,
    replaceError,
    padNumber,
    splitExtension,
    rulesFromForm,
    diffSegments,
} from 'app/rename-rules';

const caseVocabulary = {
    spellings: caseVocabularyFixture.spellings,
    audioCodecs: caseVocabularyFixture.audioCodecs,
    smallWords: caseVocabularyFixture.smallWords,
};

describe('subtitle tags', () => {
    const vocabulary = {extensions: ['srt', 'ass'], words: ['en', 'eng', 'pt', 'it', 'forced', 'sdh', 'commentary', 'default'], flags: ['forced', 'sdh', 'commentary', 'default']};
    it.each(subtitleVectors)('preserves and numbers $source', ({source, name, restored, numbered}) => {
        expect(restoreSubtitleTags(name, source, vocabulary, true)).toBe(restored);
        expect(numberedConflictName(source, 1, vocabulary, true)).toBe(numbered);
        expect(restoreSubtitleTags(name, source, vocabulary, false)).toBe(name);
    });
    it('protects tags from rules and permits editing them when disabled', () => {
        const rules = rulesFromForm({suffix: '.1', case_transform: 'upper'});
        expect(computeSubtitleName('old.pt-BR.forced.srt', rules, 0, vocabulary, true)).toBe('OLD.1.pt-BR.forced.srt');
        expect(computeSubtitleName('old.pt-BR.forced.srt', rules, 0, vocabulary, false)).toBe('OLD.PT-BR.FORCED.1.srt');
    });
});

/** @returns {import('app/rename-rules').RenameRules} */
function baseRules(overrides = {}) {
    return {
        find: '',
        replaceWith: '',
        caseSensitive: false,
        matchMode: 'literal',
        occurrence: 'all',
        removePosition: 0,
        removeCount: 0,
        prefix: '',
        suffix: '',
        insertText: '',
        insertPos: 0,
        cleanupProblematicChars: false,
        cleanupProblematicReplacement: '-',
        cleanupEmptyBrackets: false,
        cleanupCollapseSpaces: false,
        cleanupTrim: false,
        normalizeDiacritics: false,
        replaceSymbols: false,
        symbolReplacement: '-',
        caseTransform: 'keep',
        numberEnabled: false,
        numberStart: 1,
        numberIncrement: 1,
        numberPadding: 1,
        numberSeparator: '',
        numberPlacement: 'suffix',
        numberPos: 0,
        includeExtension: false,
        extTransform: 'keep',
        extReplace: '',
        caseVocabulary: {spellings: {}, audioCodecs: [], smallWords: []},
        ...overrides,
    };
}

describe('splitExtension()', () => {
    it('splits stem and extension', () => {
        expect(splitExtension('movie.mkv', false)).toEqual(['movie', '.mkv']);
    });
    it('keeps the whole name when includeExtension is true', () => {
        expect(splitExtension('movie.mkv', true)).toEqual(['movie.mkv', '']);
    });
    it('treats a dotfile as having no extension', () => {
        expect(splitExtension('.gitignore', false)).toEqual(['.gitignore', '']);
    });
    it('uses the last dot for multi-dot names', () => {
        expect(splitExtension('a.b.c.srt', false)).toEqual(['a.b.c', '.srt']);
    });
});

describe('computeName() — no-op', () => {
    it('returns the original name when nothing is set', () => {
        expect(computeName('movie.mkv', baseRules(), 0)).toBe('movie.mkv');
    });
});

describe('computeName() — replace', () => {
    it('replaces case-insensitively by default', () => {
        expect(computeName('Movie.1080P.mkv', baseRules({find: '1080p', replaceWith: '2160p'}), 0)).toBe('Movie.2160p.mkv');
    });
    it('respects case sensitivity', () => {
        expect(computeName('Movie.1080P.mkv', baseRules({find: '1080p', replaceWith: '2160p', caseSensitive: true}), 0)).toBe('Movie.1080P.mkv');
    });
    it('does not touch the extension by default', () => {
        expect(computeName('clip.mkv', baseRules({find: 'mkv', replaceWith: 'x'}), 0)).toBe('clip.mkv');
    });
    it('touches the extension when includeExtension is true', () => {
        expect(computeName('clip.mkv', baseRules({find: 'mkv', replaceWith: 'mp4', includeExtension: true}), 0)).toBe('clip.mp4');
    });
});

describe('computeName() — remove by position and count', () => {
    it('removes the requested character count from a 1-indexed position', () => {
        expect(computeName('ABCDEF.mkv', baseRules({removePosition: 2, removeCount: 4}), 0)).toBe('AF.mkv');
    });
    it('is disabled when position is 0', () => {
        expect(computeName('ABCDEF.mkv', baseRules({removePosition: 0, removeCount: 4}), 0)).toBe('ABCDEF.mkv');
    });
    it('is disabled when count is 0', () => {
        expect(computeName('ABCDEF.mkv', baseRules({removePosition: 4, removeCount: 0}), 0)).toBe('ABCDEF.mkv');
    });
});

describe('computeName() — add', () => {
    it('applies prefix and suffix', () => {
        expect(computeName('name.mkv', baseRules({prefix: 'A-', suffix: '-Z'}), 0)).toBe('A-name-Z.mkv');
    });
    it('inserts text at a position', () => {
        expect(computeName('name.mkv', baseRules({insertText: 'X', insertPos: 2}), 0)).toBe('naXme.mkv');
    });
    it('clamps insert position beyond the stem length', () => {
        expect(computeName('ab.mkv', baseRules({insertText: 'Z', insertPos: 999}), 0)).toBe('abZ.mkv');
    });
});

describe('computeName() — numbering', () => {
    it('appends a zero-padded suffix number', () => {
        expect(computeName('ep.mkv', baseRules({numberEnabled: true, numberStart: 1, numberPadding: 3}), 0)).toBe('ep001.mkv');
    });
    it('advances by index and increment', () => {
        const rules = baseRules({numberEnabled: true, numberStart: 5, numberIncrement: 5, numberPadding: 2});
        expect(computeName('ep.mkv', rules, 2)).toBe('ep15.mkv');
    });
    it('prepends when placement is prefix', () => {
        expect(computeName('ep.mkv', baseRules({numberEnabled: true, numberPlacement: 'prefix', numberPadding: 2}), 0)).toBe('01ep.mkv');
    });
    it('inserts the number at a position', () => {
        expect(computeName('ep.mkv', baseRules({numberEnabled: true, numberPlacement: 'pos', numberPos: 1, numberPadding: 2}), 0)).toBe('e01p.mkv');
    });
    it('places a separator after a prefix number', () => {
        expect(computeName('ep.mkv', baseRules({numberEnabled: true, numberPlacement: 'prefix', numberPadding: 2, numberSeparator: '-'}), 0)).toBe('01-ep.mkv');
    });
    it('places a separator before a suffix number', () => {
        expect(computeName('ep.mkv', baseRules({numberEnabled: true, numberPadding: 2, numberSeparator: '-'}), 0)).toBe('ep-01.mkv');
    });
    it('wraps an at-position number with the separator', () => {
        expect(computeName('ep.mkv', baseRules({numberEnabled: true, numberPlacement: 'pos', numberPos: 1, numberPadding: 2, numberSeparator: '-'}), 0)).toBe('e-01-p.mkv');
    });
});

describe('computeName() — combined order of operations', () => {
    it('applies remove, replace, insert, affixes, then numbering', () => {
        const rules = baseRules({
            removePosition: 1, removeCount: 3,
            find: 'x', replaceWith: 'y',
            prefix: 'P.', suffix: '.S',
            numberEnabled: true, numberStart: 1, numberPadding: 2,
        });
        // 'xxxABC' → remove 1-3 → 'ABC' → replace x→y (none) → 'ABC'
        // → affixes → 'P.ABC.S' → number suffix → 'P.ABC.S01'
        expect(computeName('xxxABC.mkv', rules, 0)).toBe('P.ABC.S01.mkv');
    });
});

describe('computeBatch()', () => {
    it('numbers by batch position', () => {
        const rules = baseRules({numberEnabled: true, numberStart: 1, numberPadding: 2});
        expect(computeBatch(['a.mkv', 'b.mkv', 'c.mkv'], rules)).toEqual(['a01.mkv', 'b02.mkv', 'c03.mkv']);
    });
});

describe('padNumber()', () => {
    it('zero-pads to width', () => {
        expect(padNumber(7, 3)).toBe('007');
    });
    it('does not truncate longer numbers', () => {
        expect(padNumber(1234, 2)).toBe('1234');
    });
    it('keeps the minus sign outside the padding', () => {
        expect(padNumber(-3, 3)).toBe('-003');
    });
});

describe('conflictKey()', () => {
    it('keeps (dir, name) pairs distinct when a space-joined key would fuse them', () => {
        // "/x a" + "b" and "/x" + "a b" both space-join to "/x a b". The key
        // must use a separator that cannot appear in a path or filename.
        expect(conflictKey('/x a', 'b')).not.toBe(conflictKey('/x', 'a b'));
    });

    it('produces equal keys for equal (dir, name) pairs', () => {
        expect(conflictKey('/media/tv', 'ep01.mkv')).toBe(conflictKey('/media/tv', 'ep01.mkv'));
    });
});

describe('sidecarTarget()', () => {
    it.each(sidecarTargetVectors)('$name', ({sidecar, video, newVideo, expected}) => {
        expect(sidecarTarget(sidecar, video, newVideo)).toBe(expected);
    });
});

describe('findSidecarConflicts()', () => {
    it('finds the row collisions findConflicts() finds when no sidecar moves', () => {
        const found = findSidecarConflicts(['/a', '/a'], ['x.mkv', 'y.mkv'], ['z.mkv', 'z.mkv'], [[], []], {});
        expect([...found.rows].sort()).toEqual([0, 1]);
        expect(found.keys.size).toBe(1);
        expect(found.sidecars.size).toBe(0);
    });

    it('flags a sidecar whose new name another sidecar takes', () => {
        const found = findSidecarConflicts(
            ['/a', '/a'], ['Movie.mkv', 'Movie 2.mkv'], ['Film.mkv', 'Film.mp4'],
            [[{name: 'Movie.en.srt', target: 'Film.en.srt'}], [{name: 'Movie 2.en.srt', target: 'Film.en.srt'}]],
            {},
        );
        expect([...found.rows].sort()).toEqual([0, 1]);
        expect([...found.sidecars].sort()).toEqual(['0:0', '1:0']);
        expect(found.keys.size).toBe(1);
    });

    it('flags a sidecar whose new name a file that stays holds', () => {
        const found = findSidecarConflicts(
            ['/a'], ['Movie.mkv'], ['Film.mkv'],
            [[{name: 'Movie.nfo', target: 'Film.nfo'}, {name: 'Movie.en.srt', target: 'Film.en.srt'}]],
            {'/a': ['Movie.mkv', 'Movie.nfo', 'Movie.en.srt', 'Film.nfo']},
        );
        expect([...found.sidecars]).toEqual(['0:0']);
        expect([...found.rows]).toEqual([0]);
    });

    it('lets files trade names, with the sidecars that go along', () => {
        const found = findSidecarConflicts(
            ['/a', '/a', '/a', '/a'], ['E01.mkv', 'E02.mkv', 'E03.mkv', 'E04.mkv'], ['E02.mkv', 'E03.mkv', 'E01.mkv', 'E05.mkv'],
            [[{name: 'E01.en.srt', target: 'E02.en.srt'}], [{name: 'E02.en.srt', target: 'E03.en.srt'}], [{name: 'E03.en.srt', target: 'E01.en.srt'}], []],
            {'/a': ['E01.mkv', 'E01.en.srt', 'E02.mkv', 'E02.en.srt', 'E03.mkv', 'E03.en.srt', 'E04.mkv']},
        );
        expect(found).toEqual({rows: new Set(), sidecars: new Set(), keys: new Set()});
    });

    it('flags only the real collision beside files that trade names', () => {
        const found = findSidecarConflicts(
            ['/a', '/a', '/a', '/a'], ['E01.mkv', 'E02.mkv', 'E03.mkv', 'E04.mkv'], ['E02.mkv', 'E01.mkv', 'E05.mkv', 'E05.mkv'],
            [[], [{name: 'E02.nfo', target: 'E01.nfo'}], [], []],
            {'/a': ['E01.nfo', 'E02.nfo']},
        );
        expect([...found.rows].sort()).toEqual([1, 2, 3]);
        expect([...found.sidecars]).toEqual(['1:0']);
        expect(found.keys.size).toBe(2);
    });

    it('lets files shift along to names the next file gives up', () => {
        const found = findSidecarConflicts(
            ['/a', '/a', '/a'], ['E01.mkv', 'E02.mkv', 'E03.mkv'], ['E02.mkv', 'E03.mkv', 'E04.mkv'],
            [[], [], []],
            {},
        );
        expect(found.rows.size).toBe(0);
    });

    it('lets a sidecar take a name another moving file gives up', () => {
        const found = findSidecarConflicts(
            ['/a', '/a'], ['A.mkv', 'B.mkv'], ['B.mkv', 'C.mkv'],
            [[{name: 'A.nfo', target: 'B.nfo'}], [{name: 'B.nfo', target: 'C.nfo'}]],
            {'/a': ['A.mkv', 'A.nfo', 'B.mkv', 'B.nfo']},
        );
        expect(found.rows.size).toBe(0);
    });

    it('flags a sidecar whose new name is a row that keeps its name', () => {
        const found = findSidecarConflicts(
            ['/a', '/a'], ['Movie.mkv', 'Film.en.srt'], ['Film.mkv', 'Film.en.srt'],
            [[{name: 'Movie.en.srt', target: 'Film.en.srt'}], []],
            {},
        );
        expect([...found.rows].sort()).toEqual([0, 1]);
    });
});

describe('findConflicts()', () => {
    it('does not fuse different directories whose space-joined keys collide', () => {
        // Same fusion scenario at the findConflicts level: no conflicts exist,
        // and a space-separated key would invent one.
        const conflicts = findConflicts(['/x a', '/x'], ['b.mkv', 'a b.mkv']);
        expect(conflicts.size).toBe(0);
    });

    it('flags files that share a directory and new name', () => {
        const conflicts = findConflicts(['/a', '/a', '/b'], ['x.mkv', 'x.mkv', 'x.mkv']);
        expect([...conflicts].sort()).toEqual([0, 1]);
    });
    it('does not flag same name in different directories', () => {
        const conflicts = findConflicts(['/a', '/b'], ['x.mkv', 'x.mkv']);
        expect(conflicts.size).toBe(0);
    });
    it('returns an empty set when all names are unique', () => {
        const conflicts = findConflicts(['/a', '/a'], ['x.mkv', 'y.mkv']);
        expect(conflicts.size).toBe(0);
    });
});

describe('computeName() — case transform', () => {
    it('lowercases the stem', () => {
        expect(computeName('THE Movie.mkv', baseRules({caseTransform: 'lower'}), 0)).toBe('the movie.mkv');
    });
    it('uppercases the stem but leaves the extension', () => {
        expect(computeName('the movie.mkv', baseRules({caseTransform: 'upper'}), 0)).toBe('THE MOVIE.mkv');
    });
    it('title-cases words and uppercases an episode token', () => {
        expect(computeName('the.expanse-s02e05.mkv', baseRules({caseTransform: 'title'}), 0)).toBe('The.Expanse-S02E05.mkv');
    });
    it('spells known words only from the vocabulary it is given', () => {
        expect(computeName('movie.bluray.mkv', baseRules({caseTransform: 'title'}), 0)).toBe('Movie.Bluray.mkv');
        expect(computeName('movie.bluray.mkv', baseRules({caseTransform: 'title', caseVocabulary}), 0)).toBe('Movie.BluRay.mkv');
    });
    it('reads no inherited object key as a spelling', () => {
        expect(computeName('the.constructor.mkv', baseRules({caseTransform: 'title', caseVocabulary}), 0)).toBe('The.Constructor.mkv');
    });
    it('takes the vocabulary as the second argument of rulesFromForm', () => {
        expect(rulesFromForm({case_transform: 'title'}, caseVocabulary).caseVocabulary).toBe(caseVocabulary);
        expect(rulesFromForm({case_transform: 'title'}).caseVocabulary.smallWords).toEqual([]);
    });
    it('sentence-cases only the first letter', () => {
        expect(computeName('hELLO world.mkv', baseRules({caseTransform: 'sentence'}), 0)).toBe('Hello world.mkv');
    });
});

describe('computeName() — cleanup', () => {
    it('replaces runs of Windows and Linux problematic path characters', () => {
        const rules = baseRules({cleanupProblematicChars: true, cleanupProblematicReplacement: '-'});
        expect(computeName('Movie: Part?*One|Two.mkv', rules, 0)).toBe('Movie- Part-One-Two.mkv');
    });
    it('uses the replacement literally and allows an empty replacement', () => {
        expect(computeName('A?:B.mkv', baseRules({cleanupProblematicChars: true, cleanupProblematicReplacement: '$1'}), 0)).toBe('A$1B.mkv');
        expect(computeName('A?:B.mkv', baseRules({cleanupProblematicChars: true, cleanupProblematicReplacement: ''}), 0)).toBe('AB.mkv');
    });
    it('removes empty brackets', () => {
        const rules = baseRules({cleanupEmptyBrackets: true, cleanupCollapseSpaces: true, cleanupTrim: true});
        expect(computeName('Movie () [].mkv', rules, 0)).toBe('Movie.mkv');
    });
    it('collapses whitespace and trims', () => {
        expect(computeName('  a   b  c  .mkv', baseRules({cleanupCollapseSpaces: true, cleanupTrim: true}), 0)).toBe('a b c.mkv');
    });
});

describe('computeName() — character cleanup', () => {
    it('removes diacritics while preserving case and non-Latin scripts', () => {
        const rules = baseRules({normalizeDiacritics: true});
        expect(computeName('Naïve Café 東京 が.mkv', rules, 0)).toBe('Naive Cafe 東京 が.mkv');
    });
    it('handles precomposed and combining diacritics identically', () => {
        const rules = baseRules({normalizeDiacritics: true});
        expect(computeName('é-é.mkv', rules, 0)).toBe('e-e.mkv');
    });
    it('replaces consecutive Unicode symbols and emoji as one run', () => {
        const rules = baseRules({replaceSymbols: true, symbolReplacement: '-'});
        expect(computeName('Song ♪♫ ★😀 👨‍👩‍👧 Mix.mkv', rules, 0)).toBe('Song - - - Mix.mkv');
    });
    it('allows symbols to be stripped with an empty replacement', () => {
        const rules = baseRules({replaceSymbols: true, symbolReplacement: ''});
        expect(computeName('Cost $5 + tax.mkv', rules, 0)).toBe('Cost 5  tax.mkv');
    });
});

describe('computeName() — extension transform', () => {
    it('lowercases the extension', () => {
        expect(computeName('Movie.MKV', baseRules({extTransform: 'lower'}), 0)).toBe('Movie.mkv');
    });
    it('replaces the extension', () => {
        expect(computeName('clip.mkv', baseRules({extTransform: 'replace', extReplace: '.mp4'}), 0)).toBe('clip.mp4');
    });
    it('leaves an extensionless name alone', () => {
        expect(computeName('README', baseRules({extTransform: 'lower'}), 0)).toBe('README');
    });
});

describe('computeName() — regex mode', () => {
    it('replaces with capture groups', () => {
        const rules = baseRules({find: 'S(\\d+)E(\\d+)', replaceWith: '$1-$2', matchMode: 'regex'});
        expect(computeName('Show.S02E05.mkv', rules, 0)).toBe('Show.02-05.mkv');
    });
    it('treats an invalid pattern as a no-op replace', () => {
        expect(computeName('movie.mkv', baseRules({find: '(', replaceWith: 'x', matchMode: 'regex'}), 0)).toBe('movie.mkv');
    });
});

describe('diffSegments()', () => {
    it('returns a single same segment for identical names', () => {
        expect(diffSegments('a.b.mkv', 'a.b.mkv')).toEqual([{kind: 'same', text: 'a.b.mkv'}]);
    });
    it('marks a fully different name as del then ins', () => {
        expect(diffSegments('abc', 'xyz')).toEqual([
            {kind: 'del', text: 'abc'},
            {kind: 'ins', text: 'xyz'},
        ]);
    });
    it('highlights only a changed delimiter', () => {
        expect(diffSegments('The.Expanse', 'The Expanse')).toEqual([
            {kind: 'same', text: 'The'},
            {kind: 'del', text: '.'},
            {kind: 'ins', text: ' '},
            {kind: 'same', text: 'Expanse'},
        ]);
    });
    it('highlights only the changed character inside a word-sized token', () => {
        expect(diffSegments('Movie.1080p.mkv', 'Movie.1080P.mkv')).toEqual([
            {kind: 'same', text: 'Movie.1080'},
            {kind: 'del', text: 'p'},
            {kind: 'ins', text: 'P'},
            {kind: 'same', text: '.mkv'},
        ]);
    });
    it('keeps multi-character substitutions aligned instead of shifting a matching digit', () => {
        expect(diffSegments('Episode.S01E09.mkv', 'Episode.S01E10.mkv')).toEqual([
            {kind: 'same', text: 'Episode.S01E'},
            {kind: 'del', text: '09'},
            {kind: 'ins', text: '10'},
            {kind: 'same', text: '.mkv'},
        ]);
    });
    it('treats a visible emoji sequence as one character', () => {
        expect(diffSegments('A👨‍👩‍👧B', 'A👨‍👩‍👦B')).toEqual([
            {kind: 'same', text: 'A'},
            {kind: 'del', text: '👨‍👩‍👧'},
            {kind: 'ins', text: '👨‍👩‍👦'},
            {kind: 'same', text: 'B'},
        ]);
    });
    it('reconstructs the old name from same+del and the new from same+ins', () => {
        const segs = diffSegments('the.movie.1080p', 'The Movie');
        expect(segs.filter((s) => s.kind !== 'ins').map((s) => s.text).join('')).toBe('the.movie.1080p');
        expect(segs.filter((s) => s.kind !== 'del').map((s) => s.text).join('')).toBe('The Movie');
    });
});

describe('parity vectors (shared with PHP RenameRuleEngineTest)', () => {
    it.each(vectorFixture.vectors)('$name', (vector) => {
        const rules = rulesFromForm(vector.rules, caseVocabulary);
        expect(computeBatch(vector.files, rules)).toEqual(vector.expected);
    });
});

describe('number index vectors (shared with PHP RenameRuleEngineTest)', () => {
    it.each(vectorFixture.numbering)('$name', (vector) => {
        const rules = rulesFromForm(vector.rules, caseVocabulary);
        const indexes = numberIndexes(vector.files, rules);
        expect(indexes).toEqual(vector.indexes);
        expect(vector.files.map((file, i) => computeName(file.filename, rules, indexes[i]))).toEqual(vector.expected);
    });

    it.each(vectorFixture.regexValidity)('regex validity of $find', (vector) => {
        expect(replaceError(rulesFromForm({find: vector.find, match_mode: 'regex'})) === null).toBe(vector.valid);
    });
});

describe('naturalCompare()', () => {
    it('orders digit runs by value, however long they are', () => {
        expect(naturalCompare('Ep 2', 'Ep 10')).toBe(-1);
        expect(naturalCompare('Ep 10', 'Ep 2')).toBe(1);
        expect(naturalCompare('Ep 99999999999999999999', 'Ep 100000000000000000000')).toBe(-1);
        expect(naturalCompare('Ep 1', 'Ep 1')).toBe(0);
    });

    it('compares characters past the basic plane by code point, as PHP compares UTF-8 bytes', () => {
        expect(naturalCompare('a\u{1F600}', 'a\uFFFD')).toBe(1);
    });
});

describe('numberIndexes()', () => {
    it('gives an empty batch no indexes', () => {
        expect(numberIndexes([], rulesFromForm({number_order: 'name'}))).toEqual([]);
    });
});

describe('replaceError()', () => {
    it('is null when regex mode is off, even for an uncompilable find', () => {
        expect(replaceError(rulesFromForm({find: '[S0'}))).toBeNull();
        expect(replaceError(rulesFromForm({find: '[S0', match_mode: 'wildcard'}))).toBeNull();
    });

    it('is null for an empty find or a compilable pattern', () => {
        expect(replaceError(rulesFromForm({match_mode: 'regex'}))).toBeNull();
        expect(replaceError(rulesFromForm({match_mode: 'regex', find: '[ab]+'}))).toBeNull();
    });

    it('names an uncompilable pattern in regex mode', () => {
        expect(replaceError(rulesFromForm({match_mode: 'regex', find: '[S0'}))).toContain('Invalid regular expression');
        expect(replaceError(rulesFromForm({match_mode: 'regex', find: '(unclosed'}))).toContain('Invalid regular expression');
    });

    it('says the preview cannot run a valid pattern JavaScript has no equivalent for', () => {
        expect(replaceError(rulesFromForm({match_mode: 'regex', find: '(?>a)'})))
            .toBe('The preview cannot run this regular expression. Rewrite it in simpler syntax or set Match to Literal.');
    });

    it('counts the wildcards a wildcard With uses against those Find has', () => {
        expect(replaceError(rulesFromForm({match_mode: 'wildcard', find: '*-?', replace_with: '?*'}))).toBeNull();
        expect(replaceError(rulesFromForm({match_mode: 'wildcard', find: '*', replace_with: '* \\* \\?'}))).toBeNull();
        expect(replaceError(rulesFromForm({match_mode: 'wildcard', find: 'a*', replace_with: '**'})))
            .toBe('With uses 2 wildcards and Find has 1. Remove the extra ones from With.');
        expect(replaceError(rulesFromForm({match_mode: 'wildcard', find: 'a', replace_with: '?'})))
            .toBe('With uses 1 wildcard and Find has 0. Remove the extra ones from With.');
    });

    it('applies only to the wildcard match', () => {
        expect(replaceError(rulesFromForm({find: 'a', replace_with: '**'}))).toBeNull();
        expect(replaceError(rulesFromForm({match_mode: 'regex', find: 'a', replace_with: '**'}))).toBeNull();
    });
});

describe('rulesFromForm() match fields', () => {
    it('defaults to a literal match of every occurrence', () => {
        const rules = rulesFromForm({});
        expect(rules.matchMode).toBe('literal');
        expect(rules.occurrence).toBe('all');
    });

    it('falls back for an unknown match or occurrence', () => {
        const rules = rulesFromForm({match_mode: 'glob', occurrence: 'middle'});
        expect(rules.matchMode).toBe('literal');
        expect(rules.occurrence).toBe('all');
    });
});

describe('leavesNoName()', () => {
    it.each([
        ['.mkv', 'Film.mkv', true],
        ['.Name.mkv', 'Film.Name.mkv', true],
        ['.hidden.mkv', '.Film.mkv', false],
        ['Film.mkv', '.Film.mkv', false],
        ['Show.Name.mkv', 'Film.Name.mkv', false],
        ['Film..mkv', 'Film.mkv', false],
    ])('reads %s from %s as %s', (name, current, expected) => {
        expect(leavesNoName(name, current)).toBe(expected);
    });

    it('names the reasons the worker skips with', () => {
        expect(NO_NAME_REASON).toBe('the rename would leave the file with no name');
        expect(EMPTIED_REASON).toBe('the edits would leave the file with no name');
    });
});
