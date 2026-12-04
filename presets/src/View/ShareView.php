<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Catalog\Preset;
use Site\View\ShareCard;
use Site\View\SiteUrls;

/**
 * What another website shows of a link to a page of this one.
 */
final class ShareView
{
    /** The list of presets. */
    public static function site(string $description): ShareCard
    {
        return new ShareCard('Presets for Tabularr’s Media Table', $description, SiteUrls::PRESETS . '/');
    }

    /**
     * One preset.
     *
     * @param string $picture The address of its picture on this host, or empty.
     */
    public static function preset(Preset $preset, string $picture): ShareCard
    {
        return new ShareCard($preset->name, $preset->description, SiteUrls::PRESETS . $preset->url(), $picture === '' ? '' : SiteUrls::PRESETS . $picture);
    }
}
