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
     * @param SrtLine $line the cue being rewritten, for echo labeling only
     * @param string $text the cue's current text
     * @param SubFixerOptions $config
     * @param array<string, true> $reasons Receives the value of each reason whose rule changed the text.
     * @return string the rewritten text
     */
    public function transform(SrtLine $line, string $text, SubFixerOptions $config, array &$reasons = []): string
    {
        $restyle = FixReason::TextRestyled;

        // Fix hyphenated words
        $text = $this->applyReplacements($line, $text, [
            '/-.?in-.?law\b/m' => '-in-law'], __LINE__, $config, $reasons, $restyle);

        // Fix quotations
        $text = $this->applyReplacements($line, $text, [
            '/(?<!\=)\'\'+|""/m' => '"'], __LINE__, $config, $reasons, $restyle);

        // Fix leading commas
        $text = $this->applyReplacements($line, $text, [
            '/^\h*,\h*/m' => ''], __LINE__, $config, $reasons, $restyle);

        // Add space after dash (dialogs). Checks that the setting asks for the space.
        if ($config->DASH_DIALOG_STYLE === '- ') {
            $text = $this->applyReplacements($line, $text, [
                '/(?<!\S)-(?!-)(?!\s)(?!\d)/um' => $config->DASH_DIALOG_STYLE], __LINE__, $config, $reasons, $restyle);
        }

        // Remove lines containing only symbols, excluding musical notes
        $text = $this->applyReplacements($line, $text, [
            '/\A(?![♫♪♬])\W+\Z/um' => ''], __LINE__, $config, $reasons, $restyle);

        // Remove trailing [ or (
        $text = $this->applyReplacements($line, $text, [
            '/(?:\[|\()$/m' => ''], __LINE__, $config, $reasons, $restyle);

        // An empty row inside a cue, which an SRT file cannot hold.
        $text = $this->applyReplacements($line, $text, [
            '/\n(\s*\n)+/um' => "\n"], __LINE__, $config, $reasons);

        // Remove leading line break
        $text = $this->applyReplacements($line, $text, [
            '/^\s*\n/uim' => ''], __LINE__, $config, $reasons);

        // Replace double spaces
        $text = $this->applyReplacements($line, $text, [
            '/\h\h+/um' => ' '], __LINE__, $config, $reasons, $restyle);

        // Remove double dash with space
        if ($config->DASH_DIALOG_STYLE === '- ') {
            $text = $this->applyReplacements($line, $text, [
                '/' . $config->DASH_DIALOG_STYLE . '-/m' => $config->DASH_DIALOG_STYLE], __LINE__, $config, $reasons, $restyle);
        }

        // Remove lone dash
        $text = $this->applyReplacements($line, $text, [
            '/^\s*-\s*$/m' => ''], __LINE__, $config, $reasons, $restyle);

        // The dash of a cue with one speaker. A second speaker's dash may follow a tag, as in
        // <i>- Yeah?</i>, and then both dashes stay.
        $text = $this->applyReplacements($line, $text, [
            '/^-\s(?=\S)(?!.+(?:\s|>)-\h\S)/s' => ''], __LINE__, $config, $reasons, $restyle);

        // An italic span inside an italic span, which closes the outer span early. The text
        // before, inside, and after the inner span holds no italic tag of its own, so two
        // spans side by side, as in <i>non</i>, <i>nein</i>, are not taken for one span
        // around the other. An inner span that starts right where the outer one starts is a
        // tag written twice, which the rule below repairs.
        $text = $this->applyReplacements($line, $text, [
            '/(?<=<i>)((?:(?!<\/?i>).)+)<i>((?:(?!<\/?i>).)*)<\/i>((?:(?!<\/?i>).)*)(?=<\/i>)/uim' => '$1$2$3'], __LINE__, $config, $reasons);

        // A tag written twice in a row. A space between the two stays, because it may be the
        // space between two words.
        $text = $this->applyReplacements($line, $text, [
            '/(<\/?(?:i|b)>)(?:(\s*)\1)+/uim' => '$1$2'], __LINE__, $config, $reasons);

        // A tag around nothing. A tag around a space or a line break leaves the space or the
        // line break, because it may stand between two words, as in is<i> </i>colonized.
        $text = $this->applyReplacements($line, $text, [
            '/<(i|b)><\/\1>/ui'                       => '',
            '/<(i|b)>\h*\R\s*<\/\1>/ui'               => "\n",
            '/(?<=\S)\h*<(i|b)>\h+<\/\1>\h*(?=\S)/ui' => ' ',
            '/\h*<(i|b)>\h+<\/\1>\h*/ui'              => ''], __LINE__, $config, $reasons, log: 'remove_empty_tags');

        // Fix punctuation outside of tags
        $text = $this->applyReplacements($line, $text, [
            '/(<\/(?:i|b)>)([.?!;,])(?=\s|$)/im' => '$2$1'], __LINE__, $config, $reasons, $restyle, 'remove_empty_tags');

        // Fix extra spaces in tags
        $text = $this->applyReplacements($line, $text, [
            '/(\[|\{|\(|<(?:i|b)>) /im'   => '$1',
            '/ (\]|\}|\)|<\/(?:i|b)>)/im' => '$1'], __LINE__, $config, $reasons, $restyle, 'fix_extra_spaces_in_tags');

        // Add space before/after tags
        $text = $this->applyReplacements($line, $text, [
            '/(?<=\S)(?<!\})(<(?:i|b)>)/ium' => ' $1',
            '/(<\/(?:i|b)>)(?=\S)/ium'       => '$1 '], __LINE__, $config, $reasons, $restyle);

        // Add space in parentheses
        $text = $this->applyReplacements($line, $text, [
            '/(?<!<i>|\})(?<=\S)(\[|\()/ium'             => ' $1',
            '/(\]|\))(?=\S)(?!<\/i>|\{|[[:punct:]])/ium' => '$1 '], __LINE__, $config, $reasons, $restyle);

        // Remove space in ASS tags
        $text = $this->applyReplacements($line, $text, [
            '/(?<=\})\h+(\[|\()/um' => '$1',
            '/(\]|\))\h+(?=\{)/um'  => '$1'], __LINE__, $config, $reasons, $restyle, 'remove_space_in_ass_tags');

        // Brackets, parentheses, or braces around nothing.
        $text = $this->applyRewrites($line, $text, [
            static fn(string $text): string => self::withoutEmptyPair($text, '[', ']'),
            static fn(string $text): string => self::withoutEmptyPair($text, '(', ')'),
            static fn(string $text): string => preg_replace('/\{\s*\}/um', '', $text) ?? $text], __LINE__, $config, $reasons, log: 'remove_empty_tags');

        // A tag left alone on the first or the last row, which leaves that row empty.
        $text = $this->applyReplacements($line, $text, [
            '/(?<=^<(?:i|b)>)\h*\n\h*|\h*\n\h*(?=<\/(?:i|b)>$)/im' => ''], __LINE__, $config, $reasons);

        // Remove wrong tag placement
        $text = $this->applyReplacements($line, $text, [
            '/(^\s*<\/(i|b)>|<(i|b)>\s*$)/uim' => ''], __LINE__, $config, $reasons, $restyle);

        // Fix bracket placement
        $text = $this->applyReplacements($line, $text, [
            '/(\[|\()\h+?(<i>)/um'   => '$2$1',
            '/(<\/i>)\h+?(\]|\))/um' => '$2$1'], __LINE__, $config, $reasons, $restyle);

        // Trim every line
        $text = $this->applyReplacements($line, $text, [
            '/(^\h+|\h+$)/um' => ''], __LINE__, $config, $reasons, $restyle, 'trim_every_line');

        // Replace double musical notes
        $text = $this->applyRewrites($line, $text, [
            self::withSingleNotes(...)], __LINE__, $config, $reasons, $restyle);

        // The top-of-screen tag written twice.
        $text = $this->applyReplacements($line, $text, [
            '/\{\\\\an8\}(\{\\\\an8\})+/m' => '{\an8}'], __LINE__, $config, $reasons);

        // A space before punctuation, as in Wait ! or 1 ,272. The space before an ellipsis that
        // opens a word, as in [Andrea] ...it was, stays.
        $text = $this->applyReplacements($line, $text, [
            '/(?:(?<![♫♪♬\h-])|(?<=[♫♪♬-]\h))\h++(?=[!?.;,])(?!\.{2,}\s*\p{L})/um' => ''], __LINE__, $config, $reasons, $restyle);

        // Replace double punctuations. Brackets and parentheses each run on their own, so a pair
        // the guard keeps, as in (sighs (quietly)), keeps nothing else from being repaired.
        $text = $this->applyReplacements($line, $text, [
            '/([[\]])(?:\h*\1)+/mu'               => '$1',
            '/([()])(?:\h*\1)+/mu'                 => '$1',
            '/([:;,’~=+\/\\\\])(?:\h*\1)+/mu' => '$1',
            '/--(\h*-)+/mu'                        => '--',
            '/\.{3}\.+/m'                          => '...'], __LINE__, $config, $reasons, $restyle);

        // Fix dangling 1-letter word
        $text = $this->applyReplacements($line, $text, [
            '/([.,!?;)\]]) ([a-zA-Z])\n/m' => "$1\n$2 "], __LINE__, $config, $reasons, $restyle);

        // A period that ends the first speaker's words before the second speaker's dash, as in
        // - Yes - No. It runs only in a cue that opens with a dialogue dash, because elsewhere a
        // dash between words, as in the rest of it - the 23rd Psalm, is punctuation.
        if (!preg_match('/\[|]|\(|\)/m', $text) && preg_match('/\A(?:\{[^}]*\}|<[^>]+>)*' . $config->DASH_DIALOG_STYLE . '/u', $text) === 1) {
            $text = $this->applyReplacements($line, $text, [
                '/(?<=\w)(?<!\d|episode)(?= ' . $config->DASH_DIALOG_STYLE . '\w)/im' => '.'], __LINE__, $config, $reasons, $restyle);
        }

        // Add dash if line has dash dialog
        $text = $this->applyReplacements($line, $text, [
            '/\A(?!' . $config->DASH_DIALOG_STYLE . ')(?=[A-Z]).*\s' . $config->DASH_DIALOG_STYLE . '.*/m'
            => $config->DASH_DIALOG_STYLE . '$0'], __LINE__, $config, $reasons, $restyle);

        return $text;
    }

    /**
     * Applies one rule's patterns when its option is on, as {@see self::applyRewrites()} does.
     *
     * @param array<string, string> $patterns
     * @param array<string, true> $reasons
     * @param FixReason $reason Repair Text Errors or Restyle Punctuation and Capitals.
     */
    private function applyReplacements(
        SrtLine $line,
        string $text,
        array $patterns,
        int $codeLine,
        SubFixerOptions $config,
        array &$reasons,
        FixReason $reason = FixReason::TextNormalized,
        string $log = '',
    ): string {
        $rewrites = [];
        foreach ($patterns as $pattern => $replacement) {
            $rewrites[] = static fn(string $text): string => preg_replace($pattern, $replacement, $text) ?? $text;
        }

        return $this->applyRewrites($line, $text, $rewrites, $codeLine, $config, $reasons, $reason, $log);
    }

    /**
     * Applies one rule when its option is on, and records its reason when it changed the text.
     * Each rewrite's change passes through {@see BracketBalance}, so no rule leaves a bracket or a
     * parenthesis open that the source closed, or closes one the source left open.
     *
     * @param list<\Closure(string): string> $rewrites
     * @param array<string, true> $reasons
     * @param FixReason $reason Repair Text Errors or Restyle Punctuation and Capitals.
     */
    private function applyRewrites(
        SrtLine $line,
        string $text,
        array $rewrites,
        int $codeLine,
        SubFixerOptions $config,
        array &$reasons,
        FixReason $reason = FixReason::TextNormalized,
        string $log = '',
    ): string {
        if (!self::runs($reason, $config)) {
            return $text;
        }
        $origText = $text;
        foreach ($rewrites as $rewrite) {
            $text = BracketBalance::keep($text, $rewrite($text));
        }
        if ($text !== $origText) {
            $reasons[$reason->value] = true;
        }
        $this->printer->printPregReplace(
            $line,
            $origText,
            $text,
            basename(__FILE__) . ' (' . $codeLine . ')',
            $log,
        );

        return $text;
    }

    /**
     * The text without a bracket pair around nothing, as in Hello [] there. A pair typed just
     * after an opening bracket that nothing closes, as in [tense music[], is that bracket's
     * opening bracket typed twice, so the stray opening bracket goes and the closing bracket
     * stays, and a pair typed just before a closing bracket that nothing opened, as in []tense
     * music], loses its closing bracket. A pair removed whole between two words leaves one space.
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
            } else {
                $result .= $before !== '' && $after !== '' ? ' ' : $before . $after;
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
     * runs under Repair Text Errors. A closing italic tag with no opening tag is a mistake too,
     * but adding the opening tag turns an upright cue italic on a guess, so that restyles. A bracket, a parenthesis, a quotation mark, or a note may
     * open in one cue and close in a later one, as a quotation or a song does, so balancing
     * those restyles. A quotation mark that pairs with another cue's, which
     * {@see SrtLine::quoteSpansCues()} reports, is left as it is.
     *
     * @param SrtLine $line the cue being rewritten, for echo labeling and its quotation flag
     * @param string $text the cue's current text
     * @param string $textCleanKeepNotes cleaned text snapshot, notes preserved
     * @param string $realPath the source file, for the unfixable report
     * @param array<string, true> $reasons Receives the value of each reason whose symbol changed the text.
     * @return string the rewritten text
     */
    public function fixOpenCloseSymbols(
        SrtLine $line,
        string $text,
        string $textCleanKeepNotes,
        string $realPath,
        SubFixerOptions $config,
        array &$reasons = [],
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

        foreach ($openPunctuations as $openPunctuation => $closePunctuation) {
            $htmlTag = '';
            $assTag = '';
            $reason = in_array($openPunctuation, ['{', '<i>'], true) ? FixReason::TextNormalized : FixReason::TextRestyled;
            if (!self::runs($reason, $config)) {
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
                        $reason = FixReason::TextRestyled;
                    }
                    break;
                default:
                    if (substr_count($text, $openPunctuation) > substr_count($text, $closePunctuation)) {
                        $text = $this->outputFixedCloseSymbols($text, $closePunctuation);
                    } elseif (substr_count($text, $openPunctuation) < substr_count($text, $closePunctuation)) {
                        $text = $this->outputFixedOpenSymbols($text, $openPunctuation);
                    }
            }
            if ($text !== $symbolBefore) {
                $reasons[$reason->value] = true;
            }
        }
        $this->printer->printPregReplace($line, $origText, $text, basename(__FILE__) . ' (' . __LINE__ . ')');

        return $text;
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
