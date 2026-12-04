<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Utils\Cast;

/**
 * An immutable value object describing one bulk-rename rule set.
 *
 * The front-end preview engine in `web/assets/js/app/rename-rules.js` mirrors these fields.
 * The two implementations share one documented order of operations, in
 * {@see RenameRuleEngine}, so the live preview matches what the server applies.
 *
 * A character position counts Unicode characters rather than bytes, from the start of the
 * name or from its end, as the position's count-from field says.
 */
final readonly class RenameRules
{
    /** The ways Find matches a name. */
    public const array MATCH_MODES = ['literal', 'wildcard', 'regex'];
    /** The matches of Find that Replace changes. */
    public const array OCCURRENCES = ['all', 'first', 'last'];
    /** The ends of the name a position counts from. */
    public const array COUNT_FROM = ['start', 'end'];
    /** The orders the sequential numbers follow. */
    public const array NUMBER_ORDERS = ['selection', 'name', 'modified', 'season_episode'];

    /**
     * @param string $find Text, wildcard pattern or regular expression to search for, as $matchMode says (empty disables replace).
     * @param string $replaceWith Replacement for each replaced match of $find.
     * @param bool $caseSensitive Match $find case-sensitively when true.
     * @param string $matchMode One of 'literal', 'wildcard', 'regex'.
     * @param string $occurrence One of 'all', 'first', 'last'. A wildcard matches the whole name once, so it ignores this.
     * @param int $removePosition First character to remove (1-indexed); 0 disables. From the end, 1 is the last character and the count runs left.
     * @param int $removeCount Number of characters to remove; 0 disables.
     * @param string $removeFrom One of 'start', 'end', the end $removePosition counts from.
     * @param string $prefix Text prepended to the name.
     * @param string $suffix Text appended to the name.
     * @param string $insertText Text inserted at $insertPos (empty disables).
     * @param int $insertPos 0-indexed character position for $insertText (clamped). From the end, 0 is after the last character.
     * @param string $insertFrom One of 'start', 'end', the end $insertPos counts from.
     * @param bool $cleanupProblematicChars Replace characters that are invalid in common Windows/Linux paths when true.
     * @param string $cleanupProblematicReplacement Literal replacement for each run of problematic characters.
     * @param bool $cleanupEmptyBrackets Remove empty bracket pairs "()", "[]", "{}" (possibly whitespace-only) when true.
     * @param bool $cleanupCollapseSpaces Collapse runs of whitespace to a single space when true.
     * @param bool $cleanupTrim Trim leading/trailing whitespace when true.
     * @param bool $normalizeDiacritics Remove diacritic marks from Latin letters while preserving case and other scripts.
     * @param bool $replaceSymbols Replace each run of Unicode symbol characters (including emoji) when true.
     * @param string $symbolReplacement Literal replacement for each run of Unicode symbols.
     * @param string $caseTransform One of 'keep', 'lower', 'upper', 'title', 'sentence'.
     * @param bool $numberEnabled Enable sequential numbering when true.
     * @param int $numberStart First number in the sequence.
     * @param int $numberIncrement Step between consecutive files.
     * @param int $numberPadding Minimum digit width (zero-padded); minimum 1.
     * @param string $numberSeparator Literal text between the number and filename; wraps at-position numbers.
     * @param string $numberPlacement One of 'prefix', 'suffix', 'pos'.
     * @param int $numberPos 0-indexed character position when placement is 'pos' (clamped), counted as $insertPos is.
     * @param string $numberPosFrom One of 'start', 'end', the end $numberPos counts from.
     * @param bool $numberRestartPerFolder Start the count again at $numberStart for the first file of each folder when true.
     * @param string $numberOrder One of 'selection', 'name', 'modified', 'season_episode', the order the numbers follow.
     * @param bool $padNumbers Pad each standalone number in the name shorter than $padNumbersWidth with leading zeros when true.
     * @param int $padNumbersWidth Minimum digit width for $padNumbers; minimum 1.
     * @param bool $includeExtension Apply operations to the extension too when true; otherwise only the stem.
     * @param string $extTransform One of 'keep', 'lower', 'replace'. Transforms the final trailing extension.
     * @param string $extReplace Replacement extension for $extTransform === 'replace' (normalized to a leading dot).
     */
    public function __construct(
        public string $find,
        public string $replaceWith,
        public bool   $caseSensitive,
        public string $matchMode,
        public string $occurrence,
        public int    $removePosition,
        public int    $removeCount,
        public string $removeFrom,
        public string $prefix,
        public string $suffix,
        public string $insertText,
        public int    $insertPos,
        public string $insertFrom,
        public bool   $cleanupProblematicChars,
        public string $cleanupProblematicReplacement,
        public bool   $cleanupEmptyBrackets,
        public bool   $cleanupCollapseSpaces,
        public bool   $cleanupTrim,
        public bool   $normalizeDiacritics,
        public bool   $replaceSymbols,
        public string $symbolReplacement,
        public string $caseTransform,
        public bool   $numberEnabled,
        public int    $numberStart,
        public int    $numberIncrement,
        public int    $numberPadding,
        public string $numberSeparator,
        public string $numberPlacement,
        public int    $numberPos,
        public string $numberPosFrom,
        public bool   $numberRestartPerFolder,
        public string $numberOrder,
        public bool   $padNumbers,
        public int    $padNumbersWidth,
        public bool   $includeExtension,
        public string $extTransform,
        public string $extReplace,
    ) {}

    /**
     * Builds a rule set from a loosely-typed input array such as a request body.
     *
     * An unknown enum value falls back to its neutral value, a number that is not numeric falls
     * back to its field's default, and positions and widths are clamped as the constructor
     * documents.
     *
     * @param array<int|string, mixed> $input
     */
    public static function fromArray(array $input): self
    {
        $placement = Cast::toString($input['number_placement'] ?? 'suffix');
        if (!in_array($placement, ['prefix', 'suffix', 'pos'], true)) {
            $placement = 'suffix';
        }

        $matchMode = Cast::toString($input['match_mode'] ?? 'literal');
        if (!in_array($matchMode, self::MATCH_MODES, true)) {
            $matchMode = 'literal';
        }

        $occurrence = Cast::toString($input['occurrence'] ?? 'all');
        if (!in_array($occurrence, self::OCCURRENCES, true)) {
            $occurrence = 'all';
        }

        $numberOrder = Cast::toString($input['number_order'] ?? 'selection');
        if (!in_array($numberOrder, self::NUMBER_ORDERS, true)) {
            $numberOrder = 'selection';
        }

        $caseTransform = Cast::toString($input['case_transform'] ?? 'keep');
        if (!in_array($caseTransform, ['keep', 'lower', 'upper', 'title', 'sentence'], true)) {
            $caseTransform = 'keep';
        }

        $extTransform = Cast::toString($input['ext_transform'] ?? 'keep');
        if (!in_array($extTransform, ['keep', 'lower', 'replace'], true)) {
            $extTransform = 'keep';
        }

        $extReplace = Cast::toString($input['ext_replace'] ?? '');
        if ($extReplace !== '' && !str_starts_with($extReplace, '.')) {
            $extReplace = '.' . $extReplace;
        }

        return new self(
            find                 : Cast::toString($input['find'] ?? ''),
            replaceWith          : Cast::toString($input['replace_with'] ?? ''),
            caseSensitive        : (bool) ($input['case_sensitive'] ?? false),
            matchMode            : $matchMode,
            occurrence           : $occurrence,
            removePosition       : max(0, Cast::toInt($input['remove_position'] ?? 0)),
            removeCount          : max(0, Cast::toInt($input['remove_count'] ?? 0)),
            removeFrom           : self::countFrom($input['remove_from'] ?? null),
            prefix               : Cast::toString($input['prefix'] ?? ''),
            suffix               : Cast::toString($input['suffix'] ?? ''),
            insertText           : Cast::toString($input['insert_text'] ?? ''),
            insertPos            : max(0, Cast::toInt($input['insert_pos'] ?? 0)),
            insertFrom           : self::countFrom($input['insert_from'] ?? null),
            cleanupProblematicChars: (bool) ($input['cleanup_problematic_chars'] ?? false),
            cleanupProblematicReplacement: Cast::toString($input['cleanup_problematic_replacement'] ?? '-'),
            cleanupEmptyBrackets : (bool) ($input['cleanup_empty_brackets'] ?? false),
            cleanupCollapseSpaces: (bool) ($input['cleanup_collapse_spaces'] ?? false),
            cleanupTrim          : (bool) ($input['cleanup_trim'] ?? false),
            normalizeDiacritics  : (bool) ($input['normalize_diacritics'] ?? false),
            replaceSymbols       : (bool) ($input['replace_symbols'] ?? false),
            symbolReplacement    : Cast::toString($input['symbol_replacement'] ?? '-'),
            caseTransform        : $caseTransform,
            numberEnabled        : (bool) ($input['number_enabled'] ?? false),
            numberStart          : Cast::toInt($input['number_start'] ?? 1, 1),
            numberIncrement      : Cast::toInt($input['number_increment'] ?? 1, 1),
            numberPadding        : max(1, Cast::toInt($input['number_padding'] ?? 1, 1)),
            numberSeparator      : Cast::toString($input['number_separator'] ?? ''),
            numberPlacement      : $placement,
            numberPos            : max(0, Cast::toInt($input['number_pos'] ?? 0)),
            numberPosFrom        : self::countFrom($input['number_pos_from'] ?? null),
            numberRestartPerFolder: (bool) ($input['number_restart_per_folder'] ?? false),
            numberOrder          : $numberOrder,
            padNumbers           : (bool) ($input['pad_numbers'] ?? false),
            padNumbersWidth      : max(1, Cast::toInt($input['pad_numbers_width'] ?? 2, 2)),
            includeExtension     : (bool) ($input['include_extension'] ?? false),
            extTransform         : $extTransform,
            extReplace           : $extReplace,
        );
    }

    /** The end a position counts from, falling back to the start for an unknown value. */
    private static function countFrom(mixed $value): string
    {
        $from = Cast::toString($value ?? 'start');
        return in_array($from, self::COUNT_FROM, true) ? $from : 'start';
    }

    /**
     * Whether the rule set would change no filename, with every field at its neutral state. It
     * short-circuits a run with nothing to do without touching disk.
     *
     * Every rule family that can alter a name is represented here, so a case-only,
     * cleanup-only or extension-only rename does not report that there is nothing to do.
     */
    public function isNoop(): bool
    {
        return $this->find === ''
            && !($this->removePosition > 0 && $this->removeCount > 0)
            && $this->prefix === ''
            && $this->suffix === ''
            && $this->insertText === ''
            && !$this->numberEnabled
            && !$this->padNumbers
            && !$this->cleanupProblematicChars
            && !$this->cleanupEmptyBrackets
            && !$this->cleanupCollapseSpaces
            && !$this->cleanupTrim
            && !$this->normalizeDiacritics
            && !$this->replaceSymbols
            && $this->caseTransform === 'keep'
            && $this->extTransform === 'keep';
    }
}
