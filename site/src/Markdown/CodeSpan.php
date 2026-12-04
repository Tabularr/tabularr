<?php

declare(strict_types=1);

namespace Site\Markdown;

use League\CommonMark\Util\Xml;
use Site\Markdown\Ports\BlockMarkup;
use Site\View\SiteBlocks;

/**
 * A code span that keeps a short command or flag on one line.
 *
 * A browser may break a line after any hyphen or slash, which leaves `hostname -` over `I`. A
 * span of up to `KEPT_LENGTH` characters stays whole. A longer one breaks at its spaces and
 * inside a word longer than that, so a long path or address still wraps. The break rule lives
 * in markup and CSS rather than in the text, so copying the span gives what the page wrote.
 * In a table cell, a kept part marks the places between its words, which counts once the table is
 * too wide for its column.
 */
final class CodeSpan
{
    /**
     * The longest run kept on one line. On the site this many characters measure 217 px with
     * the span's padding, and a numbered step on a 320 px screen leaves 229 px.
     */
    private const int KEPT_LENGTH = 24;

    /** A place between the words of a name, as in `video.frame_rate` or `DisplayAspectRatio`. */
    private const string WORD_BREAK = '/(?<=[\p{L}\p{N})][._])(?=\p{L})|(?<=\p{Ll})(?=\p{Lu})/u';

    public static function spanHtml(string $literal, BlockMarkup $markup = new SiteBlocks(), bool $inTable = false): string
    {
        return $markup->inlineCode(self::inner($literal, $markup, $inTable));
    }

    private static function inner(string $literal, BlockMarkup $markup, bool $inTable): string
    {
        if (mb_strlen($literal) <= self::KEPT_LENGTH) {
            return self::kept($literal, $markup, $inTable);
        }

        $html = '';
        foreach (preg_split('/( +)/', $literal, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$literal] as $part) {
            $html .= trim($part) === '' || mb_strlen($part) > self::KEPT_LENGTH
                ? Xml::escape($part)
                : self::kept($part, $markup, $inTable);
        }

        return $html;
    }

    private static function kept(string $text, BlockMarkup $markup, bool $inTable): string
    {
        $html = Xml::escape($text);

        return $markup->inlineCodeKept($inTable ? (string) preg_replace(self::WORD_BREAK, '<wbr>', $html) : $html);
    }
}
