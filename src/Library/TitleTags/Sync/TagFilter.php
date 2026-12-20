<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\UnicodeLower;

/** A validated name or title-count filter for one remote tag. */
final readonly class TagFilter
{
    private function __construct(
        public string $field,
        public string $operator,
        public string|int $value,
        private ?string $pattern,
    ) {}

    /**
     * Parses one stored filter row and names it in validation errors.
     *
     * @return Result<self>
     */
    public static function fromArray(mixed $row, string $name = 'Filter'): Result
    {
        if (!is_array($row)) {
            return Result::invalidArgumentFailure(LogText::name($name) . " must have a field, operator, and value.");
        }

        $field = $row['field'] ?? null;
        $operator = $row['operator'] ?? null;
        $value = $row['value'] ?? null;
        if (!is_string($field) || !is_string($operator)) {
            return Result::invalidArgumentFailure(LogText::name($name) . " must have a field and operator.");
        }

        if ($field === 'name') {
            if (!in_array($operator, ['is', 'contains', 'starts_with', 'ends_with', 'matches'], true)) {
                return Result::invalidArgumentFailure(LogText::name($name) . NameMark::fromStars(" has an unsupported *Name* operator."));
            }
            if (!is_string($value) || trim($value) === '') {
                return Result::invalidArgumentFailure(LogText::name($name) . NameMark::fromStars(" needs a *Name* value."));
            }
            $value = trim($value);
            if ($operator !== 'matches') {
                return Result::successWithObject(new self($field, $operator, $value, null));
            }

            if (mb_strlen($value) > SettingsRegistry::TITLE_TAG_FILTER_PATTERN_MAX_LENGTH) {
                return Result::invalidArgumentFailure(LogText::name($name) . " regular expression is too long.");
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                return Result::invalidArgumentFailure(LogText::name($name) . " regular expression contains a control character.");
            }
            $pattern = self::compilePattern($value);
            if (@preg_match($pattern, '') === false) {
                return Result::invalidArgumentFailure(LogText::name($name) . " has an invalid regular expression.");
            }
            foreach (['a', 'x', '0'] as $character) {
                $probe = str_repeat($character, 80) . '!';
                if (@preg_match($pattern, $probe) === false) {
                    return Result::invalidArgumentFailure(LogText::name($name) . " regular expression exceeds the match limit.");
                }
            }

            return Result::successWithObject(new self($field, $operator, $value, $pattern));
        }

        if ($field !== 'titles' || !in_array($operator, ['less_than', 'more_than'], true)) {
            return Result::invalidArgumentFailure(LogText::name($name) . " has an unsupported field or operator.");
        }
        if (!is_int($value) && (!is_string($value) || $value === '' || !ctype_digit($value))) {
            return Result::invalidArgumentFailure(LogText::name($name) . NameMark::fromStars(" needs a nonnegative *Titles* count."));
        }
        $count = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($count === false) {
            return Result::invalidArgumentFailure(LogText::name($name) . NameMark::fromStars(" needs a nonnegative *Titles* count."));
        }

        return Result::successWithObject(new self($field, $operator, $count, null));
    }

    /** @return array{field: string, operator: string, value: string|int} */
    public function toArray(): array
    {
        return ['field' => $this->field, 'operator' => $this->operator, 'value' => $this->value];
    }

    /**
     * Checks one remote tag without allowing a failed regex to look like no match.
     *
     * @return Result<bool>
     */
    public function matches(string $name, int $titles): Result
    {
        if ($titles < 0) {
            return Result::invalidArgumentFailure('Titles count must be nonnegative.');
        }
        if (is_int($this->value)) {
            return Result::successWithBool($this->operator === 'less_than'
                ? $titles < $this->value
                : $titles > $this->value);
        }
        if ($this->pattern !== null) {
            $matched = @preg_match($this->pattern, $name);
            if ($matched === false) {
                return Result::invalidArgumentFailure('Name filter regular expression exceeds its match limit.', LogLevel::Error);
            }
            return Result::successWithBool($matched === 1);
        }

        $subject = UnicodeLower::lower($name);
        $expected = UnicodeLower::lower($this->value);
        return Result::successWithBool(match ($this->operator) {
            'is' => $subject === $expected,
            'contains' => str_contains($subject, $expected),
            'starts_with' => str_starts_with($subject, $expected),
            'ends_with' => str_ends_with($subject, $expected),
            default => false,
        });
    }

    /** Bounds PCRE work without changing the caller's global regex configuration. */
    private static function compilePattern(string $body): string
    {
        $delimiter = !str_contains($body, '~') ? '~' : (!str_contains($body, '#') ? '#' : "\x01");
        return $delimiter . '(*LIMIT_MATCH=' . SettingsRegistry::TITLE_TAG_FILTER_MATCH_LIMIT . ')'
            . '(*LIMIT_DEPTH=' . SettingsRegistry::TITLE_TAG_FILTER_DEPTH_LIMIT . ')'
            . $body . $delimiter . 'iu';
    }
}
