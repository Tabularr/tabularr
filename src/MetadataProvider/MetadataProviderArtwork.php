<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\ImageCache\ArtworkFetchDiagnostics;
use App\ImageCache\CoverImage;
use App\Library\Models\ArtworkKind;

/**
 * Fetches the images a metadata provider's answers name by path: a title's poster, backdrop and
 * banner, a season's poster, an episode's still, and a person's photo. See
 * docs/METADATA_PROVIDERS.md "Provider artwork and credits".
 *
 * {@see MetadataProviderArtworkRegistry} maps each type in {@see types()} to its implementation,
 * which picks the size it fetches and refuses a path its image host would not serve.
 */
interface MetadataProviderArtwork extends ConnectionPort
{
    /**
     * One kind of a title's or a season's art, or null when the path or the fetch fails. The
     * `$original` is the image at the size the provider keeps it, which Write Artwork Files saves.
     * The `$diagnostics` collect a request that got no answer, as in {@see fetchPersonPhoto()}.
     */
    public function fetchTitleArt(Connection $connection, string $path, ArtworkKind $kind, bool $original = false, ?ArtworkFetchDiagnostics $diagnostics = null): ?CoverImage;

    /** An episode's still, or null when the path or the fetch fails. */
    public function fetchEpisodeStill(Connection $connection, string $path): ?CoverImage;

    /**
     * A person's photo, or null when the path or the fetch fails. The `$diagnostics` collect a request
     * that got no answer, which tells a provider that may hold the photo from one that has none.
     */
    public function fetchPersonPhoto(Connection $connection, string $path, ?ArtworkFetchDiagnostics $diagnostics = null): ?CoverImage;

    /**
     * The address on the provider's public image host that anyone may fetch the image at, with no key and
     * no query, or null for a path the host would not serve.
     */
    public function publicAddress(string $path): ?string;
}
