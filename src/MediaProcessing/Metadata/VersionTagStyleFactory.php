<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\AppVersion;

/**
 * Builds a {@see VersionTagStyle} from Config, or from unsaved form values for the live
 * preview. The editor stays free of Config, so a test constructs a style directly.
 */
class VersionTagStyleFactory
{
    public const int PREFIX_MAX_LENGTH = 8;

    public function __construct(
        private readonly Config $config,
        private readonly RunOptions $runOptions,
    ) {}

    public function fromConfig(): VersionTagStyle
    {
        return $this->make(
            enabled: $this->runOptions->isUpdateVersionTag(),
            prefix: $this->config->settingString('tasks.version_tag.prefix'),
            wrap: $this->config->settingString('tasks.version_tag.wrap'),
            placement: $this->config->settingString('tasks.version_tag.placement'),
            episodeLayout: $this->config->settingString('library.sonarr_episode_filename_layout'),
            movieLayout: $this->config->settingString('library.radarr_movie_filename_layout'),
        );
    }

    /**
     * Preview always stamps, so the user sees the result before turning the feature on.
     * Layouts are posted with the other knobs, because they live on the same File Naming
     * settings form.
     *
     * @param array<string, string> $fields
     */
    public function fromPreviewFields(array $fields): VersionTagStyle
    {
        $stored = $this->fromConfig();

        return $this->make(
            enabled: true,
            prefix: $fields['tasks.version_tag.prefix'] ?? $stored->prefix,
            wrap: $fields['tasks.version_tag.wrap'] ?? $stored->wrap->value,
            placement: $fields['tasks.version_tag.placement'] ?? $stored->placement->value,
            episodeLayout: $fields['library.sonarr_episode_filename_layout'] ?? $stored->episodeLayout,
            movieLayout: $fields['library.radarr_movie_filename_layout'] ?? $stored->movieLayout,
        );
    }

    public function make(
        bool   $enabled,
        string $prefix,
        string $wrap,
        string $placement,
        string $episodeLayout,
        string $movieLayout,
    ): VersionTagStyle {
        return new VersionTagStyle(
            enabled: $enabled,
            prefix: self::normalizePrefix($prefix),
            wrap: VersionTagWrap::tryFrom($wrap) ?? VersionTagWrap::Automatic,
            placement: VersionTagPlacement::tryFrom($placement) ?? VersionTagPlacement::Automatic,
            episodeLayout: $episodeLayout,
            movieLayout: $movieLayout,
        );
    }

    public static function normalizePrefix(string $prefix): string
    {
        $prefix = trim($prefix);
        if ($prefix === '' || preg_match('/^[A-Za-z]{1,' . self::PREFIX_MAX_LENGTH . '}$/', $prefix) !== 1) {
            return AppVersion::INITIALS;
        }

        return $prefix;
    }
}
