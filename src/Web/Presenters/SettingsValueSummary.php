<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\SettingsRegistry;

/**
 * One setting's stored value as the global settings search shows it.
 *
 * It answers "what is this set to?" in a few characters at the right-hand end of a result
 * row, so it names the state rather than reproducing the value. A switch reads On or Off, a
 * number keeps the unit its field draws, a value Tabularr sizes for the machine reads
 * Automatic, a choice reads as the label its page shows for it, a list of choices as the
 * labels of its values, and anything longer than the column is clipped with an ellipsis.
 *
 * It is display text and never a value anything reads back, so nothing here has to round
 * trip. The page itself remains the place a value is edited.
 */
final class SettingsValueSummary
{
    /** How much of a free-text value fits beside a label before the column has to clip. */
    private const int MAX_LENGTH = 32;

    /** What an empty value reads as, which is a real state rather than a missing one. */
    private const string EMPTY = 'None';

    /**
     * @param array<array-key, string> $labels The label the page shows for each value, from
     *     {@see \App\Web\Services\SettingsValueLabels} and the search index.
     */
    public static function of(string $key, string $value, string $unit = '', array $labels = []): string
    {
        $trimmed = trim($value);
        // A switch drawn as two named choices, such as Read Only and Read and Write, stores a
        // boolean, which its choices name as 1 and 0.
        if ($labels !== [] && SettingsRegistry::typeFor($key) === 'bool') {
            $trimmed = in_array(strtolower($trimmed), ['1', 'true', 'yes', 'on'], true) ? '1' : '0';
        }
        if (isset($labels[$trimmed])) {
            return self::clip($labels[$trimmed]);
        }
        if (SettingsRegistry::isAutoValue($key, $value)) {
            return 'Automatic';
        }

        $value = $trimmed;
        $type = SettingsRegistry::typeFor($key);
        // A switch turned off is stored and read back as an empty string, so empty reads Off.
        if ($value === '') {
            return $type === 'bool' ? 'Off' : self::EMPTY;
        }

        if ($type === 'string' && $labels !== [] && str_contains($value, ',')) {
            $parts = array_values(array_filter(array_map('trim', explode(',', $value)), static fn(string $part): bool => $part !== ''));

            return self::clip(implode(', ', array_map(static fn(string $part): string => $labels[$part] ?? $part, $parts)));
        }

        return match ($type) {
            'bool' => in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true) ? 'On' : 'Off',
            'int' => $unit !== '' ? $value . ' ' . $unit : $value,
            default => self::clip($value),
        };
    }

    /** A single line of at most {@see self::MAX_LENGTH} characters, ellipsis included. */
    public static function clip(string $value): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $value));
        if (mb_strlen($line) <= self::MAX_LENGTH) {
            return $line;
        }

        return rtrim(mb_substr($line, 0, self::MAX_LENGTH - 1)) . '…';
    }
}
