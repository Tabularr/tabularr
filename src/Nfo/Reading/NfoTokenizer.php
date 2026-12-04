<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/**
 * Splits an NFO file's text into tags and text, front to back, without ever going back.
 *
 * It knows tags, comments, processing instructions, and CDATA sections. A document type
 * declaration ends the reading, so no entity is ever declared and nothing outside the file is
 * ever named. Comments and processing instructions are passed over.
 */
final class NfoTokenizer
{
    private const string NAME = '[A-Za-z_:\x80-\xFF][A-Za-z0-9_:.\-\x80-\xFF]*+';

    private const string ATTRIBUTE = '~\G\s++(' . self::NAME . ')\s*+=\s*+(?:"([^"<]*+)"|\'([^\'<]*+)\')~';

    /** Why the text ended early, or null while it reads well. */
    public private(set) ?NfoProblem $problem = null;

    private int $position = 0;

    private readonly int $length;

    public function __construct(private readonly string $text)
    {
        $this->length = strlen($text);
    }

    /** The next tag or text, or null at the end or at a problem. */
    public function next(): ?NfoToken
    {
        while ($this->problem === null && $this->position < $this->length) {
            if ($this->text[$this->position] !== '<') {
                return $this->readText();
            }
            if ($this->startsWith('<!--')) {
                $this->skipPast('-->', strlen('<!--'));
            } elseif ($this->startsWith('<?')) {
                $this->skipPast('?>', strlen('<?'));
            } elseif ($this->startsWith('<![CDATA[')) {
                return $this->readCdata();
            } elseif ($this->startsWith('<!')) {
                $this->problem = NfoProblem::Doctype;
            } elseif ($this->startsWith('</')) {
                return $this->readClose();
            } else {
                return $this->readOpen();
            }
        }

        return null;
    }

    /** The line the reading stands on, counted from 1. */
    public function line(): int
    {
        return substr_count($this->text, "\n", 0, min($this->position, $this->length)) + 1;
    }

    /**
     * The text with the five named entities and the character references resolved. An ampersand
     * that starts neither stays as it is, as Kodi reads it. Null when a reference names a
     * character XML forbids.
     */
    public static function decode(string $raw): ?string
    {
        if (!str_contains($raw, '&')) {
            return $raw;
        }

        $bad = false;
        $decoded = preg_replace_callback(
            '/&(?:(amp|lt|gt|quot|apos)|#(\d{1,7}+)|#x([0-9A-Fa-f]{1,6}+));/',
            static function (array $match) use (&$bad): string {
                $character = self::character($match[1], $match[2] ?? '', $match[3] ?? '');
                $bad = $bad || $character === null;

                return $character ?? '';
            },
            $raw,
        );

        return $bad ? null : $decoded;
    }

    private function readText(): NfoToken
    {
        $length = strcspn($this->text, '<', $this->position);
        $text = substr($this->text, $this->position, $length);
        $this->position += $length;

        return NfoToken::text($text);
    }

    private function readCdata(): ?NfoToken
    {
        $open = strlen('<![CDATA[');
        $start = $this->position + $open;
        if (!$this->skipPast(']]>', $open)) {
            return null;
        }

        return NfoToken::text(substr($this->text, $start, $this->position - strlen(']]>') - $start), literal: true);
    }

    private function readClose(): ?NfoToken
    {
        if (preg_match('~\G</(' . self::NAME . ')\s*+>~', $this->text, $match, 0, $this->position) !== 1) {
            return $this->fail($this->brokenTag());
        }
        $this->position += strlen($match[0]);

        return NfoToken::close($match[1]);
    }

    private function readOpen(): ?NfoToken
    {
        if (preg_match('~\G<(' . self::NAME . ')~', $this->text, $match, 0, $this->position) !== 1) {
            return $this->fail($this->brokenTag());
        }
        $position = $this->position + strlen($match[0]);

        $attributes = [];
        while (preg_match(self::ATTRIBUTE, $this->text, $found, PREG_UNMATCHED_AS_NULL, $position) === 1) {
            $name = (string) $found[1];
            $value = self::decode($found[2] ?? $found[3] ?? '');
            if (count($attributes) === NfoLimits::ATTRIBUTES) {
                return $this->fail(NfoProblem::TooManyAttributes);
            }
            if (array_key_exists($name, $attributes)) {
                return $this->fail(NfoProblem::Markup);
            }
            if ($value === null) {
                return $this->fail(NfoProblem::Entity);
            }
            $attributes[$name] = $value;
            $position += strlen((string) $found[0]);
        }

        if (preg_match('~\G\s*+(/?)>~', $this->text, $end, 0, $position) !== 1) {
            return $this->fail($this->brokenTag());
        }
        $this->position = $position + strlen($end[0]);

        return NfoToken::open($match[1], $attributes, $end[1] === '/');
    }

    /** A tag the file's end cuts off is unfinished, and any other broken tag is no XML. */
    private function brokenTag(): NfoProblem
    {
        return strpos($this->text, '>', $this->position) === false ? NfoProblem::Unfinished : NfoProblem::Markup;
    }

    private function fail(NfoProblem $problem): null
    {
        $this->problem = $problem;

        return null;
    }

    private function startsWith(string $marker): bool
    {
        return substr_compare($this->text, $marker, $this->position, strlen($marker)) === 0;
    }

    /** Moves past the marker, searched from the offset on, and says whether it is there. */
    private function skipPast(string $marker, int $offset): bool
    {
        $found = strpos($this->text, $marker, $this->position + $offset);
        if ($found === false) {
            $this->problem = NfoProblem::Unfinished;

            return false;
        }
        $this->position = $found + strlen($marker);

        return true;
    }

    /** The character an entity or a reference stands for, or null when XML forbids it. */
    private static function character(string $name, string $decimal, string $hexadecimal): ?string
    {
        if ($name !== '') {
            return match ($name) {
                'amp' => '&',
                'lt' => '<',
                'gt' => '>',
                'quot' => '"',
                default => "'",
            };
        }

        $code = $decimal !== '' ? (int) $decimal : (int) hexdec($hexadecimal);
        $character = self::isCharacter($code) ? mb_chr($code, 'UTF-8') : false;

        return $character === false ? null : $character;
    }

    /** Whether XML 1.0 allows the code point in a text. */
    private static function isCharacter(int $code): bool
    {
        return in_array($code, [0x9, 0xA, 0xD], true)
            || ($code >= 0x20 && $code <= 0xD7FF)
            || ($code >= 0xE000 && $code <= 0xFFFD)
            || ($code >= 0x10000 && $code <= 0x10FFFF);
    }
}
