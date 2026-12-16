<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata;

/**
 * The install's version-tag style, handed to {@see VersionTagEditor} as a plain value
 * object, so the editor never imports Tasks or Servarr.
 *
 * `$fileLayout` is the layout of the one file the style was made for, when the library knows its
 * series, and the editor then reads it instead of telling an episode from a movie by the name.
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
        public ?string              $fileLayout = null,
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
