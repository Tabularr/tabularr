<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

/**
 * The italics and top placement each style of an ASS or SSA header gives its events.
 *
 * A style's bold is its font weight rather than emphasis, so it is not read. A style
 * unknown to the header reads as upright and at the bottom, which is what a player shows.
 * SSA's `[V4 Styles]` numbers alignment 1 to 11, where 5, 6 and 7 are the top row, and
 * ASS's `[V4+ Styles]` uses the numpad, where 7, 8 and 9 are.
 */
final readonly class AssStyleSheet
{
    private const array PLAIN = ['italic' => false, 'top' => false];

    /** @param array<string, array{italic: bool, top: bool}> $styles keyed by lowercase name */
    private function __construct(private array $styles) {}

    public static function fromHeader(string $header): self
    {
        $styles = [];
        $section = '';
        $fields = [];
        foreach (explode("\n", $header) as $line) {
            $line = trim($line);
            if (preg_match('/^\[(.+)]$/', $line, $m)) {
                $section = strtolower($m[1]);
                $fields = [];
                continue;
            }
            if ($section !== 'v4+ styles' && $section !== 'v4 styles') {
                continue;
            }
            if (str_starts_with($line, 'Format:')) {
                $fields = array_map(static fn(string $f): string => strtolower(trim($f)), explode(',', substr($line, 7)));
                continue;
            }
            if (!str_starts_with($line, 'Style:') || $fields === []) {
                continue;
            }
            $values = array_map('trim', explode(',', substr($line, 6), count($fields)));
            if (count($values) !== count($fields)) {
                continue;
            }
            $style = array_combine($fields, $values);
            $alignment = (int) ($style['alignment'] ?? 2);
            $styles[strtolower($style['name'] ?? '')] = [
                'italic' => (int) ($style['italic'] ?? 0) !== 0,
                'top' => $section === 'v4 styles' ? self::isTopLegacy($alignment) : self::isTopNumpad($alignment),
            ];
        }

        return new self($styles);
    }

    /** @return array{italic: bool, top: bool} */
    public function get(string $name): array
    {
        return $this->styles[strtolower(ltrim(trim($name), '*'))] ?? self::PLAIN;
    }

    /** Alignment as `\an` and `[V4+ Styles]` number it, laid out like a numeric keypad. */
    public static function isTopNumpad(int $alignment): bool
    {
        return $alignment >= 7 && $alignment <= 9;
    }

    /** Alignment as `\a` and `[V4 Styles]` number it, where 5 to 7 are the top row. */
    public static function isTopLegacy(int $alignment): bool
    {
        return $alignment >= 5 && $alignment <= 7;
    }
}
