<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Config\Model\MetadataSource;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Models\ArtworkKind;

/** The artwork choices for one export, independent of the task engine. */
final readonly class ArtworkExportOptions
{
    /** The source choice that asks every source in turn. */
    public const string AUTOMATIC = 'automatic';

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
     * Every source an export may name, in the order Automatic asks them: each media server type, the
     * media managers as one, then each metadata provider type. `types` are the connection types one
     * of which must be connected for the choice to be offered.
     *
     * @return list<array{value: string, label: string, types: list<string>}>
     */
    public static function namedSources(): array
    {
        $sources = [];
        foreach (ConnectionRole::MediaServer->types() as $type) {
            $sources[] = ['value' => $type, 'label' => self::sourceLabel($type), 'types' => [$type]];
        }
        $sources[] = ['value' => MetadataSource::SERVARR, 'label' => 'Media Manager', 'types' => ConnectionRole::MediaManager->types()];
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            $sources[] = ['value' => $type, 'label' => self::sourceLabel($type), 'types' => [$type]];
        }

        return $sources;
    }

    /** Whether a named source is a metadata provider type. */
    public static function isProvider(string $source): bool
    {
        return ConnectionTypes::find($source)?->role === ConnectionRole::MetadataProvider;
    }

    /** A named source's name, as a report's sentence starts with it. */
    public static function sourceLabel(string $source): string
    {
        return $source === MetadataSource::SERVARR ? 'Media manager' : ConnectionTypes::find($source)->label ?? $source;
    }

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
