<?php

declare(strict_types=1);

namespace Tests\Support\Prose;

/**
 * One text a person reads that can show markup, read flat out of a view, a script, or a help
 * page, with what stands for its markup.
 *
 * A name the text marks is held between {@see self::MARK_OPEN} and {@see self::MARK_CLOSE}, and
 * markup that holds no text of the sentence, such as a link, a button, an icon, or a value a view
 * echoes, is one {@see self::OBJECT}, so no name of the list can match across it.
 */
final readonly class MarkupText
{
    /** Opens a name the text marks. */
    public const string MARK_OPEN = "\u{E000}";

    /** Closes a name the text marks. */
    public const string MARK_CLOSE = "\u{E001}";

    /** Stands for markup or a value that holds no text of the sentence. */
    public const string OBJECT = "\u{FFFC}";

    /**
     * Stands where an inline element opens or closes, such as a label's span beside its value's,
     * where a capitalized word may open a value rather than go on with a sentence.
     */
    public const string EDGE = "\u{2063}";

    /**
     * @param string                    $file   The file's path inside the repository.
     * @param string                    $kind   The kind of text, as `MarkupTexts::KINDS` names it.
     * @param string                    $text   The text, with its marks and placeholders.
     * @param list<array{0: int, 1: int}> $anchors Each text offset at which a piece of the source starts, with that piece's line.
     * @param bool                      $step   Whether the text is a step of a step list, an `<ol>` whose class names its steps, such as `modal-steps`.
     * @param list<int>                 $breaks Each text offset at which a view's PHP code that echoes nothing sits, such as an `if` or an `else`.
     */
    public function __construct(
        public string $file,
        public string $kind,
        public string $text,
        public array $anchors,
        public bool $step = false,
        public array $breaks = [],
    ) {}

    /**
     * How many words the text holds as a person reads it, its marked names included. A view's
     * text that PHP code splits, such as the two branches of an `if`, counts its longest piece,
     * because a page may show each piece without the others.
     */
    public function wordCount(): int
    {
        $most = 0;
        $start = 0;
        foreach ([...$this->breaks, strlen($this->text)] as $end) {
            $piece = new self($this->file, $this->kind, substr($this->text, $start, $end - $start), []);
            $most = max($most, (int) preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'’\-]*/u', $piece->plain()));
            $start = $end;
        }

        return $most;
    }

    /** The source line the text's byte offset `$offset` comes from. */
    public function lineAt(int $offset): int
    {
        $line = $this->anchors[0][1] ?? 1;
        $start = 0;
        foreach ($this->anchors as [$at, $anchorLine]) {
            if ($at > $offset) {
                break;
            }
            $start = $at;
            $line = $anchorLine;
        }

        return $line + substr_count($this->text, "\n", $start, max(0, $offset - $start));
    }

    /** The text as a person reads it, with the marks' own names and no placeholders, on one line. */
    public function plain(): string
    {
        $text = str_replace([self::MARK_OPEN, self::MARK_CLOSE, self::OBJECT, self::EDGE, "\u{00A0}"], ['', '', '', '', ' '], $this->text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
