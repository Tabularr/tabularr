<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Models\ArtworkKind;

/** The artwork choices for one export, independent of the task engine. */
final readonly class ArtworkExportOptions
{
    /**
     * @param array<string, string> $names
     * @param list<ArtworkKind> $kinds
     */
    public function __construct(
        public array $kinds,
        public bool $seasonPosters,
        public string $source,
        public string $location,
        public string $existingFiles,
        public array $names,
        public string $albumCoverName,
        public string $seasonPosterName,
    ) {}

    /**
     * Refuses a name before any source request or filesystem change.
     * @return Result<null>
     */
    public static function validateName(string $label, string $name, bool $season = false): Result
    {
        $literal = $season ? str_replace(['{season:00}', '{season}'], '1', $name) : $name;
        if ($literal === '' || preg_match('/[\x00-\x1F<>:"\/\\\\|?*{}]/u', $literal) !== 0
            || str_ends_with($literal, '.') || str_ends_with($literal, ' ')
            || preg_match('/\.(jpe?g|png|tbn|webp|gif|bmp|avif|tiff?|ico|heic)$/i', $literal) === 1
            || preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/i', $literal) === 1
        ) {
            return Result::invalidArgumentFailure(LogText::name($label) . ' must be a file base name without an image extension or invalid filename characters', LogLevel::Error);
        }
        return Result::success();
    }

    /** Expands the two season tokens and keeps the fixed Plex name for Specials. */
    public function seasonName(int $number): string
    {
        return $number === 0 ? 'season-specials-poster' : str_replace(
            ['{season:00}', '{season}'],
            [sprintf('%02d', $number), (string) $number],
            $this->seasonPosterName,
        );
    }
}
