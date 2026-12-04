<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata;

/**
 * The install's version-tag style, handed to {@see VersionTagEditor} as a plain value
 * object, so the editor never imports Tasks or Servarr.
 */
final readonly class VersionTagStyle
{
    public function __construct(
        public bool                 $enabled,
        public string               $prefix,
        public VersionTagWrap       $wrap,
        public VersionTagPlacement  $placement,
        public string               $episodeLayout,
        public string               $movieLayout,
    ) {}

    public function token(int $n): string
    {
        return $this->prefix . 'v' . $n;
    }

    /**
     * Case-insensitive match for `{prefix}v{n}`. The prefix holds letters only,
     * so interpolating it is safe, and it is quoted anyway.
     */
    public function tagPattern(): string
    {
        return '/(?<![A-Za-z])' . preg_quote($this->prefix, '/') . 'v(\d+)\b/i';
    }
}
