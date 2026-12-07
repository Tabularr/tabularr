<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

/**
 * A speed change of Basic Sync: none, a pair of frame rates, or a custom factor.
 *
 * A pair reads from the frame rate the subtitle was timed for to the video's, and every time
 * is multiplied by the first rate over the second. 23.976 is the NTSC film rate 24000/1001.
 */
enum SubtitleSpeed: string
{
    case None = 'none';
    case FilmToPal = '23.976_25';
    case PalToFilm = '25_23.976';
    case FilmToCinema = '23.976_24';
    case CinemaToFilm = '24_23.976';
    case CinemaToPal = '24_25';
    case PalToCinema = '25_24';
    case Custom = 'custom';

    private const float NTSC_FILM = 24000 / 1001;

    /** The option's name, as the speed list shows it. */
    public function label(): string
    {
        return match ($this) {
            self::None => 'No Change',
            self::FilmToPal => '23.976 to 25',
            self::PalToFilm => '25 to 23.976',
            self::FilmToCinema => '23.976 to 24',
            self::CinemaToFilm => '24 to 23.976',
            self::CinemaToPal => '24 to 25',
            self::PalToCinema => '25 to 24',
            self::Custom => 'Custom',
        };
    }

    /** The factor every time is multiplied by. Custom answers `$custom`. */
    public function factor(float $custom): float
    {
        return match ($this) {
            self::None => 1.0,
            self::FilmToPal => self::NTSC_FILM / 25,
            self::PalToFilm => 25 / self::NTSC_FILM,
            self::FilmToCinema => self::NTSC_FILM / 24,
            self::CinemaToFilm => 24 / self::NTSC_FILM,
            self::CinemaToPal => 24 / 25,
            self::PalToCinema => 25 / 24,
            self::Custom => $custom,
        };
    }

    /**
     * The frame rates a fixed pair converts from and to, as its text spells them, such as
     * `['23.976', '25']`, or null for No Change and Custom, which name no pair.
     *
     * @return array{string, string}|null
     */
    public function rates(): ?array
    {
        return match ($this) {
            self::None, self::Custom => null,
            self::FilmToPal => ['23.976', '25'],
            self::PalToFilm => ['25', '23.976'],
            self::FilmToCinema => ['23.976', '24'],
            self::CinemaToFilm => ['24', '23.976'],
            self::CinemaToPal => ['24', '25'],
            self::PalToCinema => ['25', '24'],
        };
    }

    /**
     * The speeds as a select field lists them.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function choices(): array
    {
        return array_map(static fn(self $speed): array => ['value' => $speed->value, 'label' => $speed->label()], self::cases());
    }
}
