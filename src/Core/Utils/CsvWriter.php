<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Writes RFC 4180 rows to an open stream, for a file a person opens in a spreadsheet.
 *
 * A row ends in CRLF, and a field holding a comma, a semicolon, a quote, a tab, a CR, or a LF
 * is quoted with its quotes doubled. The first row follows a UTF-8 byte order mark, so Excel
 * reads accents. A text cell that starts with `=`, `+`, `-`, `@`, their full-width forms, a
 * tab, a CR, or a LF gains a leading apostrophe, so a spreadsheet shows it rather than running
 * it as a formula. The same apostrophe goes between a separator inside a cell and a formula
 * after it, because a spreadsheet in a locale that separates fields with semicolons splits the
 * cell there whatever its quotes. A byte of a file name that is not UTF-8 is written as U+FFFD. An int or a float is written as it is. The caller opens and
 * closes the stream, which may be a gzip stream.
 */
final class CsvWriter
{
    /** The UTF-8 byte order mark the first row follows. */
    public const string BYTE_ORDER_MARK = "\xEF\xBB\xBF";

    /** A formula's first character, in ASCII or as the full-width `＋`, `－`, `＝`, or `＠`. */
    private const string FORMULA_LEADER = '(?:[=+\-@]|\xEF\xBC[\x8B\x8D\x9D\xA0])';

    /** A cell a spreadsheet would run, or one that opens with a character it drops first. */
    private const string FORMULA_CELL = '/^(?:[\t\r\n]| *' . self::FORMULA_LEADER . ')/';

    /** The place after a separator another locale splits on, where a formula would start the next cell. */
    private const string FORMULA_AFTER_SEPARATOR = '/(?<=[;\t\r\n])(?=[ "]*' . self::FORMULA_LEADER . ')/';

    /** The characters that put a field in quotes. */
    private const string QUOTED = ",;\"\t\r\n";

    /** Rows gather in memory up to this size before one write, which keeps a row a string append. */
    private const int BUFFER_BYTES = 262144;

    private string $buffer = self::BYTE_ORDER_MARK;
    private int $bytesWritten = 0;
    private int $rows = 0;
    private bool $failed = false;

    /** @param resource $stream A stream open for writing. */
    public function __construct(private readonly mixed $stream) {}

    /**
     * Adds one row. A failed write is remembered and reported by {@see finish()}.
     *
     * @param list<string|int|float|null> $cells
     */
    public function writeRow(array $cells): void
    {
        $this->buffer .= self::line($cells);
        $this->rows++;
        if (strlen($this->buffer) >= self::BUFFER_BYTES) {
            $this->flush();
        }
    }

    /**
     * Writes what is still buffered and reports the bytes written, before any compression.
     *
     * @return Result<int>
     */
    public function finish(): Result
    {
        $this->flush();
        if ($this->failed) {
            return Result::fileSystemFailure('The CSV file could not be written. The disk may be full.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($this->bytesWritten, 'Wrote ' . $this->rows . ' CSV rows.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** The rows written so far, header included. */
    public function rows(): int
    {
        return $this->rows;
    }

    /**
     * One row as RFC 4180 text with its CRLF.
     *
     * @param list<string|int|float|null> $cells
     */
    public static function line(array $cells): string
    {
        return implode(',', array_map(self::cell(...), $cells)) . "\r\n";
    }

    /** One field, guarded and quoted as it needs. Null is an empty field. */
    public static function cell(string|int|float|null $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            return (string) $value;
        }
        $value = VisibleText::validUtf8($value);
        if (preg_match(self::FORMULA_CELL, $value) === 1) {
            $value = "'" . $value;
        }
        if (strpbrk($value, self::QUOTED) === false) {
            return $value;
        }
        $value = preg_replace(self::FORMULA_AFTER_SEPARATOR, "'", $value) ?? $value;

        return '"' . str_replace('"', '""', $value) . '"';
    }

    private function flush(): void
    {
        if ($this->buffer === '' || $this->failed) {
            $this->buffer = '';
            return;
        }
        $length = strlen($this->buffer);
        $written = @fwrite($this->stream, $this->buffer);
        $this->buffer = '';
        if ($written !== $length) {
            $this->failed = true;
            return;
        }
        $this->bytesWritten += $length;
    }
}
