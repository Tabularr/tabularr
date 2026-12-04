<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * Formats the block of lines the application writes to its log when it starts, which is the
 * identity header Plex Media Server and Kometa print at boot.
 *
 * It is formatting alone. It is handed a title and an ordered map of label to value and
 * knows nothing about where the facts came from. {@see \App\Web\Services\StartupBannerBuilder}
 * gathers them, which keeps this class free of dependencies and testable.
 *
 * The banner is a box because it competes for attention with a log the app writes to
 * continuously, and an operator asking what is running and against which database finds it
 * by eye while scrolling. The ruled box is the shape that survives that, which is why both
 * reference implementations use one.
 *
 * A long value wraps and is never truncated. A value too wide for the box continues on the
 * next line, indented to sit under the start of the value so the label column stays
 * readable:
 *
 *     |     Background Services: background=[BackgroundLauncher] Background runner     |
 *     |                          launched (pid=12345).                                 |
 *
 * The fields most likely to be long are the database path and the background-services
 * summary, which are what the banner is read to check. Overflowing past the right edge
 * defeats the box, because a single 180-character line stops the whole thing reading as one
 * shape.
 *
 * Wrapping happens on whitespace first, and then, for a single token too wide to fit, which
 * in practice is a path, after a `/` or `\`. It never breaks mid-segment: the pieces
 * concatenate back into the original string with nothing added or lost, so a directory name
 * is never cut in half. Only a single segment wider than the box overflows, which takes a
 * directory name of about 90 characters.
 */
final class StartupBanner
{
    /**
     * The total width of a full-width line.
     *
     * It is sized by the widest field the banner routinely carries rather than copied from
     * elsewhere. `Background Services` has the longest label, a 26-column prefix once
     * indented, and the longest routine value, and at Kometa's 100 its healthy summary
     * wrapped onto a second line by seven columns. A field that wraps on a healthy boot
     * reads as something being wrong with it, and 110 clears every non-path summary the
     * launcher and supervisor produce.
     *
     * It is no wider. Every line here is written through the logger, so it carries a
     * 47-column timestamp prefix in the file, which makes the box that much wider than it
     * looks when someone reads it, and past this it stops fitting a normal terminal. An
     * unbounded value, such as a summary naming a script that was not found, still wraps,
     * which is right for an error case that no width fixes.
     */
    public const int WIDTH = 110;

    /** The left and right box edge. */
    private const string EDGE = '|';

    /** The horizontal rule fill. */
    private const string RULE = '=';

    /** The indent applied to every field line inside the box. */
    private const int INDENT = 5;

    /**
     * Renders the banner.
     *
     * @param string $title The centered headline.
     * @param array<string, string> $fields Ordered label-to-value pairs. A value too wide for
     *        the box occupies more than one line.
     * @return list<string> Lines without trailing newlines, ready to log verbatim.
     */
    public function render(string $title, array $fields): array
    {
        $lines = [
            $this->rule(),
            $this->blank(),
            $this->centered($title),
            $this->blank(),
            $this->rule(),
        ];

        foreach ($fields as $label => $value) {
            foreach ($this->field($label, $value) as $line) {
                $lines[] = $line;
            }
        }

        $lines[] = $this->rule();

        return $lines;
    }

    /** A full-width rule between the box edges. */
    private function rule(): string
    {
        return self::EDGE . str_repeat(self::RULE, self::WIDTH - 2) . self::EDGE;
    }

    /** An empty boxed line. */
    private function blank(): string
    {
        return $this->boxed('');
    }

    /** A boxed line with its content centered. */
    private function centered(string $text): string
    {
        $inner = self::WIDTH - 2;
        $slack = $inner - mb_strlen($text, 'UTF-8');
        if ($slack <= 0) {
            return $this->boxed($text);
        }

        $left = intdiv($slack, 2);

        return self::EDGE . str_repeat(' ', $left) . $text . str_repeat(' ', $slack - $left) . self::EDGE;
    }

    /**
     * A boxed label and value field, as one line or several.
     *
     * A continuation line is indented to the width of the indent plus the label, so a
     * wrapped value reads as one column rather than as a second unlabeled field.
     *
     * @return list<string>
     */
    private function field(string $label, string $value): array
    {
        $prefix = str_repeat(' ', self::INDENT) . $label . ': ';
        $continuation = str_repeat(' ', mb_strlen($prefix, 'UTF-8'));
        $available = (self::WIDTH - 2) - mb_strlen($prefix, 'UTF-8');

        $lines = [];
        foreach ($this->wrap($value, $available) as $index => $chunk) {
            $lines[] = $this->boxed(($index === 0 ? $prefix : $continuation) . $chunk);
        }

        return $lines;
    }

    /**
     * Splits a value into chunks that fit `$width` columns.
     *
     * It breaks on spaces first. A single word too wide to fit, which in practice is a path,
     * is then broken at its own separators by {@see splitPath()}.
     *
     * @return list<string>
     */
    private function wrap(string $value, int $width): array
    {
        if ($width < 1 || mb_strlen($value, 'UTF-8') <= $width) {
            return [$value];
        }

        $chunks = [];
        $current = '';

        foreach (explode(' ', $value) as $word) {
            if (mb_strlen($word, 'UTF-8') > $width) {
                // The word is too wide to share a line, so what is buffered is flushed and
                // the word occupies whole lines of its own. Its pieces are never rejoined
                // with a space, which would insert a character into a path.
                if ($current !== '') {
                    $chunks[] = $current;
                }
                $pieces = $this->splitPath($word, $width);
                // The tail stays open so a following word can share its line, and
                // everything before it is full-width and is emitted.
                $tail = (string) array_pop($pieces);
                foreach ($pieces as $piece) {
                    $chunks[] = $piece;
                }
                $current = $tail;
                continue;
            }

            if ($current === '') {
                $current = $word;
                continue;
            }
            if (mb_strlen($current . ' ' . $word, 'UTF-8') <= $width) {
                $current .= ' ' . $word;
                continue;
            }
            $chunks[] = $current;
            $current = $word;
        }

        $chunks[] = $current;

        return $chunks;
    }

    /**
     * Breaks an over-wide token at path separators, packing greedily.
     *
     * It breaks only after a `/` or `\`, so no directory or filename is cut in half and the
     * pieces concatenate back into the original string with nothing added or lost. A single
     * segment wider than the box, which takes a directory name of about 90 characters, keeps
     * its line and overflows, where a ragged edge is the better outcome.
     *
     * @return list<string> Always at least one element.
     */
    private function splitPath(string $token, int $width): array
    {
        $segments = preg_split('#(?<=[/\\\\])#u', $token, -1, PREG_SPLIT_NO_EMPTY);
        if ($segments === false || count($segments) < 2) {
            return [$token];
        }

        $chunks = [];
        $current = '';

        foreach ($segments as $segment) {
            if ($current !== '' && mb_strlen($current . $segment, 'UTF-8') > $width) {
                $chunks[] = $current;
                $current = '';
            }
            $current .= $segment;
        }

        $chunks[] = $current;

        return $chunks;
    }

    /**
     * Wraps content in the box edges, padding to the full width.
     *
     * It pads by characters rather than bytes. `str_pad()` counts bytes, and this app writes
     * a multi-byte dash into its log lines, which costs three bytes and one column, so a
     * byte-padded box closes two columns early on the lines that carry one. Any non-ASCII
     * value, such as an accented path or username, does the same.
     *
     * An over-long string is left alone, which is how an overflow line keeps its closing
     * edge, as the class docblock says.
     */
    private function boxed(string $content): string
    {
        $slack = (self::WIDTH - 2) - mb_strlen($content, 'UTF-8');

        return self::EDGE . $content . ($slack > 0 ? str_repeat(' ', $slack) : '') . self::EDGE;
    }
}
