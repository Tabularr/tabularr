<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Core\Utils\NameMark;
use App\Library\Rename\RenameNumberingFile;
use App\Library\Rename\RenameRuleEngine;
use App\Library\Rename\RenameRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Authoritative-engine tests. Expectations are kept identical to the JS mirror's
 * Vitest suite (tests/js/rename-rules.test.js) so preview and apply never drift.
 */
final class RenameRuleEngineTest extends TestCase
{
    private RenameRuleEngine $engine;

    protected function setUp(): void
    {
        $this->engine = new RenameRuleEngine();
    }

    /** @param array<string, mixed> $overrides */
    private function rules(array $overrides = []): RenameRules
    {
        return RenameRules::fromArray($overrides);
    }

    public function testNoopReturnsOriginal(): void
    {
        self::assertSame('movie.mkv', $this->engine->computeName('movie.mkv', $this->rules(), 0));
    }

    public function testReplaceIsCaseInsensitiveByDefault(): void
    {
        $rules = $this->rules(['find' => '1080p', 'replace_with' => '2160p']);
        self::assertSame('Movie.2160p.mkv', $this->engine->computeName('Movie.1080P.mkv', $rules, 0));
    }

    public function testReplaceRespectsCaseSensitivity(): void
    {
        $rules = $this->rules(['find' => '1080p', 'replace_with' => '2160p', 'case_sensitive' => true]);
        self::assertSame('Movie.1080P.mkv', $this->engine->computeName('Movie.1080P.mkv', $rules, 0));
    }

    public function testReplaceLeavesExtensionAloneByDefault(): void
    {
        $rules = $this->rules(['find' => 'mkv', 'replace_with' => 'x']);
        self::assertSame('clip.mkv', $this->engine->computeName('clip.mkv', $rules, 0));
    }

    public function testReplaceTouchesExtensionWhenIncluded(): void
    {
        $rules = $this->rules(['find' => 'mkv', 'replace_with' => 'mp4', 'include_extension' => true]);
        self::assertSame('clip.mp4', $this->engine->computeName('clip.mkv', $rules, 0));
    }

    public function testRemoveUsesAOneIndexedPositionAndCharacterCount(): void
    {
        $rules = $this->rules(['remove_position' => 2, 'remove_count' => 4]);
        self::assertSame('AF.mkv', $this->engine->computeName('ABCDEF.mkv', $rules, 0));
    }

    public function testRemoveDisabledWhenPositionIsZero(): void
    {
        $rules = $this->rules(['remove_position' => 0, 'remove_count' => 4]);
        self::assertSame('ABCDEF.mkv', $this->engine->computeName('ABCDEF.mkv', $rules, 0));
    }

    public function testRemoveDisabledWhenCountIsZero(): void
    {
        $rules = $this->rules(['remove_position' => 4, 'remove_count' => 0]);
        self::assertSame('ABCDEF.mkv', $this->engine->computeName('ABCDEF.mkv', $rules, 0));
    }

    public function testPrefixAndSuffix(): void
    {
        $rules = $this->rules(['prefix' => 'A-', 'suffix' => '-Z']);
        self::assertSame('A-name-Z.mkv', $this->engine->computeName('name.mkv', $rules, 0));
    }

    public function testInsertAtPosition(): void
    {
        $rules = $this->rules(['insert_text' => 'X', 'insert_pos' => 2]);
        self::assertSame('naXme.mkv', $this->engine->computeName('name.mkv', $rules, 0));
    }

    public function testInsertPositionClampedBeyondLength(): void
    {
        $rules = $this->rules(['insert_text' => 'Z', 'insert_pos' => 999]);
        self::assertSame('abZ.mkv', $this->engine->computeName('ab.mkv', $rules, 0));
    }

    public function testNumberingSuffixZeroPadded(): void
    {
        $rules = $this->rules(['number_enabled' => true, 'number_start' => 1, 'number_padding' => 3]);
        self::assertSame('ep001.mkv', $this->engine->computeName('ep.mkv', $rules, 0));
    }

    public function testNumberingAdvancesByIndexAndIncrement(): void
    {
        $rules = $this->rules(['number_enabled' => true, 'number_start' => 5, 'number_increment' => 5, 'number_padding' => 2]);
        self::assertSame('ep15.mkv', $this->engine->computeName('ep.mkv', $rules, 2));
    }

    public function testNumberingPrefix(): void
    {
        $rules = $this->rules(['number_enabled' => true, 'number_placement' => 'prefix', 'number_padding' => 2]);
        self::assertSame('01ep.mkv', $this->engine->computeName('ep.mkv', $rules, 0));
    }

    public function testNumberingAtPosition(): void
    {
        $rules = $this->rules(['number_enabled' => true, 'number_placement' => 'pos', 'number_pos' => 1, 'number_padding' => 2]);
        self::assertSame('e01p.mkv', $this->engine->computeName('ep.mkv', $rules, 0));
    }

    public function testNumberingSeparatorFollowsPlacement(): void
    {
        self::assertSame('ep-01.mkv', $this->engine->computeName('ep.mkv', $this->rules([
            'number_enabled' => true, 'number_padding' => 2, 'number_separator' => '-',
        ]), 0));
        self::assertSame('01-ep.mkv', $this->engine->computeName('ep.mkv', $this->rules([
            'number_enabled' => true, 'number_placement' => 'prefix', 'number_padding' => 2, 'number_separator' => '-',
        ]), 0));
        self::assertSame('e-01-p.mkv', $this->engine->computeName('ep.mkv', $this->rules([
            'number_enabled' => true, 'number_placement' => 'pos', 'number_pos' => 1,
            'number_padding' => 2, 'number_separator' => '-',
        ]), 0));
    }

    public function testCombinedOrderOfOperations(): void
    {
        $rules = $this->rules([
            'remove_position' => 1, 'remove_count' => 3,
            'find'           => 'x', 'replace_with' => 'y',
            'prefix'         => 'P.', 'suffix' => '.S',
            'number_enabled' => true, 'number_start' => 1, 'number_padding' => 2,
        ]);
        self::assertSame('P.ABC.S01.mkv', $this->engine->computeName('xxxABC.mkv', $rules, 0));
    }

    public function testComputeBatchNumbersByPosition(): void
    {
        $rules = $this->rules(['number_enabled' => true, 'number_start' => 1, 'number_padding' => 2]);
        self::assertSame(
            ['a01.mkv', 'b02.mkv', 'c03.mkv'],
            $this->engine->computeBatch(['a.mkv', 'b.mkv', 'c.mkv'], $rules),
        );
    }

    public function testMultibyteRemoveByCharacterNotByte(): void
    {
        // Japanese characters: removing chars 1-2 should drop two full characters.
        $rules = $this->rules(['remove_position' => 1, 'remove_count' => 2]);
        self::assertSame('CD.mkv', $this->engine->computeName('ABCD.mkv', $rules, 0));
        self::assertSame('ちは.mkv', $this->engine->computeName('こんにちは.mkv', $this->rules(['remove_position' => 1, 'remove_count' => 3]), 0));
    }

    public function testDotfileHasNoExtension(): void
    {
        $rules = $this->rules(['suffix' => '-x']);
        self::assertSame('.gitignore-x', $this->engine->computeName('.gitignore', $rules, 0));
    }

    public function testIsNoopDetectsNeutralRules(): void
    {
        self::assertTrue($this->rules()->isNoop());
        self::assertFalse($this->rules(['suffix' => '-x'])->isNoop());
        self::assertFalse($this->rules(['number_enabled' => true])->isNoop());
    }

    // Case transforms

    public function testCaseTransformLower(): void
    {
        self::assertSame('the movie.mkv', $this->engine->computeName('THE Movie.mkv', $this->rules(['case_transform' => 'lower']), 0));
    }

    public function testCaseTransformUpperLeavesExtension(): void
    {
        self::assertSame('THE MOVIE.mkv', $this->engine->computeName('the movie.mkv', $this->rules(['case_transform' => 'upper']), 0));
    }

    public function testCaseTransformTitleKeepsMediaTokens(): void
    {
        self::assertSame('The.Expanse-S02E05.mkv', $this->engine->computeName('the.expanse-s02e05.mkv', $this->rules(['case_transform' => 'title']), 0));
    }

    public function testCaseVocabularyFixtureMatchesTheEngine(): void
    {
        $json = file_get_contents(dirname(__DIR__, 3) . '/Fixtures/rename-case-vocabulary.json');
        self::assertIsString($json);
        $fixture = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($fixture);
        unset($fixture['_comment']);

        self::assertSame(RenameRuleEngine::caseVocabulary(), $fixture);
    }

    public function testCaseVocabularyLeavesOutOrdinaryWordsAndKeepsMediaTokens(): void
    {
        $spellings = RenameRuleEngine::caseVocabulary()['spellings'];

        self::assertArrayNotHasKey('max', $spellings);
        self::assertSame('BluRay', $spellings['bluray'] ?? null);
        self::assertSame('WEB', $spellings['web'] ?? null);
    }

    public function testCaseTransformSentenceUppercasesOnlyTheFirstLetter(): void
    {
        self::assertSame('Hello world.mkv', $this->engine->computeName('hELLO world.mkv', $this->rules(['case_transform' => 'sentence']), 0));
    }

    // Cleanup

    public function testCleanupReplacesProblematicPathCharacters(): void
    {
        $rules = $this->rules([
            'cleanup_problematic_chars' => true,
            'cleanup_problematic_replacement' => '-',
        ]);
        self::assertSame('Movie- Part-One-Two.mkv', $this->engine->computeName('Movie: Part?*One|Two.mkv', $rules, 0));
    }

    public function testCleanupUsesTheProblematicCharacterReplacementLiterally(): void
    {
        $rules = $this->rules([
            'cleanup_problematic_chars' => true,
            'cleanup_problematic_replacement' => '$1',
        ]);
        self::assertSame('A$1B.mkv', $this->engine->computeName('A?:B.mkv', $rules, 0));
    }

    public function testCleanupRemovesEmptyBrackets(): void
    {
        $rules = $this->rules(['cleanup_empty_brackets' => true, 'cleanup_collapse_spaces' => true, 'cleanup_trim' => true]);
        self::assertSame('Movie.mkv', $this->engine->computeName('Movie () [].mkv', $rules, 0));
    }

    public function testCleanupCollapseSpacesAndTrim(): void
    {
        $rules = $this->rules(['cleanup_collapse_spaces' => true, 'cleanup_trim' => true]);
        self::assertSame('a b c.mkv', $this->engine->computeName('  a   b  c  .mkv', $rules, 0));
    }

    public function testCharacterCleanupRemovesDiacriticsWithoutChangingCaseOrScript(): void
    {
        $rules = $this->rules(['normalize_diacritics' => true]);
        self::assertSame('Naive Cafe 東京 が.mkv', $this->engine->computeName('Naïve Café 東京 が.mkv', $rules, 0));
    }

    public function testCharacterCleanupHandlesPrecomposedAndCombiningDiacritics(): void
    {
        $rules = $this->rules(['normalize_diacritics' => true]);
        self::assertSame('e-e.mkv', $this->engine->computeName("é-e\u{0301}.mkv", $rules, 0));
    }

    public function testCharacterCleanupReplacesConsecutiveSymbolsAsOneRun(): void
    {
        $rules = $this->rules(['replace_symbols' => true, 'symbol_replacement' => '-']);
        self::assertSame('Song - - - Mix.mkv', $this->engine->computeName('Song ♪♫ ★😀 👨‍👩‍👧 Mix.mkv', $rules, 0));
    }

    public function testCharacterCleanupAllowsSymbolsToBeStripped(): void
    {
        $rules = $this->rules(['replace_symbols' => true, 'symbol_replacement' => '']);
        self::assertSame('Cost 5  tax.mkv', $this->engine->computeName('Cost $5 + tax.mkv', $rules, 0));
    }

    // Extension transform

    public function testExtensionTransformLower(): void
    {
        self::assertSame('Movie.mkv', $this->engine->computeName('Movie.MKV', $this->rules(['ext_transform' => 'lower']), 0));
    }

    public function testExtensionTransformReplace(): void
    {
        self::assertSame('clip.mp4', $this->engine->computeName('clip.mkv', $this->rules(['ext_transform' => 'replace', 'ext_replace' => 'mp4']), 0));
    }

    public function testExtensionTransformLeavesExtensionlessNameAlone(): void
    {
        self::assertSame('README', $this->engine->computeName('README', $this->rules(['ext_transform' => 'lower']), 0));
    }

    // Regex mode + validation

    public function testRegexReplaceWithCaptureGroups(): void
    {
        $rules = $this->rules(['find' => 'S(\\d+)E(\\d+)', 'replace_with' => '$1-$2', 'match_mode' => 'regex']);
        self::assertSame('Show.02-05.mkv', $this->engine->computeName('Show.S02E05.mkv', $rules, 0));
    }

    public function testValidateReturnsNullForValidRules(): void
    {
        self::assertNull($this->engine->validate($this->rules(['find' => 'S\\d+', 'match_mode' => 'regex'])));
        self::assertNull($this->engine->validate($this->rules(['find' => '[unbalanced'])));  // literal, not regex. Fine
    }

    public function testValidateFlagsAnInvalidRegexPattern(): void
    {
        self::assertNotNull($this->engine->validate($this->rules(['find' => '[unbalanced', 'match_mode' => 'regex'])));
    }

    public function testValidateNamesAWildcardWithThatUsesMoreCapturesThanFind(): void
    {
        self::assertSame(
            NameMark::fromStars('With uses 2 wildcards and *Find* has 1. Remove the extra ones from With.'),
            $this->engine->validate($this->rules(['find' => 'a*', 'replace_with' => '**', 'match_mode' => 'wildcard'])),
        );
        self::assertSame(
            NameMark::fromStars('With uses 1 wildcard and *Find* has 0. Remove the extra ones from With.'),
            $this->engine->validate($this->rules(['find' => 'a', 'replace_with' => '?', 'match_mode' => 'wildcard'])),
        );
    }

    public function testValidateAcceptsAWildcardWithWithinItsCaptures(): void
    {
        self::assertNull($this->engine->validate($this->rules(['find' => '*-?', 'replace_with' => '?*', 'match_mode' => 'wildcard'])));
        self::assertNull($this->engine->validate($this->rules(['find' => '*', 'replace_with' => '* \\* \\?', 'match_mode' => 'wildcard'])));
        self::assertNull($this->engine->validate($this->rules(['find' => 'a', 'replace_with' => '**'])));
        self::assertNull($this->engine->validate($this->rules(['find' => '', 'replace_with' => '**', 'match_mode' => 'wildcard'])));
    }

    public function testInvalidRegexIsANoopReplaceInTheEngine(): void
    {
        // The engine never fatals on a bad pattern; it leaves the name untouched (the
        // controller rejects the apply separately via validate()).
        $rules = $this->rules(['find' => '(', 'replace_with' => 'x', 'match_mode' => 'regex']);
        self::assertSame('movie.mkv', $this->engine->computeName('movie.mkv', $rules, 0));
    }

    public function testOrderReplaceRunsBeforeCaseTransform(): void
    {
        $rules = $this->rules(['find' => '_', 'replace_with' => ' ', 'case_transform' => 'title']);
        self::assertSame('Hello World.mkv', $this->engine->computeName('hello_world.mkv', $rules, 0));
    }

    // Character-counting: every mb_* call, held by an answer its ASCII twin gets wrong

    // The engine's contract is "all positions count Unicode characters" (class docblock).
    // Every assertion below is chosen so that the byte-based twin of the one mb_* call it
    // covers produces a DIFFERENT string. An ASCII fixture cannot tell the two apart, which
    // is why 16 of these calls survived mutation with the rest of this file green.

    public function testExtensionIsSplitOffAtACharacterOffsetNotAByteOffset(): void
    {
        // "Amélie" is 6 characters but 7 bytes, so a byte offset puts the split one place
        // late and the dot lands in the stem: "Amélie.-xmkv".
        $rules = $this->rules(['suffix' => '-x']);
        self::assertSame('Amélie-x.mkv', $this->engine->computeName('Amélie.mkv', $rules, 0));
    }

    public function testRemoveCountsCharactersBothBeforeAndInsideTheCut(): void
    {
        // Each kana is 3 bytes: cutting one character at position 3 must keep こん whole.
        $rules = $this->rules(['remove_position' => 3, 'remove_count' => 1]);
        self::assertSame('こんちは.mkv', $this->engine->computeName('こんにちは.mkv', $rules, 0));
    }

    public function testInsertSplitsTheStemOnACharacterBoundary(): void
    {
        $rules = $this->rules(['insert_text' => 'X', 'insert_pos' => 2]);
        self::assertSame('こんXにちは.mkv', $this->engine->computeName('こんにちは.mkv', $rules, 0));
    }

    public function testCaseTransformLowerFoldsNonAsciiLetters(): void
    {
        // strtolower() leaves Ä Ö Ü untouched; ß has no single-character uppercase and must
        // survive the fold unchanged either way.
        self::assertSame(
            'äöü straße.mkv',
            $this->engine->computeName('ÄÖÜ STRAßE.mkv', $this->rules(['case_transform' => 'lower']), 0),
        );
    }

    public function testCaseTransformTitleFoldsAndCapitalisesNonAsciiLetters(): void
    {
        // Cyrillic is invisible to strtolower()/strtoupper(): the lowercase pass would leave
        // "ПРИВЕТ МИР" as it is, and the per-word uppercase pass could not raise "п".
        self::assertSame(
            'Привет Мир.mkv',
            $this->engine->computeName('ПРИВЕТ МИР.mkv', $this->rules(['case_transform' => 'title']), 0),
        );
    }

    public function testCaseTransformSentenceFoldsAndCapitalisesNonAsciiLetters(): void
    {
        self::assertSame(
            'Привет мир.mkv',
            $this->engine->computeName('ПРИВЕТ МИР.mkv', $this->rules(['case_transform' => 'sentence']), 0),
        );
    }

    public function testNumberingAtPositionSplitsOnACharacterBoundary(): void
    {
        $rules = $this->rules([
            'number_enabled' => true, 'number_placement' => 'pos', 'number_pos' => 2,
            'number_padding' => 2, 'number_separator' => '-',
        ]);
        self::assertSame('こん-01-にちは.mkv', $this->engine->computeName('こんにちは.mkv', $rules, 0));
    }

    public function testExtensionTransformFindsTheDotAtACharacterOffset(): void
    {
        // 'replace' rebuilds the name from the two halves, so a byte offset shows up as a
        // doubled dot ("Amélie..mp4") rather than being hidden by re-concatenation.
        self::assertSame('Amélie.mp4', $this->engine->computeName(
            'Amélie.MKV',
            $this->rules(['ext_transform' => 'replace', 'ext_replace' => 'mp4']),
            0,
        ));
    }

    public function testExtensionTransformSplitsTheStemAndExtensionByCharacter(): void
    {
        self::assertSame('Amélie.mkv', $this->engine->computeName(
            'Amélie.MKV',
            $this->rules(['ext_transform' => 'lower']),
            0,
        ));
    }

    public function testExtensionTransformLowercasesNonAsciiTrailingSegments(): void
    {
        // The transform is documented to act on the name's own last ".<ext>" whatever it
        // holds, so a dotted suffix that is not a real extension is folded the same way.
        self::assertSame('Amélie.édition', $this->engine->computeName(
            'Amélie.ÉDITION',
            $this->rules(['ext_transform' => 'lower']),
            0,
        ));
    }

    public function testExtensionTransformLeavesALeadingDotFileAlone(): void
    {
        // A dotfile has no extension: the whole name would otherwise be folded.
        self::assertSame('.GITIGNORE', $this->engine->computeName(
            '.GITIGNORE',
            $this->rules(['ext_transform' => 'lower']),
            0,
        ));
    }

    // Regex mode: the pattern's own flags and delimiters

    public function testRegexModeIsCaseInsensitiveUnlessCaseSensitive(): void
    {
        $input = ['find' => 'S(\d+)', 'replace_with' => '#$1', 'match_mode' => 'regex'];
        self::assertSame('show.#02.mkv', $this->engine->computeName('show.s02.mkv', $this->rules($input), 0));
        self::assertSame('show.s02.mkv', $this->engine->computeName(
            'show.s02.mkv',
            $this->rules($input + ['case_sensitive' => true]),
            0,
        ));
    }

    public function testRegexModeMatchesUnicodeCharactersNotBytes(): void
    {
        // "Amélie" is 6 characters and 7 bytes: without the /u flag the dot metacharacter
        // matches each byte of "é" separately and produces one replacement too many.
        $rules = $this->rules(['find' => '.', 'replace_with' => '-', 'match_mode' => 'regex']);
        self::assertSame('------.mkv', $this->engine->computeName('Amélie.mkv', $rules, 0));
    }

    public function testRegexPatternMayContainTheDelimiter(): void
    {
        // The engine wraps the pattern in / /, so a slash inside it must be escaped or the
        // whole pattern reads as invalid and replace turns into a silent no-op.
        $rules = $this->rules(['find' => 'a/b', 'replace_with' => 'c', 'match_mode' => 'regex']);
        self::assertNull($this->engine->validate($rules));
        self::assertSame('c.mkv', $this->engine->computeName('a/b.mkv', $rules, 0));
    }

    public function testEmptyFindSkipsReplaceEvenInRegexMode(): void
    {
        // An empty pattern is a *valid* regex that matches at every position; without the
        // empty-find guard the replacement would be spliced between every character.
        $rules = $this->rules(['find' => '', 'replace_with' => 'X', 'match_mode' => 'regex']);
        self::assertSame('movie.mkv', $this->engine->computeName('movie.mkv', $rules, 0));
    }

    // Numbering arithmetic

    public function testNumberingPadsTheDigitsAndKeepsTheSignOutside(): void
    {
        $rules = $this->rules(['number_enabled' => true, 'number_start' => -5, 'number_padding' => 3]);
        self::assertSame('ep-005.mkv', $this->engine->computeName('ep.mkv', $rules, 0));
    }

    public function testNumberingTreatsZeroAsUnsigned(): void
    {
        $rules = $this->rules(['number_enabled' => true, 'number_start' => 0, 'number_padding' => 2]);
        self::assertSame('ep00.mkv', $this->engine->computeName('ep.mkv', $rules, 0));
    }

    // Parity vectors (shared with tests/js/rename-rules.test.js)

    /**
     * @param list<string> $files
     * @param array<string, mixed> $ruleInput
     * @param list<string> $expected
     */
    #[DataProvider('parityVectors')]
    public function testParityVectors(array $files, array $ruleInput, array $expected): void
    {
        self::assertSame($expected, $this->engine->computeBatch($files, RenameRules::fromArray($ruleInput)));
    }

    /** @return array<string, array{list<string>, array<string, mixed>, list<string>}> */
    public static function parityVectors(): array
    {
        $data = self::loadVectorFixture();
        $cases = [];
        /** @var array{name: string, files: list<string>, rules: array<string, mixed>, expected: list<string>} $vector */
        foreach ($data['vectors'] as $vector) {
            $cases[$vector['name']] = [$vector['files'], $vector['rules'], $vector['expected']];
        }
        return $cases;
    }

    /**
     * @param list<array{filename: string, directory: string, modified: int, season: int|null, episode: int|null}> $files
     * @param array<string, mixed> $ruleInput
     * @param list<int> $indexes
     * @param list<string> $expected
     */
    #[DataProvider('numberingVectors')]
    public function testNumberingVectors(array $files, array $ruleInput, array $indexes, array $expected): void
    {
        $rules = RenameRules::fromArray($ruleInput);
        $numbering = array_map(static fn(array $file): RenameNumberingFile => new RenameNumberingFile(
            $file['filename'],
            $file['directory'],
            $file['modified'],
            $file['season'],
            $file['episode'],
        ), $files);

        $computed = $this->engine->numberIndexes($numbering, $rules);

        self::assertSame($indexes, $computed);
        self::assertSame($expected, array_map(
            fn(array $file, int $index): string => $this->engine->computeName($file['filename'], $rules, $index),
            $files,
            $computed,
        ));
    }

    /** @return array<string, array{list<array{filename: string, directory: string, modified: int, season: int|null, episode: int|null}>, array<string, mixed>, list<int>, list<string>}> */
    public static function numberingVectors(): array
    {
        $cases = [];
        foreach (self::loadVectorFixture()['numbering'] as $vector) {
            $cases[$vector['name']] = [$vector['files'], $vector['rules'], $vector['indexes'], $vector['expected']];
        }
        return $cases;
    }

    #[DataProvider('regexValidityVectors')]
    public function testRegexValidityVectors(string $find, bool $valid): void
    {
        self::assertSame($valid, $this->engine->validate($this->rules(['find' => $find, 'match_mode' => 'regex'])) === null);
    }

    /** @return array<string, array{string, bool}> */
    public static function regexValidityVectors(): array
    {
        $cases = [];
        foreach (self::loadVectorFixture()['regexValidity'] as $vector) {
            $cases[$vector['find']] = [$vector['find'], $vector['valid']];
        }
        return $cases;
    }

    public function testNaturalCompareOrdersDigitRunsByValue(): void
    {
        self::assertSame(-1, RenameRuleEngine::naturalCompare('Ep 2', 'Ep 10'));
        self::assertSame(1, RenameRuleEngine::naturalCompare('Ep 10', 'Ep 2'));
        self::assertSame(-1, RenameRuleEngine::naturalCompare('Ep 99999999999999999999', 'Ep 100000000000000000000'));
        self::assertSame(0, RenameRuleEngine::naturalCompare('Ep 1', 'Ep 1'));
    }

    public function testNaturalCompareComparesOtherRunsByCodePoint(): void
    {
        self::assertSame(1, RenameRuleEngine::naturalCompare("a\u{1F600}", "a\u{FFFD}"));
    }

    public function testNumberIndexesOfAnEmptyBatchIsEmpty(): void
    {
        self::assertSame([], $this->engine->numberIndexes([], $this->rules(['number_order' => 'name'])));
    }

    /**
     * @return array{
     *     vectors: list<array{name: string, files: list<string>, rules: array<string, mixed>, expected: list<string>}>,
     *     numbering: list<array{name: string, files: list<array{filename: string, directory: string, modified: int, season: int|null, episode: int|null}>, rules: array<string, mixed>, indexes: list<int>, expected: list<string>}>,
     *     regexValidity: list<array{find: string, valid: bool}>,
     * }
     */
    private static function loadVectorFixture(): array
    {
        $path = dirname(__DIR__, 3) . '/Fixtures/rename-rule-vectors.json';
        $json = file_get_contents($path);
        self::assertIsString($json, 'Could not read rename-rule-vectors fixture.');
        $data = json_decode($json, true);
        self::assertIsArray($data);
        /**
         * @var array{
         *     vectors: list<array{name: string, files: list<string>, rules: array<string, mixed>, expected: list<string>}>,
         *     numbering: list<array{name: string, files: list<array{filename: string, directory: string, modified: int, season: int|null, episode: int|null}>, rules: array<string, mixed>, indexes: list<int>, expected: list<string>}>,
         *     regexValidity: list<array{find: string, valid: bool}>,
         * } $data
         */
        return $data;
    }

    /** A byte the rules do not name stays, so two names that differ in it stay two names. */
    public function testAByteThatIsNotUtf8IsKept(): void
    {
        self::assertSame("P Film \xE9.mkv", $this->engine->computeName("Film \xE9.mkv", $this->rules(['prefix' => 'P ']), 0));
        self::assertSame("Film \xE8.mkv", $this->engine->computeName("Film \xE8.MKV", $this->rules(['ext_transform' => 'lower']), 0));
        self::assertSame("FILM \xE9.mkv", $this->engine->computeName("Film \xE9.mkv", $this->rules(['case_transform' => 'upper']), 0));
        self::assertSame("Movie \xE3\x81.mkv", $this->engine->computeName("Film \xE3\x81.mkv", $this->rules(['find' => 'Film', 'replace_with' => 'Movie']), 0));
    }
}
