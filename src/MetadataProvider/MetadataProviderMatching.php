<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Config;

/**
 * Whether Tabularr matches titles by name, which Match Titles by Name in the Metadata Providers
 * section of Settings → Metadata and the Features step of Setup turn on and off.
 *
 * Matching is the last step of a title's anchor, the search by folder name and year that
 * {@see MetadataProviderMatchStep} runs, and the Needs Review list it fills. While it is off no
 * pass searches, so a title no source names an id for gets no provider data, while a title a
 * source names an id for is fetched as before and a title an earlier search matched keeps that
 * match. See docs/METADATA_PROVIDERS.md "Matching by name".
 */
final readonly class MetadataProviderMatching
{
    /** The setting that turns matching on and off. */
    public const string SETTING = 'metadata.match_titles';

    public function __construct(private Config $config) {}

    /** Whether passes search providers by name and Metadata Matches lists titles to confirm. */
    public function isOn(): bool
    {
        return $this->config->settingBool(self::SETTING);
    }
}
