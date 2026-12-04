<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Library\Rename\RenameRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see RenameRules::fromArray} (loose request-body. Typed rule set, with its
 * defaults, clamps and the placement whitelist) and {@see RenameRules::isNoop} (the
 * "nothing to do" short-circuit whose compound predicate keeps a rename off disk).
 */
final class RenameRulesTest extends TestCase
{
    // fromArray: defaults

    public function testFromArrayFillsEveryFieldWithItsNeutralDefault(): void
    {
        $rules = RenameRules::fromArray([]);

        self::assertSame('', $rules->find);
        self::assertSame('', $rules->replaceWith);
        self::assertFalse($rules->caseSensitive);
        self::assertSame(0, $rules->removePosition);
        self::assertSame(0, $rules->removeCount);
        self::assertSame('', $rules->prefix);
        self::assertSame('', $rules->suffix);
        self::assertSame('', $rules->insertText);
        self::assertSame(0, $rules->insertPos);
        self::assertFalse($rules->numberEnabled);
        self::assertSame(1, $rules->numberStart);
        self::assertSame(1, $rules->numberIncrement);
        self::assertSame(1, $rules->numberPadding);
        self::assertSame('', $rules->numberSeparator);
        self::assertSame('suffix', $rules->numberPlacement);
        self::assertSame(0, $rules->numberPos);
        self::assertFalse($rules->includeExtension);
        self::assertSame(['start', 'start', 'start'], [$rules->removeFrom, $rules->insertFrom, $rules->numberPosFrom]);
        self::assertFalse($rules->numberRestartPerFolder);
        self::assertSame('selection', $rules->numberOrder);
        self::assertFalse($rules->padNumbers);
        self::assertSame(2, $rules->padNumbersWidth);
    }

    public function testFromArrayMapsSnakeCaseInputAndCoercesTypes(): void
    {
        $rules = RenameRules::fromArray([
            'find'              => 'a',
            'replace_with'      => 'b',
            'case_sensitive'    => '1',
            'remove_position'   => '2',
            'remove_count'      => '4',
            'prefix'            => 'pre',
            'suffix'            => 'suf',
            'insert_text'       => 'ins',
            'insert_pos'        => '3',
            'number_enabled'    => 1,
            'number_start'      => '10',
            'number_increment'  => '5',
            'number_padding'    => '3',
            'number_separator'  => '-',
            'number_placement'  => 'prefix',
            'number_pos'        => '7',
            'include_extension' => true,
        ]);

        self::assertSame('a', $rules->find);
        self::assertSame('b', $rules->replaceWith);
        self::assertTrue($rules->caseSensitive);
        self::assertSame(2, $rules->removePosition);
        self::assertSame(4, $rules->removeCount);
        self::assertSame('pre', $rules->prefix);
        self::assertSame('suf', $rules->suffix);
        self::assertSame('ins', $rules->insertText);
        self::assertSame(3, $rules->insertPos);
        self::assertTrue($rules->numberEnabled);
        self::assertSame(10, $rules->numberStart);
        self::assertSame(5, $rules->numberIncrement);
        self::assertSame(3, $rules->numberPadding);
        self::assertSame('-', $rules->numberSeparator);
        self::assertSame('prefix', $rules->numberPlacement);
        self::assertSame(7, $rules->numberPos);
        self::assertTrue($rules->includeExtension);
    }

    // fromArray: placement whitelist

    #[DataProvider('validPlacements')]
    public function testFromArrayKeepsAWhitelistedPlacement(string $placement): void
    {
        self::assertSame(
            $placement,
            RenameRules::fromArray(['number_placement' => $placement])->numberPlacement,
        );
    }

    /** @return array<string, array{string}> */
    public static function validPlacements(): array
    {
        return ['prefix' => ['prefix'], 'suffix' => ['suffix'], 'pos' => ['pos']];
    }

    #[DataProvider('invalidPlacements')]
    public function testFromArrayFallsBackToSuffixForAnUnknownPlacement(mixed $placement): void
    {
        self::assertSame(
            'suffix',
            RenameRules::fromArray(['number_placement' => $placement])->numberPlacement,
        );
    }

    /** @return array<string, array{mixed}> */
    public static function invalidPlacements(): array
    {
        return [
            'garbage'      => ['middle'],
            'empty string' => [''],
            'wrong case'   => ['Prefix'],
        ];
    }

    // fromArray: clamps

    public function testFromArrayClampsNegativePositionsToZero(): void
    {
        $rules = RenameRules::fromArray([
            'remove_position' => -5,
            'remove_count'    => -1,
            'insert_pos'  => -3,
            'number_pos'  => -9,
        ]);

        self::assertSame(0, $rules->removePosition);
        self::assertSame(0, $rules->removeCount);
        self::assertSame(0, $rules->insertPos);
        self::assertSame(0, $rules->numberPos);
    }

    public function testFromArrayClampsPaddingToAtLeastOne(): void
    {
        // Padding has a floor of 1 (a zero-width pad makes no sense).
        self::assertSame(1, RenameRules::fromArray(['number_padding' => 0])->numberPadding);
        self::assertSame(1, RenameRules::fromArray(['number_padding' => -4])->numberPadding);
        self::assertSame(6, RenameRules::fromArray(['number_padding' => 6])->numberPadding);
    }

    public function testFromArrayLeavesNumberStartAndIncrementUnclamped(): void
    {
        // Start/increment may legitimately be negative or zero. No floor.
        $rules = RenameRules::fromArray(['number_start' => -2, 'number_increment' => 0]);

        self::assertSame(-2, $rules->numberStart);
        self::assertSame(0, $rules->numberIncrement);
    }

    // isNoop

    public function testIsNoopIsTrueForAnAllNeutralRuleSet(): void
    {
        self::assertTrue(RenameRules::fromArray([])->isNoop());
    }

    public function testReplaceWithoutAFindTargetIsStillANoop(): void
    {
        // replace_with is inert while find is empty, so it must not defeat the noop.
        self::assertTrue(RenameRules::fromArray(['replace_with' => 'x'])->isNoop());
    }

    public function testInertKnobsDoNotDefeatTheNoop(): void
    {
        // case-sensitivity, extension scope and the numbering shape only matter once
        // some active operation exists; on their own they change nothing.
        self::assertTrue(RenameRules::fromArray([
            'case_sensitive'    => true,
            'include_extension' => true,
            'number_start'      => 99,
            'number_increment'  => 3,
            'number_padding'    => 4,
            'number_separator'  => '-',
            'number_pos'        => 5,
        ])->isNoop());
    }

    #[DataProvider('activeRuleSets')]
    public function testIsNoopIsFalseWhenAnyOperationIsActive(string $key, mixed $value): void
    {
        self::assertFalse(RenameRules::fromArray([$key => $value])->isNoop());
    }

    /** @return array<string, array{string, mixed}> */
    public static function activeRuleSets(): array
    {
        return [
            'find set'       => ['find', 'x'],
            'prefix set'     => ['prefix', 'x'],
            'suffix set'     => ['suffix', 'x'],
            'insert set'     => ['insert_text', 'x'],
            'numbering on'   => ['number_enabled', true],
            'pad numbers on' => ['pad_numbers', '1'],
        ];
    }

    public function testAValidRemovePositionAndCountDefeatsTheNoop(): void
    {
        self::assertFalse(RenameRules::fromArray(['remove_position' => 2, 'remove_count' => 4])->isNoop());
    }

    public function testAZeroRemoveCountIsTreatedAsInactive(): void
    {
        self::assertTrue(RenameRules::fromArray(['remove_position' => 4, 'remove_count' => 0])->isNoop());
    }

    public function testRemovePositionWithoutCountIsInactive(): void
    {
        self::assertTrue(RenameRules::fromArray(['remove_position' => 3])->isNoop());
    }

    public function testASingleCharacterRemoveCountDefeatsTheNoop(): void
    {
        self::assertFalse(RenameRules::fromArray(['remove_position' => 3, 'remove_count' => 1])->isNoop());
    }

    // fromArray: new-family fields (regex / cleanup / case / extension)

    public function testFromArrayDefaultsTheNewFieldsToNeutral(): void
    {
        $rules = RenameRules::fromArray([]);

        self::assertSame('literal', $rules->matchMode);
        self::assertSame('all', $rules->occurrence);
        self::assertFalse($rules->cleanupProblematicChars);
        self::assertSame('-', $rules->cleanupProblematicReplacement);
        self::assertFalse($rules->cleanupEmptyBrackets);
        self::assertFalse($rules->cleanupCollapseSpaces);
        self::assertFalse($rules->cleanupTrim);
        self::assertFalse($rules->normalizeDiacritics);
        self::assertFalse($rules->replaceSymbols);
        self::assertSame('-', $rules->symbolReplacement);
        self::assertSame('keep', $rules->caseTransform);
        self::assertSame('keep', $rules->extTransform);
        self::assertSame('', $rules->extReplace);
    }

    public function testFromArrayMapsTheNewFields(): void
    {
        $rules = RenameRules::fromArray([
            'match_mode'              => 'wildcard',
            'occurrence'              => 'last',
            'cleanup_problematic_chars' => '1',
            'cleanup_problematic_replacement' => '_',
            'cleanup_empty_brackets'  => 1,
            'cleanup_collapse_spaces' => true,
            'cleanup_trim'            => '1',
            'normalize_diacritics'    => '1',
            'replace_symbols'         => true,
            'symbol_replacement'      => '_',
            'case_transform'          => 'title',
            'ext_transform'           => 'replace',
            'ext_replace'             => '.mp4',
        ]);

        self::assertSame('wildcard', $rules->matchMode);
        self::assertSame('last', $rules->occurrence);
        self::assertTrue($rules->cleanupProblematicChars);
        self::assertSame('_', $rules->cleanupProblematicReplacement);
        self::assertTrue($rules->cleanupEmptyBrackets);
        self::assertTrue($rules->cleanupCollapseSpaces);
        self::assertTrue($rules->cleanupTrim);
        self::assertTrue($rules->normalizeDiacritics);
        self::assertTrue($rules->replaceSymbols);
        self::assertSame('_', $rules->symbolReplacement);
        self::assertSame('title', $rules->caseTransform);
        self::assertSame('replace', $rules->extTransform);
        self::assertSame('.mp4', $rules->extReplace);
    }

    #[DataProvider('invalidCaseTransforms')]
    public function testFromArrayFallsBackToKeepForUnknownCaseTransform(mixed $value): void
    {
        self::assertSame('keep', RenameRules::fromArray(['case_transform' => $value])->caseTransform);
    }

    /** @return array<string, array{mixed}> */
    public static function invalidCaseTransforms(): array
    {
        return ['garbage' => ['sPoNgE'], 'empty' => [''], 'wrong case' => ['Title']];
    }

    #[DataProvider('invalidExtTransforms')]
    public function testFromArrayFallsBackToKeepForUnknownExtTransform(mixed $value): void
    {
        self::assertSame('keep', RenameRules::fromArray(['ext_transform' => $value])->extTransform);
    }

    /** @return array<string, array{mixed}> */
    public static function invalidExtTransforms(): array
    {
        return ['garbage' => ['delete'], 'empty' => [''], 'wrong case' => ['Lower']];
    }

    #[DataProvider('validCaseTransforms')]
    public function testFromArrayKeepsAWhitelistedCaseTransform(string $value): void
    {
        self::assertSame($value, RenameRules::fromArray(['case_transform' => $value])->caseTransform);
    }

    /** @return array<string, array{string}> */
    public static function validCaseTransforms(): array
    {
        return ['keep' => ['keep'], 'lower' => ['lower'], 'upper' => ['upper'], 'title' => ['title'], 'sentence' => ['sentence']];
    }

    public function testFromArrayNormalizesExtReplaceToALeadingDot(): void
    {
        self::assertSame('.mkv', RenameRules::fromArray(['ext_replace' => 'mkv'])->extReplace);
        self::assertSame('.mkv', RenameRules::fromArray(['ext_replace' => '.mkv'])->extReplace);
        self::assertSame('', RenameRules::fromArray(['ext_replace' => ''])->extReplace);
    }

    // isNoop: each new family alone defeats the noop

    #[DataProvider('activeNewFamilies')]
    public function testIsNoopIsFalseForEachNewFamilyAlone(string $key, mixed $value): void
    {
        self::assertFalse(RenameRules::fromArray([$key => $value])->isNoop());
    }

    /** @return array<string, array{string, mixed}> */
    public static function activeNewFamilies(): array
    {
        return [
            'problematic chars' => ['cleanup_problematic_chars', true],
            'empty brackets'   => ['cleanup_empty_brackets', true],
            'collapse spaces'  => ['cleanup_collapse_spaces', true],
            'trim'             => ['cleanup_trim', true],
            'diacritics'       => ['normalize_diacritics', true],
            'symbols'          => ['replace_symbols', true],
            'case transform'   => ['case_transform', 'upper'],
            'ext transform'    => ['ext_transform', 'lower'],
        ];
    }

    public function testAMatchChoiceAloneIsStillANoop(): void
    {
        // A match choice without a find pattern replaces nothing. Inert, like case-sensitivity.
        self::assertTrue(RenameRules::fromArray(['match_mode' => 'regex', 'occurrence' => 'last'])->isNoop());
    }

    public function testFromArrayFallsBackForAnUnknownMatchOrOccurrence(): void
    {
        $rules = RenameRules::fromArray(['match_mode' => 'glob', 'occurrence' => 'middle']);

        self::assertSame('literal', $rules->matchMode);
        self::assertSame('all', $rules->occurrence);
    }

    public function testFromArrayMapsEachCountFromToItsOwnField(): void
    {
        $rules = RenameRules::fromArray(['remove_from' => 'end', 'insert_from' => 'start', 'number_pos_from' => 'end']);

        self::assertSame(['end', 'start', 'end'], [$rules->removeFrom, $rules->insertFrom, $rules->numberPosFrom]);
    }

    public function testFromArrayCountsFromTheStartForAnUnknownCountFrom(): void
    {
        $rules = RenameRules::fromArray(['remove_from' => 'END', 'insert_from' => 'middle', 'number_pos_from' => 1]);

        self::assertSame(['start', 'start', 'start'], [$rules->removeFrom, $rules->insertFrom, $rules->numberPosFrom]);
    }

    public function testACountFromAloneIsStillANoop(): void
    {
        self::assertTrue(RenameRules::fromArray(['remove_from' => 'end', 'insert_from' => 'end', 'number_pos_from' => 'end'])->isNoop());
    }

    public function testFromArrayMapsTheNumberingOptions(): void
    {
        $rules = RenameRules::fromArray([
            'number_restart_per_folder' => '1',
            'number_order'              => 'season_episode',
            'pad_numbers'               => '1',
            'pad_numbers_width'         => '4',
        ]);

        self::assertTrue($rules->numberRestartPerFolder);
        self::assertSame('season_episode', $rules->numberOrder);
        self::assertTrue($rules->padNumbers);
        self::assertSame(4, $rules->padNumbersWidth);
    }

    /** @return array<string, array{mixed}> */
    public static function unknownNumberOrders(): array
    {
        return ['unknown' => ['size'], 'wrong case' => ['Name'], 'not a string' => [3]];
    }

    #[DataProvider('unknownNumberOrders')]
    public function testFromArrayFallsBackToSelectionForAnUnknownOrder(mixed $order): void
    {
        self::assertSame('selection', RenameRules::fromArray(['number_order' => $order])->numberOrder);
    }

    public function testFromArrayClampsThePadWidthToAtLeastOne(): void
    {
        self::assertSame(1, RenameRules::fromArray(['pad_numbers_width' => -3])->padNumbersWidth);
        self::assertSame(1, RenameRules::fromArray(['pad_numbers_width' => 0])->padNumbersWidth);
        self::assertSame(2, RenameRules::fromArray(['pad_numbers_width' => ''])->padNumbersWidth);
    }

    public function testAnOrderOrAFolderRestartAloneIsStillANoop(): void
    {
        self::assertTrue(RenameRules::fromArray([
            'number_order'              => 'name',
            'number_restart_per_folder' => '1',
            'pad_numbers_width'         => '5',
        ])->isNoop());
    }

    public function testExtReplaceWithoutReplaceTransformIsStillANoop(): void
    {
        // An extension replacement string is inert unless ext_transform selects it.
        self::assertTrue(RenameRules::fromArray(['ext_replace' => '.mp4'])->isNoop());
    }
}
