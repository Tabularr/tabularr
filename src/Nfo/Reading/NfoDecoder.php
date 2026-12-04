<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/**
 * Turns an NFO file's bytes into UTF-8. A byte order mark decides the encoding, else the XML
 * declaration does, else the text is UTF-8, as XML says.
 */
final class NfoDecoder
{
    /** The encodings a declaration may name, as mbstring spells them. */
    private const array ENCODINGS = [
        'utf-8' => 'UTF-8',
        'utf8' => 'UTF-8',
        // A .NET tool that writes a string to a UTF-8 file declares the string's own encoding.
        'utf-16' => 'UTF-8',
        'us-ascii' => 'ASCII',
        'ascii' => 'ASCII',
        // Windows tools that declare ISO-8859-1 write Windows-1252, which holds all of its text.
        'iso-8859-1' => 'Windows-1252',
        'latin1' => 'Windows-1252',
        'windows-1252' => 'Windows-1252',
        'iso-8859-2' => 'ISO-8859-2',
        'iso-8859-9' => 'Windows-1254',
        'windows-1254' => 'Windows-1254',
        'iso-8859-15' => 'ISO-8859-15',
        'windows-1251' => 'Windows-1251',
        'koi8-r' => 'KOI8-R',
        'gb2312' => 'CP936',
        'gbk' => 'CP936',
        'gb18030' => 'GB18030',
        'big5' => 'BIG-5',
        'shift_jis' => 'SJIS',
        'euc-jp' => 'EUC-JP',
        'euc-kr' => 'UHC',
    ];

    /** The encoding of a file that declares none and is not UTF-8. */
    private const string FALLBACK = 'Windows-1252';

    /** How far into the text a declaration is looked for. */
    private const int DECLARATION_BYTES = 256;

    /** The characters XML forbids, as their UTF-8 bytes. */
    private const string FORBIDDEN = '/[\x00-\x08\x0B\x0C\x0E-\x1F]|\xEF\xBF[\xBE\xBF]/';

    /**
     * The text in UTF-8, without its marks and without the characters XML forbids, or why it
     * cannot be read.
     */
    public static function decode(string $bytes): string|NfoProblem
    {
        $declared = self::declared($bytes);
        [$mark, $encoding] = match (true) {
            str_starts_with($bytes, "\xEF\xBB\xBF") => [3, 'UTF-8'],
            str_starts_with($bytes, "\xFF\xFE") => [2, 'UTF-16LE'],
            str_starts_with($bytes, "\xFE\xFF") => [2, 'UTF-16BE'],
            $declared === null => [0, mb_check_encoding($bytes, 'UTF-8') ? 'UTF-8' : self::FALLBACK],
            default => [0, self::ENCODINGS[$declared] ?? null],
        };
        $body = substr($bytes, $mark);
        if ($encoding === null || !mb_check_encoding($body, $encoding)) {
            return NfoProblem::Encoding;
        }

        $text = $encoding === 'UTF-8' ? $body : mb_convert_encoding($body, 'UTF-8', $encoding);
        $text = $text === false ? null : preg_replace(self::FORBIDDEN, '', $text);

        // A tool that adds a mark to a file that has one leaves a second in the text.
        return $text === null ? NfoProblem::Encoding : preg_replace('/^(?:\xEF\xBB\xBF)++/', '', $text) ?? NfoProblem::Encoding;
    }

    /**
     * The encoding of the bytes as mbstring spells it, and the length of the mark before them, or null
     * where it is one {@see decode()} cannot read.
     *
     * @return array{encoding: string, mark: int}|null
     */
    public static function encodingOf(string $bytes): ?array
    {
        $declared = self::declared($bytes);
        [$mark, $encoding] = match (true) {
            str_starts_with($bytes, "\xEF\xBB\xBF") => [3, 'UTF-8'],
            str_starts_with($bytes, "\xFF\xFE") => [2, 'UTF-16LE'],
            str_starts_with($bytes, "\xFE\xFF") => [2, 'UTF-16BE'],
            $declared === null => [0, mb_check_encoding($bytes, 'UTF-8') ? 'UTF-8' : self::FALLBACK],
            default => [0, self::ENCODINGS[$declared] ?? null],
        };

        return $encoding === null ? null : ['encoding' => $encoding, 'mark' => $mark];
    }

    /** The encoding the declaration names, or null without one. */
    private static function declared(string $bytes): ?string
    {
        $declaration = '/^\s*+<\?xml\s[^>]*?encoding\s*+=\s*+["\x27]([A-Za-z0-9._-]{1,40})["\x27]/';

        return preg_match($declaration, substr($bytes, 0, self::DECLARATION_BYTES), $match) === 1 ? strtolower($match[1]) : null;
    }
}
