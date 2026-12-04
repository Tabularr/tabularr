<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Utils\Cast;
use App\Core\Utils\StoredColor;
use App\Core\Utils\VisibleText;

/**
 * How a style shows a number: as the value, a bar, stars, or a meter, in one color or on a
 * color scale, over a range.
 *
 * It is the `display` entry of a style's decoration, and a style that shows the plain value
 * stores none. From and To hold what the person typed, so a range keeps its units. Either may
 * be the larger, and a blank one is the column's known end.
 */
final readonly class StyleDisplay
{
    public const string KEY = 'display';

    public const int MAX_SCALE_COLORS = 3;

    /**
     * @param BarForm $form Where a bar sits on its number, and Before Number for any other shape.
     * @param list<string> $scaleColors Two or three stored colors from From to To, or none for one color.
     * @param bool $onPill Whether a scale on the plain value fills a soft pill, or colors the text.
     */
    private function __construct(
        public StyleShape $shape,
        public BarForm $form,
        public bool $showNumber,
        public string $from,
        public string $to,
        public string $color,
        public array $scaleColors,
        public bool $onPill,
    ) {}

    /** The display a stored decoration holds. A missing or unknown entry is the plain value. */
    public static function fromDecoration(mixed $decoration): self
    {
        $data = is_array($decoration) ? ($decoration[self::KEY] ?? null) : null;
        $data = is_array($data) ? $data : [];
        $shape = StyleShape::tryFrom(Cast::toString($data['as'] ?? '')) ?? StyleShape::Value;
        $colors = self::colors($data['scale'] ?? null);
        $number = $data['number'] ?? null;

        return new self(
            shape      : $shape,
            form       : $shape === StyleShape::Bar ? BarForm::tryFrom(Cast::toString($data['form'] ?? '')) ?? BarForm::Beside : BarForm::Beside,
            showNumber : $shape === StyleShape::Value || (is_bool($number) ? $number : $shape->showsNumber()),
            from       : self::end($data['from'] ?? ''),
            to         : self::end($data['to'] ?? ''),
            color      : $colors === [] && $shape !== StyleShape::Value ? self::color($data['color'] ?? '') : '',
            scaleColors: $colors,
            onPill     : $shape === StyleShape::Value && ($data['on'] ?? null) === 'pill',
        );
    }

    /**
     * What a decoration's display holds that cannot be drawn, and what {@see fromDecoration()}
     * reads in its place.
     *
     * @param array<array-key, mixed> $decoration
     * @return list<array{problem: string, outcome: string}>
     */
    public static function problems(array $decoration): array
    {
        $data = $decoration[self::KEY] ?? null;
        if ($data === null) {
            return [];
        }
        if (!is_array($data)) {
            return [['problem' => 'Its Show As is not one.', 'outcome' => 'It shows the plain value.']];
        }
        $out = [];
        $as = Cast::toString($data['as'] ?? '');
        if (StyleShape::tryFrom($as) === null) {
            $out[] = ['problem' => PresetNote::quote($as) . ' is not a shape.', 'outcome' => 'It shows the value in place of the shape.'];
        }
        $forms = array_map(static fn(BarForm $form): string => $form->value, BarForm::cases());
        foreach (['form' => $forms, 'on' => ['text', 'pill']] as $key => $known) {
            $given = Cast::toString($data[$key] ?? $known[0]);
            if (!in_array($given, $known, true)) {
                $out[] = ['problem' => PresetNote::quote($given) . ' is not a way to show a number.', 'outcome' => 'It became ' . PresetNote::quote($known[0]) . '.'];
            }
        }
        foreach (['from' => 'From', 'to' => 'To'] as $key => $name) {
            if (mb_strlen(VisibleText::clean(Cast::toString($data[$key] ?? ''))) > PresetLimits::RANGE_LENGTH) {
                $out[] = ['problem' => $name . ' is longer than ' . PresetLimits::RANGE_LENGTH . ' characters.', 'outcome' => $name . ' is blank.'];
            }
        }

        return [...$out, ...self::colorProblems($data)];
    }

    /**
     * @param array<array-key, mixed> $data
     * @return list<array{problem: string, outcome: string}>
     */
    private static function colorProblems(array $data): array
    {
        $out = [];
        $color = Cast::toString($data['color'] ?? '');
        if (trim($color) !== '' && self::color($color) === '') {
            $out[] = ['problem' => PresetNote::quote($color) . ' is not a color.', 'outcome' => 'Its shape takes the default color.'];
        }
        $scale = $data['scale'] ?? [];
        if ($scale === []) {
            return $out;
        }
        $given = is_array($scale) ? array_map(static fn(mixed $entry): string => Cast::toString($entry), array_values($scale)) : [];
        if (count($given) < 2 || count($given) > self::MAX_SCALE_COLORS) {
            $out[] = [
                'problem' => 'A scale takes two or three colors.',
                'outcome' => count($given) < 2 ? 'The scale was removed.' : 'The scale keeps the first three.',
            ];
        }
        foreach (array_slice($given, 0, self::MAX_SCALE_COLORS + 1) as $entry) {
            if (self::color($entry) === '') {
                $out[] = [
                    'problem' => PresetNote::quote($entry) . ' is not a color.',
                    'outcome' => self::colors($scale) === [] ? 'The scale was removed.' : 'The scale goes on without it.',
                ];
            }
        }

        return $out;
    }

    /** Whether the style shows the value as it is. */
    public function isPlain(): bool
    {
        return $this->shape === StyleShape::Value && $this->scaleColors === [];
    }

    /**
     * The decoration entry to store: one `display` key, or none for the plain value.
     *
     * @return array{display?: array<string, mixed>}
     */
    public function decorationEntry(): array
    {
        if ($this->isPlain()) {
            return [];
        }
        $entry = ['as' => $this->shape->value];
        if ($this->shape === StyleShape::Bar) {
            $entry['form'] = $this->form->value;
        }
        if ($this->shape !== StyleShape::Value) {
            $entry['number'] = $this->showNumber;
        }
        $entry['from'] = $this->from;
        $entry['to'] = $this->to;
        if ($this->scaleColors === []) {
            $entry['color'] = $this->color;
        } else {
            $entry['scale'] = $this->scaleColors;
        }
        if ($this->shape === StyleShape::Value) {
            $entry['on'] = $this->onPill ? 'pill' : 'text';
        }

        return [self::KEY => $entry];
    }

    /**
     * Two or three usable colors, or none. A scale with one usable color has nothing to run
     * between.
     *
     * @return list<string>
     */
    private static function colors(mixed $raw): array
    {
        $colors = array_values(array_filter(
            array_map(self::color(...), is_array($raw) ? $raw : []),
            static fn(string $color): bool => $color !== '',
        ));

        return count($colors) < 2 ? [] : array_slice($colors, 0, self::MAX_SCALE_COLORS);
    }

    /** A stored color as it is, or '' for text that is none. */
    private static function color(mixed $raw): string
    {
        return StoredColor::usable(Cast::toString($raw));
    }

    /** An end of the range as typed, or '' for one too long to be a number with a unit. */
    private static function end(mixed $raw): string
    {
        $end = VisibleText::clean(Cast::toString($raw));

        return mb_strlen($end) > PresetLimits::RANGE_LENGTH ? '' : $end;
    }
}
