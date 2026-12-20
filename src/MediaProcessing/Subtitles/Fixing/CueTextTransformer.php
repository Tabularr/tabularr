<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * Rewrites a cue's text: the regex catalog that normalizes punctuation, tags,
 * spacing and dialog dashes, plus the pass that balances unclosed symbols.
 *
 * This is the other half of {@see CueAnalyzer}, and together they hold the computation
 * that {@see SrtLine} does not, which is state plus accessors. Where `CueAnalyzer` reads a
 * cue to derive flags, this class rewrites it. Both sit outside `SrtLine` so the rules are
 * callable, and therefore testable, without running the whole plugin pipeline over a real
 * file.
 *
 * Every method takes the text and returns the new text, and none of them writes to the
 * `SrtLine`. `SrtLine::setText()` re-runs the entire formatting pass, so a transformer that
 * called it would recurse forever. The line makes one raw assignment instead, a single
 * commented statement in `updateTextFormatting()`.
 *
 * An `SrtLine` is still passed in for one reason: the debug and report echoes are per-cue
 * and label themselves with the cue's timestamp. Nothing here reads the line's text, which
 * would be stale, since the live text is the threaded local. See `warningHeader()` for the
 * one place that bites.
 *
 * Unlike `CueAnalyzer` this class is not stateless. The report collector is per-run and
 * mutable, because it accumulates the unfixable-symbol report, so the transformer is
 * per-run too and is built by {@see SubFixerPipelineFactory} with the rest of the graph.
 */
final class CueTextTransformer
{
    /**
     * An ASS override tag that nothing closes, as in {\an8 Where are you: the brace and the run of
     * codes after it, each a backslash and a name with its value, when no closing brace follows
     * before the next opening brace, and the spaces that part the codes from the words. A code's
     * name is one a player knows, which may start with the number of the color it sets, as
     * `\4a&H00&` does, so a word that touches a code with no number, as the Hello of `{\kfHello`
     * does, stays a word. A font's or a style's name runs up to a space, because a player reads it
     * so. Values in parentheses may hold a row break, as a wrap at a comma leaves `{\pos(320,` and
     * `50)}`, and parentheses of their own, as a transform's clip does, and the cue may end inside
     * them when they hold only numbers, as a cut `{\pos(320,` does.
     */
    private const string UNCLOSED_OVERRIDE_TAG = '/\{((?:\\\\(?:(?:fn|r)[^\s\\\\{}]*|(?:[1-4][ac]|alpha|an|a|be|blur|bord|b|clip|c|fade|fad|fax|fay|fe|frx|fry|frz|fr|fscx|fscy|fsp|fs|iclip|i|kf|ko|k|move|org|pbo|pos|p|q|shad|s|t|u|xbord|xshad|ybord|yshad)(?:\((?:[^(){}]|\([^(){}]*\))*\)|\([\d.,\s-]*\z|&H[0-9a-f]+&?|-?[\d.]+)?))+)(?![^{}]*\})(\h*)/i';

    /**
     * A row break outside every override block that opens with a code, which the brace repair
     * parts the rows of a cue at. A block a later row closes, as `{\pos(320,` and `50)}` are, is
     * one block that a player hides across the break, so its braces are no stray braces, and so
     * is a block whose row break stands right after its brace.
     */
    private const string ROW_BREAK_OUTSIDE_BLOCKS = '/\{\s*\\\\[^{}]*\}(*SKIP)(*FAIL)|\n/u';

    /**
     * The override blocks and tags at one end of a text, which a player draws with no width, so
     * the text a person sees there is what stands beyond them.
     */
    private const string MARKUP_AT_END = '/(?:\{[^{}]*\}|<\/?[a-z][^<>]*>)+\z/iu';

    /** The override blocks and tags at the start of a text, as {@see self::MARKUP_AT_END} says. */
    private const string MARKUP_AT_START = '/\A(?:\{[^{}]*\}|<\/?[a-z][^<>]*>)+/iu';

    /** A row that holds only a dialogue dash. */
    private const string DASH_ROW = '/^\h*-\h*$/m';

    public function __construct(
        private readonly SubFixerTextTools    $utils,
        private readonly ConsoleReportPrinter $printer,
        private readonly FixReportCollector   $reports,
    ) {}

    /**
     * The normalization catalog, applied in order. The order matters, because several
     * patterns only match text an earlier one has already reshaped.
     *
     * Each rule runs under the option that owns it, as {@see SrtFile::initLines()} explains: a
     * repair of text no correct subtitle holds under Repair Text Errors, and a rewrite into one
     * style under Restyle Punctuation and Capitals.
     *
     * It reads the text and the run's options alone, so a text it left as it was comes through the
     * same again, which {@see SrtLine} counts on.
     *
     * @param SrtLine $line the cue being rewritten, for echo labeling only
     * @param string $text the cue's current text
     * @param SubFixerOptions $config
     * @param array<string, true> $rules Receives the value of each {@see FixRule} that changed the text.
     * @return string the rewritten text
     */
    public function transform(SrtLine $line, string $text, SubFixerOptions $config, array &$rules = []): string
    {
        // Fix hyphenated words
        $text = $this->applyReplacements($line, $text, [
            '/-.?in-.?law\b/m' => '-in-law'], FixRule::InLawHyphen, $config, $rules);

        // Fix quotations
        $text = $this->applyReplacements($line, $text, [
            '/(?<!\=)\'\'+|""/m' => '"'], FixRule::DoubledQuotes, $config, $rules);

        // Fix leading commas
        $text = $this->applyReplacements($line, $text, [
            '/^\h*,\h*/m' => ''], FixRule::LeadingComma, $config, $rules);

        // Add space after dash (dialogs). Checks that the setting asks for the space.
        if ($config->DASH_DIALOG_STYLE === '- ') {
            $text = $this->applyReplacements($line, $text, [
                '/(?<!\S)-(?!-)(?!\s)(?!\d)/um' => $config->DASH_DIALOG_STYLE], FixRule::DashSpace, $config, $rules);
        }

        // Remove lines containing only symbols, excluding musical notes
        $text = $this->applyReplacements($line, $text, [
            '/\A(?![♫♪♬])\W+\Z/um' => ''], FixRule::SymbolsOnly, $config, $rules);

        // Remove trailing [ or (
        $text = $this->applyReplacements($line, $text, [
            '/(?:\[|\()$/m' => ''], FixRule::TrailingBracket, $config, $rules);

        // An empty row inside a cue, which an SRT file cannot hold.
        $text = $this->applyReplacements($line, $text, [
            '/\n(\s*\n)+/um' => "\n"], FixRule::EmptyRow, $config, $rules);

        // Remove leading line break
        $text = $this->applyReplacements($line, $text, [
            '/^\s*\n/uim' => ''], FixRule::LeadingLineBreak, $config, $rules);

        // Replace double spaces
        $text = $this->applyReplacements($line, $text, [
            '/\h\h+/um' => ' '], FixRule::DoubleSpaces, $config, $rules);

        // Remove double dash with space
        if ($config->DASH_DIALOG_STYLE === '- ') {
            $text = $this->applyReplacements($line, $text, [
                '/' . $config->DASH_DIALOG_STYLE . '-/m' => $config->DASH_DIALOG_STYLE], FixRule::DoubleDash, $config, $rules);
        }

        // Remove lone dash
        $text = $this->applyReplacements($line, $text, [
            '/^\s*-\s*$/m' => ''], FixRule::LoneDash, $config, $rules);

        // The dash of a cue with one speaker. A second speaker's dash may follow a tag, as in
        // <i>- Yeah?</i>, and then both dashes stay.
        $text = $this->applyReplacements($line, $text, [
            '/^-\s(?=\S)(?!.+(?:\s|>)-\h\S)/s' => ''], FixRule::SingleSpeakerDash, $config, $rules);

        // An italic span inside an italic span, which closes the outer span early. The text
        // before, inside, and after the inner span holds no italic tag of its own, so two
        // spans side by side, as in <i>non</i>, <i>nein</i>, are not taken for one span
        // around the other. An inner span that starts right where the outer one starts is a
        // tag written twice, which the rule below repairs.
        $text = $this->applyReplacements($line, $text, [
            '/(?<=<i>)((?:(?!<\/?i>).)+)<i>((?:(?!<\/?i>).)*)<\/i>((?:(?!<\/?i>).)*)(?=<\/i>)/uim' => '$1$2$3'], FixRule::NestedItalics, $config, $rules);

        // A tag written twice in a row. A space between the two stays, because it may be the
        // space between two words.
        $text = $this->applyReplacements($line, $text, [
            '/(<\/?(?:i|b)>)(?:(\s*)\1)+/uim' => '$1$2'], FixRule::DoubledTag, $config, $rules);

        // A tag around nothing. A tag around a space or a line break leaves the space or the
        // line break, because it may stand between two words, as in is<i> </i>colonized.
        $text = $this->applyReplacements($line, $text, [
            '/<(i|b)><\/\1>/ui'                       => '',
            '/<(i|b)>\h*\R\s*<\/\1>/ui'               => "\n",
            '/(?<=\S)\h*<(i|b)>\h+<\/\1>\h*(?=\S)/ui' => ' ',
            '/\h*<(i|b)>\h+<\/\1>\h*/ui'              => ''], FixRule::EmptyTag, $config, $rules, log: 'remove_empty_tags');

        // Fix punctuation outside of tags
        $text = $this->applyReplacements($line, $text, [
            '/(<\/(?:i|b)>)([.?!;,])(?=\s|$)/im' => '$2$1'], FixRule::PunctuationInsideTag, $config, $rules, 'remove_empty_tags');

        // A space before an opening tag and after a closing tag that a word touches. It runs before
        // the spaces inside a tag are removed, so the space of Hello<i> there moves out of the tag
        // rather than staying, where removing it would join the words.
        $text = $this->applyReplacements($line, $text, [
            '/(?<=\S)(?<!\})(<(?:i|b)>)/ium' => ' $1',
            '/(<\/(?:i|b)>)(?=\S)/ium'       => '$1 '], FixRule::SpaceAroundTags, $config, $rules);

        // Fix extra spaces in tags. A brace counts only inside the block it opens or closes,
        // because a brace that pairs with no other is text, and the space beside it may be the
        // only one between two words, as in Hello }{ world.
        $text = $this->applyReplacements($line, $text, [
            '/(\[|\(|<(?:i|b)>) /im'   => '$1',
            '/ (\]|\)|<\/(?:i|b)>)/im' => '$1',
            '/\{ (?=[^{}]*\})/m'       => '{',
            '/(\{[^{}]*?) \}/m'        => '$1}'], FixRule::SpaceInsideBrackets, $config, $rules, 'fix_extra_spaces_in_tags');

        // A space before and after a bracket or a parenthesis, and none inside an override code,
        // where a space would change the code, as in {\pos (320,50)}.
        $text = $this->applyReplacements($line, $text, [
            OverrideCodes::skipping('/(?<!<i>|\})(?<=\S)(\[|\()/ium')             => ' $1',
            OverrideCodes::skipping('/(\]|\))(?=\S)(?!<\/i>|\{|[[:punct:]])/ium') => '$1 '], FixRule::SpaceAroundBrackets, $config, $rules);

        // Remove space in ASS tags
        $text = $this->applyReplacements($line, $text, [
            '/(?<=\})\h+(\[|\()/um' => '$1',
            '/(\]|\))\h+(?=\{)/um'  => '$1'], FixRule::SpaceBesideOverrideTag, $config, $rules, 'remove_space_in_ass_tags');

        // Brackets, parentheses, or braces around nothing.
        $text = $this->applyRewrites($line, $text, [
            static fn(string $text): string => self::withoutEmptyPair($text, '[', ']'),
            static fn(string $text): string => self::withoutEmptyPair($text, '(', ')'),
            static fn(string $text): string => preg_replace('/\{\s*\}/um', '', $text) ?? $text], FixRule::EmptyPair, $config, $rules, log: 'remove_empty_tags');

        // A tag left alone on the first or the last row, which leaves that row empty.
        $text = $this->applyReplacements($line, $text, [
            '/(?<=^<(?:i|b)>)\h*\n\h*|\h*\n\h*(?=<\/(?:i|b)>$)/im' => ''], FixRule::TagAloneOnRow, $config, $rules);

        // Remove wrong tag placement
        $text = $this->applyReplacements($line, $text, [
            '/(^\s*<\/(i|b)>|<(i|b)>\s*$)/uim' => ''], FixRule::MisplacedTag, $config, $rules);

        // Fix bracket placement
        $text = $this->applyReplacements($line, $text, [
            '/(\[|\()\h+?(<i>)/um'   => '$2$1',
            '/(<\/i>)\h+?(\]|\))/um' => '$2$1'], FixRule::BracketInsideTag, $config, $rules);

        // Trim every line
        $text = $this->applyReplacements($line, $text, [
            '/(^\h+|\h+$)/um' => ''], FixRule::TrimmedRows, $config, $rules, 'trim_every_line');

        // Replace double musical notes
        $text = $this->applyRewrites($line, $text, [
            self::withSingleNotes(...)], FixRule::DoubledNotes, $config, $rules);

        // The top-of-screen tag written twice.
        $text = $this->applyReplacements($line, $text, [
            '/\{\\\\an8\}(\{\\\\an8\})+/m' => '{\an8}'], FixRule::DoubledTopTag, $config, $rules);

        // A space before punctuation, as in Wait ! or 1 ,272. The space before an ellipsis that
        // opens a word, as in [Andrea] ...it was, stays, and so does the space before a number
        // written with a leading dot or an ellipsis, as in a .45 caliber or at ...3:30, because
        // the dot is part of the number there and removing the space would join two words.
        $text = $this->applyReplacements($line, $text, [
            '/(?:(?<![♫♪♬\h-])|(?<=[♫♪♬-]\h))\h++(?=[!?.;,])(?!\.{2,}\s*\p{L}|\.+\d)/um' => ''], FixRule::SpaceBeforePunctuation, $config, $rules);

        // Replace double punctuations. Brackets and parentheses each run on their own, so a pair
        // the guard keeps, as in (sighs (quietly)), keeps nothing else from being repaired.
        $text = $this->applyReplacements($line, $text, [
            '/([[\]])(?:\h*\1)+/mu'               => '$1',
            '/([()])(?:\h*\1)+/mu'                 => '$1',
            '/([:;,’~=+\/\\\\])(?:\h*\1)+/mu' => '$1',
            '/--(\h*-)+/mu'                        => '--',
            '/\.{3}\.+/m'                          => '...'], FixRule::DoubledPunctuation, $config, $rules);

        // Fix dangling 1-letter word
        $text = $this->applyReplacements($line, $text, [
            '/([.,!?;)\]]) ([a-zA-Z])\n/m' => "$1\n$2 "], FixRule::DanglingLetter, $config, $rules);

        // A period that ends the first speaker's words before the second speaker's dash, as in
        // - Yes - No. It runs only in a cue that opens with a dialogue dash, because elsewhere a
        // dash between words, as in the rest of it - the 23rd Psalm, is punctuation.
        if (!preg_match('/\[|]|\(|\)/m', $text) && preg_match('/\A(?:\{[^}]*\}|<[^>]+>)*' . $config->DASH_DIALOG_STYLE . '/u', $text) === 1) {
            $text = $this->applyReplacements($line, $text, [
                '/(?<=\w)(?<!\d|episode)(?= ' . $config->DASH_DIALOG_STYLE . '\w)/im' => '.'], FixRule::PeriodBetweenSpeakers, $config, $rules);
        }

        // Add dash if line has dash dialog
        $text = $this->applyReplacements($line, $text, [
            '/\A(?!' . $config->DASH_DIALOG_STYLE . ')(?=[A-Z]).*\s' . $config->DASH_DIALOG_STYLE . '.*/m'
            => $config->DASH_DIALOG_STYLE . '$0'], FixRule::MissingFirstDash, $config, $rules);

        return $text;
    }

    /**
     * Applies one rule's patterns when its option is on, as {@see self::applyRewrites()} does.
     *
     * @param array<string, string> $patterns
     * @param array<string, true> $rules
     */
    private function applyReplacements(
        SrtLine $line,
        string $text,
        array $patterns,
        FixRule $rule,
        SubFixerOptions $config,
        array &$rules,
        string $log = '',
    ): string {
        if (!self::runs($rule->reason(), $config)) {
            return $text;
        }
        $origText = $text;
        foreach ($patterns as $pattern => $replacement) {
            $text = self::kept($text, preg_replace($pattern, $replacement, $text) ?? $text);
        }

        return $this->applied($line, $origText, $text, $rule, $rules, $log);
    }

    /**
     * Applies one rule when its option is on, and records the rule when it changed the text.
     * Each rewrite's change passes through {@see BracketBalance}, so no rule leaves a bracket or a
     * parenthesis open that the source closed, or closes one the source left open, through
     * {@see HalfWrittenTags}, so no rule joins a half-written tag into one that hides letters, through
     * {@see WordsBesideMarkup}, so no rule joins two words that only markup and a space stood between,
     * and through {@see self::withoutNewDashRows()}, so no rule leaves a dialogue row holding only its dash.
     *
     * @param list<\Closure(string): string> $rewrites
     * @param array<string, true> $rules
     */
    private function applyRewrites(
        SrtLine $line,
        string $text,
        array $rewrites,
        FixRule $rule,
        SubFixerOptions $config,
        array &$rules,
        string $log = '',
    ): string {
        if (!self::runs($rule->reason(), $config)) {
            return $text;
        }
        $origText = $text;
        foreach ($rewrites as $rewrite) {
            $text = self::kept($text, $rewrite($text));
        }

        return $this->applied($line, $origText, $text, $rule, $rules, $log);
    }

    /** A rewrite's text, or the text before it where the rewrite broke what the guards of {@see applyRewrites()} keep. */
    private static function kept(string $text, string $rewritten): string
    {
        return $rewritten === $text
            ? $text
            : self::withoutNewDashRows($text, WordsBesideMarkup::keep($text, HalfWrittenTags::keep($text, BracketBalance::keep($text, $rewritten))));
    }

    /**
     * Records the rule and reports the change when the rule changed the text.
     *
     * @param array<string, true> $rules
     */
    private function applied(SrtLine $line, string $origText, string $text, FixRule $rule, array &$rules, string $log): string
    {
        if ($text !== $origText) {
            $rules[$rule->value] = true;
            $this->printer->printPregReplace($line, $origText, $text, basename(__FILE__) . ' (' . $rule->value . ')', $log);
        }

        return $text;
    }

    /**
     * The text without a bracket pair around nothing, as in Hello [] there. A pair typed just
     * after an opening bracket that nothing closes, as in [tense music[], is that bracket's
     * opening bracket typed twice, so the stray opening bracket goes and the closing bracket
     * stays, and a pair typed just before a closing bracket that nothing opened, as in []tense
     * music], loses its closing bracket. A pair removed whole between two words leaves one space,
     * whether or not a space stood beside it, as in Hello[ ]there.
     */
    public static function withoutEmptyPair(string $text, string $open, string $close): string
    {
        $pattern = '/(\h*)' . preg_quote($open, '/') . '\s*' . preg_quote($close, '/') . '(\h*)/u';
        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
            return $text;
        }
        $result = '';
        $from = 0;
        foreach ($matches as $match) {
            [$whole, $at] = $match[0];
            $before = $match[1][0];
            $after = $match[2][0];
            $result .= substr($text, $from, $at - $from);
            $from = $at + strlen($whole);
            if (BracketBalance::openAtEnd(substr($text, 0, $at), $open, $close) > 0) {
                $result .= $close . $after;
            } elseif (BracketBalance::unopenedIn(substr($text, $from), $open, $close) > 0) {
                $result .= $before . $open;
            } elseif ($before !== '' && $after !== '') {
                $result .= ' ';
            } else {
                $result .= ($before . $after) === '' && self::spacedApart($result, substr($text, $from), false) ? ' ' : $before . $after;
            }
        }

        return $result . substr($text, $from);
    }

    /**
     * The text with each run of musical notes on a row written as one note, as in ♪♪ La la. A
     * run between the closing note of one song and the opening note of the next, which an odd
     * number of notes stands before and after on its row, stays two notes, as in ♪ First ♪ ♪
     * Second ♪, so both songs keep a note at each end.
     */
    public static function withSingleNotes(string $text): string
    {
        $rows = [];
        foreach (explode("\n", $text) as $row) {
            if (preg_match_all('/[♫♪♬](?:\h*[♫♪♬])+/u', $row, $runs, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
                $rows[] = $row;
                continue;
            }
            $result = '';
            $from = 0;
            foreach ($runs as $run) {
                [$notes, $at] = $run[0];
                $result .= substr($row, $from, $at - $from);
                $from = $at + strlen($notes);
                $first = mb_substr($notes, 0, 1);
                $last = mb_substr($notes, -1);
                $between = preg_match_all('/[♫♪♬]/u', substr($row, 0, $at)) % 2 === 1 && preg_match_all('/[♫♪♬]/u', substr($row, $from)) % 2 === 1;
                $result .= $between ? $first . ' ' . $last : $first;
            }
            $rows[] = $result . substr($row, $from);
        }

        return implode("\n", $rows);
    }

    /**
     * The text with each brace that opens or closes no ASS override block repaired, so no word
     * a player shows ends up inside one. A player hides everything between two braces, and an
     * override tag starts with a backslash, as {\an8} and {\i1} do.
     *
     * An override tag that nothing closes, as in {\an8 Where are you, is closed right after its
     * codes. A brace that a bracket or a parenthesis closes on its row, as in {Heyman] or
     * {sighs), is that bracket typed with the wrong key, so it becomes the bracket, and a closing
     * brace that ends a bracket or a parenthesis the row opened, as in [Heyman}, becomes the
     * closing bracket. Any other brace that pairs with none on its row is removed, and the words
     * around it stay. A block the source closed stays as it is, because a player hides it already,
     * and that holds for a block that opens with a code and closes on a later row.
     * A player draws a block or a tag with no width, so a repair between two words leaves the
     * space that parted them, as in now{\an8} go, where the source read now{\an8 go.
     */
    public static function withRepairedBraces(string $text): string
    {
        $text = preg_replace_callback(
            self::UNCLOSED_OVERRIDE_TAG,
            static function (array $match) use ($text): string {
                $before = substr($text, 0, $match[0][1]);
                $rowStart = strrpos($before, "\n");
                $row = $rowStart === false ? $before : substr($before, $rowStart + 1);
                $shown = self::visibleEnd($row);
                $apart = $match[2][0] !== ''
                    ? preg_match('/\S\z/u', $shown) === 1
                    : WordsBesideMarkup::wordEndsAt($shown) && WordsBesideMarkup::wordStartsAt(substr($text, $match[0][1] + strlen($match[0][0])));

                return '{' . $match[1][0] . '}' . ($apart ? ' ' : '');
            },
            $text,
            flags: PREG_OFFSET_CAPTURE,
        ) ?? $text;

        return implode("\n", array_map(self::rowWithRepairedBraces(...), preg_split(self::ROW_BREAK_OUTSIDE_BLOCKS, $text) ?: [$text]));
    }

    /** One row with its stray braces repaired, as {@see self::withRepairedBraces()} describes. */
    private static function rowWithRepairedBraces(string $row): string
    {
        if (preg_match_all('/\{[^{}]*\}|(\h*)(?!\{[^{}]*\})([{}])(\h*)/u', $row, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) < 1) {
            return $row;
        }
        $result = '';
        $from = 0;
        foreach ($matches as $match) {
            [$whole, $at] = $match[0];
            $result .= substr($row, $from, $at - $from);
            $from = $at + strlen((string) $whole);
            if (!isset($match[2][0])) {
                $result .= $whole;
                continue;
            }
            $before = (string) $match[1][0];
            $after = (string) $match[3][0];
            $bracket = $match[2][0] === '{'
                ? self::openingBracketFor($result . $before, substr($row, (int) $match[2][1] + 1))
                : self::closingBracketFor($result . $before);
            if ($bracket !== '') {
                $result .= $before . $bracket . $after;
            } elseif (self::spacedApart($result, substr($row, $from), $before . $after !== '')) {
                $result .= ' ';
            }
        }

        return $result . substr($row, $from);
    }

    /**
     * Whether the brace removed between two parts of a row leaves a space between them, which it
     * does when a space stood beside it or a word stands on each side of it, as in Hello}{world,
     * where a rule removed the spaces beside the braces. A block or a tag beside the brace is
     * looked through, as in Hello}{\i1}world, because a player draws it with no width.
     */
    private static function spacedApart(string $before, string $after, bool $spaced): bool
    {
        $before = self::visibleEnd($before);
        $after = preg_replace(self::MARKUP_AT_START, '', $after) ?? $after;
        if ($before === '' || $after === '' || preg_match('/\s\z/u', $before) === 1 || preg_match('/\A\s/u', $after) === 1) {
            return false;
        }

        return $spaced || (preg_match('/[\p{L}\p{N}]\z/u', $before) === 1 && preg_match('/\A[\p{L}\p{N}]/u', $after) === 1);
    }

    /** The text without the override blocks and tags at its end, as {@see self::MARKUP_AT_END} says. */
    private static function visibleEnd(string $text): string
    {
        return preg_replace(self::MARKUP_AT_END, '', $text) ?? $text;
    }

    /**
     * The opening bracket a stray opening brace stands for, which is the one that the first
     * bracket after it closes when nothing before it opened that bracket, or none.
     */
    private static function openingBracketFor(string $before, string $after): string
    {
        if (preg_match('/[\[\](){}]/', $after, $next) !== 1) {
            return '';
        }

        return match ($next[0]) {
            ']' => BracketBalance::openAtEnd($before, '[', ']') === 0 ? '[' : '',
            ')' => BracketBalance::openAtEnd($before, '(', ')') === 0 ? '(' : '',
            default => '',
        };
    }

    /**
     * The closing bracket a stray closing brace stands for, which closes the bracket or the
     * parenthesis the row opened last and nothing closed yet, or none.
     */
    private static function closingBracketFor(string $before): string
    {
        $square = BracketBalance::openAtEnd($before, '[', ']') > 0 ? (int) strrpos($before, '[') : -1;
        $round = BracketBalance::openAtEnd($before, '(', ')') > 0 ? (int) strrpos($before, '(') : -1;
        if ($square < 0 && $round < 0) {
            return '';
        }

        return $square > $round ? ']' : ')';
    }

    /**
     * The text after a change, without the rows holding only a dialogue dash when the change left
     * more of them than the text held before, as a repair that takes away the symbol after a
     * speaker's dash does. A row with only its dash shows no words, so it goes with the symbol.
     */
    public static function withoutNewDashRows(string $before, string $after): string
    {
        if ($before === $after || preg_match_all(self::DASH_ROW, $after) <= preg_match_all(self::DASH_ROW, $before)) {
            return $after;
        }

        return implode("\n", array_filter(
            explode("\n", $after),
            static fn(string $row): bool => preg_match('/\A\h*-\h*\z/', $row) !== 1,
        ));
    }

    /** Whether the option that owns a rule of this reason is on. */
    private static function runs(FixReason $reason, SubFixerOptions $config): bool
    {
        return $reason === FixReason::TextRestyled ? $config->RESTYLE_TEXT_ENABLED : $config->NORMALIZE_TEXT_ENABLED;
    }

    /**
     * Balances symbols the cue opens but never closes (or vice versa): brackets,
     * quotes, italics tags and musical notes.
     *
     * `$textCleanKeepNotes` is the cue's cleaned text as it stood before this pass ran. It
     * is the line's already-computed property, so the note branches below test a snapshot
     * that earlier iterations of this loop may have invalidated. That staleness is the
     * frozen behavior. Do not recompute it per iteration.
     *
     * An unclosed italic tag or ASS brace is a mistake no correct subtitle holds, so its repair
     * runs under Repair Text Errors. A brace is repaired as {@see self::withRepairedBraces()}
     * says, and never closed at the end of the cue, because a player hides everything between two
     * braces, so the words after a stray brace would leave the screen. A closing italic tag with no opening tag is a mistake too,
     * but adding the opening tag turns an upright cue italic on a guess, so that restyles. A bracket, a parenthesis, a quotation mark, or a note may
     * open in one cue and close in a later one, as a quotation or a song does, so balancing
     * those restyles, except where a stray brace typed in its place pairs it, as in `{Heyman]`,
     * because the bracket is then there and only the brace's repair may change it. A quotation
     * mark that pairs with another cue's, which
     * {@see SrtLine::quoteSpansCues()} reports, is left as it is.
     *
     * @param SrtLine $line the cue being rewritten, for echo labeling and its quotation flag
     * @param string $text the cue's current text
     * @param string $textCleanKeepNotes cleaned text snapshot, notes preserved
     * @param string $realPath the source file, for the unfixable report
     * @param array<string, true> $rules Receives the value of each {@see FixRule} whose symbol changed the text.
     * @return string the rewritten text
     */
    public function fixOpenCloseSymbols(
        SrtLine $line,
        string $text,
        string $textCleanKeepNotes,
        string $realPath,
        SubFixerOptions $config,
        array &$rules = [],
    ): string {
        $origText = $text;

        $openPunctuations = [
            '{'   => '}',
            '['   => ']',
            '('   => ')',
            '"'   => '"',
            '<i>' => '</i>',
            '♫'   => '♫',
            '♪'   => '♪',
            '♬'   => '♬',
        ];
        $symbolRules = [
            '{'   => FixRule::StrayBrace,
            '['   => FixRule::UnpairedBracket,
            '('   => FixRule::UnpairedParenthesis,
            '"'   => FixRule::UnpairedQuotationMark,
            '<i>' => FixRule::UnclosedItalic,
        ];

        foreach ($openPunctuations as $openPunctuation => $closePunctuation) {
            $htmlTag = '';
            $assTag = '';
            $rule = $symbolRules[$openPunctuation] ?? FixRule::UnpairedNote;
            if (!self::runs($rule->reason(), $config)) {
                continue;
            }
            if ($openPunctuation === '"' && $line->quoteSpansCues()) {
                continue;
            }
            $symbolBefore = $text;

            switch ($openPunctuation) {
                case '♫':
                case '♪':
                case '♬':
                    if ($this->utils->isOdd(substr_count($textCleanKeepNotes, $openPunctuation))) {
                        if (preg_match('/\A(?:\{.+?\}|<.+?>|\s)*' . $openPunctuation . '/sum', $textCleanKeepNotes)) {
                            $text = $this->tagHandlerClose($text, $htmlTag);
                            $text = trim($text) . ' ' . $closePunctuation . $htmlTag;
                        } elseif (preg_match('/' . $closePunctuation . '(?:<.+?>|\s)*\Z/sum', $textCleanKeepNotes)) {
                            $text = $this->tagHandlerOpen($text, $htmlTag, $assTag);
                            $text = $assTag . $htmlTag . $openPunctuation . ' ' . trim($text);
                        } elseif (preg_match('/^(?:\{.+?\}|<.+?>|\s)*' . $openPunctuation . '/sum', $textCleanKeepNotes)) {
                            $text = $this->tagHandlerClose($text, $htmlTag);
                            $text = trim($text) . ' ' . $closePunctuation . $htmlTag;
                        } elseif (preg_match('/' . $closePunctuation . '(?:<.+?>|\s)*$/sum', $textCleanKeepNotes)) {
                            $text = $this->tagHandlerOpen($text, $htmlTag, $assTag);
                            $text = $assTag . $htmlTag . $openPunctuation . ' ' . trim($text);
                        } else {
                            $this->reportUnfixable($line, $text, $realPath, 'Error: cannot fix a single musical note:');
                        }
                    }
                    break;
                case '"':
                    if ($this->utils->isOdd(substr_count($text, $openPunctuation))) {
                        if (preg_match('/\A(?:\{.+?\}|<.+?>|\s)*' . $openPunctuation . '/sum', $text)) {
                            $text = $this->outputFixedCloseSymbols($text, $closePunctuation);
                        } elseif (preg_match('/' . $closePunctuation . '(?:<.+?>|\s|[.,!?;])*\Z/sum', $text)) {
                            $text = $this->outputFixedOpenSymbols($text, $openPunctuation);
                        } elseif (preg_match('/(\s|-)' . $openPunctuation . '\S/um', $text) && !preg_match('/\)|\]/m', $text)) {
                            $text = $this->outputFixedCloseSymbols($text, $closePunctuation);
                        } elseif (preg_match('/\S' . $openPunctuation . '\s/um', $text) && !preg_match('/\(|\[/m', $text)) {
                            $text = $this->outputFixedOpenSymbols($text, $openPunctuation);
                        } else {
                            $this->reportUnfixable($line, $text, $realPath, 'Error: cannot fix a single quote:');
                        }
                    }
                    break;
                case '{':
                    $text = self::withRepairedBraces($text);
                    break;
                case '<i>':
                    // A player ends the italics of a cue at its end, so the missing closing tag
                    // changes nothing on screen and is a repair. A closing tag with no opening
                    // tag shows the cue upright, and turning it italic is a guess, so it is part
                    // of the restyle, and never runs on a cue that already starts in italics.
                    if (substr_count($text, $openPunctuation) > substr_count($text, $closePunctuation)) {
                        $text = $this->outputFixedCloseSymbols($text, $closePunctuation);
                    } elseif (
                        substr_count($text, $openPunctuation) < substr_count($text, $closePunctuation)
                        && self::runs(FixReason::TextRestyled, $config)
                        && preg_match('/\A(?:\{[^}]*\})?<i>/i', $text) !== 1
                    ) {
                        $text = $this->outputFixedOpenSymbols($text, $openPunctuation);
                        $rule = FixRule::UnopenedItalic;
                    }
                    break;
                default:
                    if (self::strayBracePairs($text, $openPunctuation, $closePunctuation)) {
                        break;
                    }
                    if (substr_count($text, $openPunctuation) > substr_count($text, $closePunctuation)) {
                        $text = $this->outputFixedCloseSymbols($text, $closePunctuation);
                    } elseif (substr_count($text, $openPunctuation) < substr_count($text, $closePunctuation)) {
                        $text = $this->outputFixedOpenSymbols($text, $openPunctuation);
                    }
            }
            $text = WordsBesideMarkup::keep($symbolBefore, HalfWrittenTags::keep($symbolBefore, self::withoutNewDashRows($symbolBefore, $text)));
            if ($text !== $symbolBefore) {
                $rules[$rule->value] = true;
            }
        }
        $this->printer->printPregReplace($line, $origText, $text, basename(__FILE__) . ' (' . __LINE__ . ')');

        return $text;
    }

    /**
     * Whether a brace typed in place of a bracket or a parenthesis pairs the one the cue leaves
     * open or unopened, as `{Heyman]` or `(sighs}` does, so the cue needs no second bracket at its
     * far end. A brace that an ASS tag closes, as in `{\an8}`, pairs nothing.
     */
    private static function strayBracePairs(string $text, string $open, string $close): bool
    {
        return preg_match('/\{[^{}]*' . preg_quote($close, '/') . '/u', $text) === 1
            || preg_match('/' . preg_quote($open, '/') . '[^{}]*\}/u', $text) === 1;
    }

    /**
     * Prints an unfixable-symbol warning and files it in the run's report.
     *
     * The header is built with `outputLine: false` and the text appended here rather than
     * letting `warningHeader()` read it off the line, so that it prints the live text.
     * The bytes match what the `$outputLine` branch appends, which is
     * `$line->getText() . PHP_EOL . PHP_EOL`. Reading it from the line would print the cue
     * as it was before this pass began, because the working text is the threaded local
     * until `SrtLine` assigns it back.
     */
    private function reportUnfixable(SrtLine $line, string $text, string $realPath, string $title): void
    {
        $echo = $this->printer->warningHeader($line, 'red', 'black', $title)
            . $text . PHP_EOL . PHP_EOL;
        $this->printer->write($echo);
        $this->reports->addUnfixable(PHP_EOL . trim($echo) . PHP_EOL . $this->printer->color('dark gray')
            . basename($realPath) . $this->printer->color() . PHP_EOL . PHP_EOL);
    }

    private function tagHandlerClose(string $text, string &$htmlTag): string
    {
        if (str_ends_with($text, '</i>')) {
            $htmlTag = '</i>';
            $text = substr($text, 0, strlen($text) - strlen($htmlTag));
        }

        return $text;
    }

    private function tagHandlerOpen(string $text, string &$htmlTag, string &$assTag): string
    {
        if (str_contains($text, '{\an8}')) {
            $assTag = '{\an8}';
            $text = str_replace($assTag, '', $text);
        }
        if (str_starts_with($text, '<i>')) {
            $htmlTag = '<i>';
            $text = substr($text, strlen($htmlTag));
        }

        return $text;
    }

    private function outputFixedOpenSymbols(string $text, string $punctuation): string
    {
        if (preg_match('/\A\{\\\\an8\}[♫♪♬] <i>/ium', $text, $matches)) {
            $text = str_replace($matches[0], $matches[0] . $punctuation, $text);
        } elseif (preg_match('/\A\{\\\\an8\}/ium', $text, $matches)) {
            $text = str_replace($matches[0], $matches[0] . $punctuation, $text);
        } elseif (preg_match('/\A<i>/ium', $text, $matches)) {
            $text = str_replace($matches[0], $matches[0] . $punctuation, $text);
        } else {
            $text = $punctuation . trim($text);
        }

        return $text;
    }

    private function outputFixedCloseSymbols(string $text, string $punctuation): string
    {
        if (preg_match('/<\/i> [♫♪♬]\Z/ium', $text, $matches)) {
            $text = str_replace($matches[0], $punctuation . $matches[0], $text);
        } elseif (preg_match('/<\/i>\Z/ium', $text, $matches)) {
            $text = str_replace($matches[0], $punctuation . $matches[0], $text);
        } else {
            $text = trim($text) . $punctuation;
        }

        return $text;
    }
}
