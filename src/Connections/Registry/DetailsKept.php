<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * How much of a metadata provider's answer a connection keeps, which its dialog calls
 * {@see SETTING}.
 *
 * Standard keeps the fields every connection keeps, and Detailed also keeps the lists that
 * need tables of their own, such as keywords, companies, ratings by country, and official
 * lists, which the builders show in the provider's Details group. The setting's name and both
 * option names live here alone, so the dialog, the builders' sentences, and the docs read them
 * from one place. A type offers the setting when its descriptor says
 * {@see ConnectionTypeDescriptor::$keepsDetails}.
 */
enum DetailsKept: string
{
    case Standard = 'standard';
    case Detailed = 'detailed';

    /** The setting's name in the connection dialog and in every sentence that sends a person to it. */
    public const string SETTING = 'Details to Keep';

    public function label(): string
    {
        return match ($this) {
            self::Standard => 'Standard',
            self::Detailed => 'Detailed',
        };
    }

    /** Whether the connection keeps the rows of the provider's Details group. */
    public function keepsDetails(): bool
    {
        return $this === self::Detailed;
    }

    /**
     * The stored choice, or Standard, which a connection holds when config.json names none or
     * names one this version does not know.
     */
    public static function fromStored(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom(strtolower(trim($value))) ?? self::Standard) : self::Standard;
    }

    /**
     * The sentence that says which setting brings a provider's Details group, such as "Set
     * Details to Keep to Detailed in the settings of a TMDB connection to use this source."
     */
    public static function bringsDetailsSentence(string $providerLabel): string
    {
        return 'Set ' . self::SETTING . ' to ' . self::Detailed->label() . ' in the settings of '
            . self::article($providerLabel) . ' ' . $providerLabel . ' connection to use this source.';
    }

    /**
     * The clause a builder's warning ends with while a provider's Details group stays empty, such
     * as "Details to Keep is set to Detailed in the settings of a TMDB connection".
     */
    public static function detailsUntilClause(string $providerLabel): string
    {
        return self::SETTING . ' is set to ' . self::Detailed->label() . ' in the settings of '
            . self::article($providerLabel) . ' ' . $providerLabel . ' connection';
    }

    /** Why nothing of a provider's Details group can be read, as a sentence without its full stop. */
    public static function missingSentence(string $providerLabel): string
    {
        return 'No ' . $providerLabel . ' connection keeps ' . self::Detailed->label() . ' details';
    }

    private static function article(string $name): string
    {
        return preg_match('/\A[aeiou]/i', $name) === 1 ? 'an' : 'a';
    }
}
