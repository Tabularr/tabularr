<?php

declare(strict_types=1);

namespace App\MetadataProvider\Support;

use App\Connections\Registry\ConnectionTypes;

/**
 * A title's page on a metadata provider's own site, the page for editing its external ids, the
 * provider's search for a name, its page for adding a title, and its page for a series' seasons,
 * from the patterns its descriptor declares. The title page is also the attribution TheTVDB asks
 * for wherever its data shows.
 */
final class MetadataProviderTitlePage
{
    /** The page, or '' when the type declares none for the kind or the id is empty. */
    public static function url(string $type, string $titleKind, string $providerId): string
    {
        $providerId = trim($providerId);
        $pattern = ConnectionTypes::find($type)->titlePages[$titleKind] ?? '';
        if ($pattern === '' || $providerId === '') {
            return '';
        }

        return str_replace('{id}', rawurlencode($providerId), $pattern);
    }

    /**
     * The page for editing one kind of a title's data on the provider's own site, which is the
     * edit page itself when the provider has no page of its own for that kind, or '' when the
     * type declares no edit page for the kind of title or the id or slug its pattern names is
     * empty.
     */
    public static function editUrl(string $type, string $titleKind, string $providerId, string $slug, ProviderEditPage $page = ProviderEditPage::Main): string
    {
        $pages = ConnectionTypes::find($type)->editPages[$titleKind] ?? [];
        $pattern = $pages[$page->value] ?? $pages[ProviderEditPage::Main->value] ?? '';
        $values = ['{id}' => trim($providerId), '{slug}' => trim($slug)];
        foreach ($values as $token => $value) {
            if (str_contains($pattern, $token) && $value === '') {
                return '';
            }
        }

        return $pattern === '' ? '' : strtr($pattern, array_map(rawurlencode(...), $values));
    }

    /**
     * The provider's search for a name among titles of one kind, or '' when the type declares no
     * search for the kind or the name is empty.
     */
    public static function searchUrl(string $type, string $titleKind, string $name): string
    {
        $name = trim($name);
        $pattern = ConnectionTypes::find($type)->searchPages[$titleKind] ?? '';

        return $pattern === '' || $name === '' ? '' : str_replace('{query}', rawurlencode($name), $pattern);
    }

    /**
     * The provider's page for adding a title of one kind, or '' when the type declares none. The
     * page may be the provider's sign-in page, which goes on to the add page after a sign-in.
     */
    public static function addUrl(string $type, string $titleKind): string
    {
        return ConnectionTypes::find($type)->addPages[$titleKind] ?? '';
    }

    /**
     * The provider's page where a person sees and changes how a series is split in seasons, or ''
     * when the type declares none or the id is empty.
     *
     * Where the provider names a series page by the series' slug and the slug is kept, the link
     * opens that page on its seasons, and otherwise it is the provider's one seasons page, found
     * by the id.
     */
    public static function seasonsUrl(string $type, string $providerId, string $slug = ''): string
    {
        $providerId = trim($providerId);
        $descriptor = ConnectionTypes::find($type);
        if ($descriptor === null || $providerId === '') {
            return '';
        }
        $slug = trim($slug);
        if ($descriptor->slugSeasonsPage !== null && $slug !== '') {
            return str_replace('{slug}', rawurlencode($slug), $descriptor->slugSeasonsPage);
        }
        $pattern = $descriptor->seasonsPage ?? '';

        return $pattern === '' ? '' : str_replace('{id}', rawurlencode($providerId), $pattern);
    }
}
