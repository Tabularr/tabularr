<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Language;

/**
 * A script the detector counts letters in, and what that script alone says about the language.
 *
 * A script written by one language in practice names that language. A script shared by several
 * languages names none, and `LanguageVocabulary` decides between them by their common words.
 */
enum WritingSystem: string
{
    case Latin = 'Latin';
    case Cyrillic = 'Cyrillic';
    case Arabic = 'Arabic';
    case Devanagari = 'Devanagari';
    case Greek = 'Greek';
    case Hebrew = 'Hebrew';
    case Thai = 'Thai';
    case Hangul = 'Hangul';
    case Han = 'Han';
    case Kana = 'Kana';
    case Tamil = 'Tamil';
    case Telugu = 'Telugu';
    case Kannada = 'Kannada';
    case Malayalam = 'Malayalam';
    case Bengali = 'Bengali';
    case Gujarati = 'Gujarati';
    case Gurmukhi = 'Gurmukhi';
    case Sinhala = 'Sinhala';
    case Khmer = 'Khmer';
    case Lao = 'Lao';
    case Myanmar = 'Myanmar';
    case Georgian = 'Georgian';
    case Armenian = 'Armenian';
    case Ethiopic = 'Ethiopic';

    /** The PCRE Unicode property that matches one letter of this script. */
    public function characterClass(): string
    {
        return match ($this) {
            self::Kana => '\p{Hiragana}\p{Katakana}',
            default => '\p{' . $this->value . '}',
        };
    }

    /**
     * The ISO2 code of the one language that writes this script, or null when several do.
     *
     * Han reads as Chinese here. The detector reassigns Han letters to Japanese when kana
     * sit beside them, because Japanese writes both.
     */
    public function language(): ?string
    {
        return match ($this) {
            self::Latin, self::Cyrillic, self::Arabic, self::Devanagari => null,
            self::Greek => 'EL',
            self::Hebrew => 'HE',
            self::Thai => 'TH',
            self::Hangul => 'KO',
            self::Han => 'ZH',
            self::Kana => 'JA',
            self::Tamil => 'TA',
            self::Telugu => 'TE',
            self::Kannada => 'KN',
            self::Malayalam => 'ML',
            self::Bengali => 'BN',
            self::Gujarati => 'GU',
            self::Gurmukhi => 'PA',
            self::Sinhala => 'SI',
            self::Khmer => 'KM',
            self::Lao => 'LO',
            self::Myanmar => 'MY',
            self::Georgian => 'KA',
            self::Armenian => 'HY',
            self::Ethiopic => 'AM',
        };
    }

    /**
     * How many alphabet letters one letter of this script is worth.
     *
     * A Han, kana or Hangul character carries about a syllable, so a line of them is compared
     * with a line of Latin letters at three letters each.
     */
    public function letterWeight(): int
    {
        return match ($this) {
            self::Han, self::Kana, self::Hangul => 3,
            default => 1,
        };
    }
}
