<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

use App\Core\Utils\ImportLimit;
use App\Core\Utils\Json;
use App\MediaTable\Presets\PresetMaker;

/**
 * The file of a tag set, which Export on the Title Tags page writes and the preset website hands
 * out. {@see TagSetFileReader} reads one. TITLE_TAG_SYNC.md "Tag sets" holds the shape.
 *
 * @phpstan-import-type TagSetConfig from TagSet
 * @phpstan-type TagSetFileArray array{version: int, made_with: string, preset_type: string, name: string, config: TagSetConfig}
 */
final class TagSetFile
{
    /** The `preset_type` of the file, and the kind the preset website lists it under. */
    public const string KIND = 'tag_set';

    /** The version of the shape. A later one is refused, and an older one is converted. */
    public const int VERSION = 1;

    /**
     * The most bytes of a set's text, the limit every Import from File shares. Import from File
     * checks a file against it before reading it, and the reader before decoding.
     */
    public const int MOST_BYTES = ImportLimit::MOST_BYTES;

    private function __construct() {}

    /**
     * @param string|null $madeWith The version of the app it was made with, or null for this one.
     * @return TagSetFileArray
     */
    public static function of(TagSet $set, ?string $madeWith = null): array
    {
        return [
            'version'        => self::VERSION,
            PresetMaker::KEY => $madeWith ?? PresetMaker::ofThisApp(),
            'preset_type'    => self::KIND,
            'name'           => $set->name,
            'config'         => $set->config(),
        ];
    }

    /** Why a set's text of this many bytes is too large to read, or null. */
    public static function tooLarge(int $bytes): ?string
    {
        return ImportLimit::refusal($bytes, 'tag set');
    }

    /** The file as text, as Export and the website write it. */
    public static function json(TagSet $set, ?string $madeWith = null): string
    {
        return Json::encodeValue(self::of($set, $madeWith), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }
}
