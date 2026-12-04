<?php

declare(strict_types=1);

namespace App\Library\MetadataChoices;

use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Config\Registry\LibraryRegistry;

/**
 * The metadata choices of the library paths, as config.json holds them. The episode order is none of
 * them, because {@see \App\MetadataProvider\EpisodeOrderChain} resolves it.
 */
class LibraryPathChoices
{
    public function __construct(private readonly LibraryRegistry $libraries) {}

    /**
     * The folders of the library paths that chose anything.
     *
     * @return list<string>
     */
    public function folders(): array
    {
        $folders = [];
        foreach ($this->libraries->getLibraries() as $library) {
            foreach ($library->paths as $path) {
                if (!self::of($path)->isEmpty()) {
                    $folders[] = $path->path;
                }
            }
        }

        return $folders;
    }

    /** What the library path holding a title's path chose. */
    public function forTitlePath(string $titlePath): MetadataChoices
    {
        $path = $this->libraries->findLibraryPathForPath($titlePath);

        return $path === null ? new MetadataChoices() : self::of($path);
    }

    /**
     * What a library path chose. A path of music has a first source alone, because no metadata
     * provider serves music, and no path takes a source that has nothing for its kind. A value
     * that does not count stays stored, so a media type set back brings it back.
     */
    public static function of(LibraryPath $path): MetadataChoices
    {
        $kind = $path->kind();
        $source = MetadataSource::tryFrom($path->metadataSource);
        $provided = $kind !== MediaKind::Music;

        return new MetadataChoices(
            $source !== null && self::gives($source, $kind) ? $source : null,
            $provided && $path->providerLanguage !== '' ? $path->providerLanguage : null,
            $provided && $path->certificationCountry !== '' ? $path->certificationCountry : null,
            $provided ? $path->useOriginalTitle : null,
        );
    }

    /** Whether a source can give titles of a path's kind anything. A path of no kind holds any. */
    public static function gives(MetadataSource $source, ?MediaKind $kind): bool
    {
        return $kind === null || MetadataChoicePatch::gives($source, $kind);
    }
}
