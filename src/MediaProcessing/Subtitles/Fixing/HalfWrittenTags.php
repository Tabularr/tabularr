<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing;

/**
 * Keeps a half-written tag of a cue as text a player shows, which every text rule of the fixer
 * passes its change through, as it passes it through {@see BracketBalance}.
 *
 * A player hides an italic, bold, underline, strikeout, or font tag with whatever stands between
 * its `<` and its `>`, and shows a `<` that starts no such tag as it is written, as in the
 * half-written `<i` of `<i[ there > there`. A rule that removes or moves what stands between such
 * a `<` and a later `>`, as the restyle's removal of an underline tag in `</i <u>> Hello` or the
 * space it writes before the bracket of `<i[ there >` would, joins the two into one tag, and the
 * letters inside it leave the screen. A change that turns a `<` a player shows into the start of
 * a tag it did not hold, or that puts more letters inside the tags than they held, would do that,
 * so the rule leaves the text as it was. A rule that removes a whole tag, writes a tag of its
 * own, or removes a `<` passes.
 *
 * An ASS override tag is guarded the same way. A player hides an override block with all it holds,
 * and the codes of an override tag that nothing closes, as in `{\i1 ...42`, end at the first space,
 * which the brace repair closes them at. A rule that removes that space, as the restyle's spacing
 * of an ellipsis would, makes the number one of the codes, so a change that puts more letters or
 * digits inside override blocks and codes than they held leaves the text as it was too.
 */
final class HalfWrittenTags
{
    /**
     * A tag as a player reads it: an italic, bold, underline, strikeout, or font tag, opening or
     * closing, with what its `<` and `>` hold after the tag's name.
     */
    private const string TAG = '/<\/?(?:font|[ibus])(\s[^<>]*)?>/iu';

    /** An override block a player hides whole, as in `{\an8}`. */
    private const string OVERRIDE_BLOCK = '/\{[^{}]*\}/u';

    /**
     * The codes of an override tag that nothing closes, each a backslash and a name with what
     * follows it up to a space, where the name may start with the number of a color, as in `\4a&H00&`,
     * and values in parentheses run to their closing parenthesis, across a space or a row break,
     * as the brace repair reads `\clip(0,0,` and `320,240)` on the next row, or to the end of the
     * text when they hold only numbers, as in a cut `\pos(320,`.
     */
    private const string OVERRIDE_CODE = '/\\\\[1-4]?[a-z]+(?:\((?:[^(){}]|\([^(){}]*\))*\)|\([\d.,\s-]*\z|[^\s\\\\{}()])*/iu';

    /** An attribute a font tag holds, as in color="red", whose letters are no text a player shows. */
    private const string FONT_ATTRIBUTE = '/\s+[a-z-]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'<>]+)/iu';

    /**
     * The text after a rule's change, or the text before it when the change hides a half-written
     * tag's text as the class describes.
     */
    public static function keep(string $before, string $after): string
    {
        return $before === $after || self::keeps($before, $after) ? $after : $before;
    }

    /** Whether a change from one text to another leaves every letter a player showed outside a tag. */
    public static function keeps(string $before, string $after): bool
    {
        $was = self::read($before);
        $is = self::read($after);
        if ($is['hidden'] > $was['hidden']) {
            return false;
        }

        return $is['shown'] >= $was['shown'] || self::newTags($was['tags'], $is['tags']) === [];
    }

    /**
     * The tags of a text, how many of its `<` a player shows because they start no tag, and how
     * many letters and digits its tags hide besides their names and a font tag's attributes, with
     * those its override blocks and the codes of an override tag nothing closes hide.
     *
     * @return array{tags: list<string>, shown: int, hidden: int}
     */
    private static function read(string $text): array
    {
        preg_match_all(self::TAG, $text, $matches);
        $hidden = 0;
        foreach ($matches[0] as $at => $tag) {
            $inside = $matches[1][$at];
            if (stripos($tag, '<font') === 0) {
                $inside = (string) preg_replace(self::FONT_ATTRIBUTE, '', $inside);
            }
            $hidden += (int) preg_match_all('/[\p{L}\p{N}]/u', $inside);
        }
        preg_match_all(self::OVERRIDE_BLOCK, $text, $blocks);
        preg_match_all(self::OVERRIDE_CODE, (string) preg_replace(self::OVERRIDE_BLOCK, ' ', $text), $codes);
        foreach ([...$blocks[0], ...$codes[0]] as $override) {
            $hidden += (int) preg_match_all('/[\p{L}\p{N}]/u', $override);
        }

        return [
            'tags'   => $matches[0],
            'shown'  => substr_count($text, '<') - count($matches[0]),
            'hidden' => $hidden,
        ];
    }

    /**
     * The tags of the second list that the first does not hold, each counted as often as it
     * stands there.
     *
     * @param list<string> $was
     * @param list<string> $is
     * @return list<string>
     */
    private static function newTags(array $was, array $is): array
    {
        $new = [];
        foreach ($is as $tag) {
            $at = array_search($tag, $was, true);
            if ($at === false) {
                $new[] = $tag;
            } else {
                unset($was[$at]);
            }
        }

        return $new;
    }
}
