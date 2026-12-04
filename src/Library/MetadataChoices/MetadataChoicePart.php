<?php

declare(strict_types=1);

namespace App\Library\MetadataChoices;

/** The parts a title's metadata choices have, in the order they are shown. */
enum MetadataChoicePart: string
{
    case FirstSource = 'first_source';
    case EpisodeOrder = 'episode_order';
    case Language = 'language';
    case CertificationCountry = 'certification_country';
    case OriginalTitle = 'original_title';

    public function label(): string
    {
        return match ($this) {
            self::FirstSource          => 'First Source',
            self::EpisodeOrder         => 'Episode Order',
            self::Language             => 'Language',
            self::CertificationCountry => 'Certification Country',
            self::OriginalTitle        => 'Original Title',
        };
    }

    /** The name of the part's field in a dialog. */
    public function fieldLabel(): string
    {
        return $this === self::OriginalTitle ? 'Use Original Title' : $this->label();
    }

    /**
     * The part a choice names, by its stored value.
     *
     * @return array<string, string>
     */
    public static function labels(): array
    {
        $labels = [];
        foreach (self::cases() as $part) {
            $labels[$part->value] = $part->label();
        }

        return $labels;
    }

    /**
     * The parts a title chose, in order.
     *
     * @return list<string>
     */
    public static function of(MetadataChoices $choices, bool $episodeOrder): array
    {
        return array_values(array_map(
            static fn(self $part): string => $part->value,
            array_filter(self::cases(), static fn(self $part): bool => match ($part) {
                self::FirstSource          => $choices->firstSource !== null,
                self::EpisodeOrder         => $episodeOrder,
                self::Language             => $choices->providerLanguage !== null,
                self::CertificationCountry => $choices->certificationCountry !== null,
                self::OriginalTitle        => $choices->useOriginalTitle !== null,
            }),
        ));
    }
}
