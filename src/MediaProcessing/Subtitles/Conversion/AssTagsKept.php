<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

/**
 * The ASS override tags a conversion writes back into the SRT text instead of translating or
 * removing them.
 *
 * Position tags are `\an1` to `\an9`, which Plex, Jellyfin, and most players read in an SRT
 * file to place a cue, so keeping them keeps a sign at the top of the screen. A listed tag is
 * kept when it equals the tag, as `an8` or `pos(10,20)` does, or names it, as `pos` names
 * every `\pos(...)`. A listed tag may carry its backslash and braces, which are dropped. The
 * drawing tag `\p` is never kept, because its drawing commands would show as text.
 */
final readonly class AssTagsKept
{
    /** @var list<string> the listed tags, without backslashes and braces */
    public array $tags;

    /** @param list<string> $tags tags to keep, such as `pos` or `\fs20` */
    public function __construct(
        public bool $positions = false,
        array $tags = [],
    ) {
        $listed = [];
        foreach ($tags as $tag) {
            $bare = trim(str_replace(['{', '}', '\\'], '', $tag));
            if ($bare !== '' && !in_array($bare, $listed, true)) {
                $listed[] = $bare;
            }
        }
        $this->tags = $listed;
    }

    /** Whether one tag of an override block, written without its backslash, is kept. */
    public function keeps(string $tag): bool
    {
        $name = self::nameOf($tag);
        if ($name === 'p') {
            return false;
        }
        if ($this->positions && preg_match('/^an[1-9]$/', $tag) === 1) {
            return true;
        }

        return in_array($tag, $this->tags, true) || in_array($name, $this->tags, true);
    }

    /** Whether the conversion keeps any tag at all. */
    public function keepsAny(): bool
    {
        return $this->positions || $this->tags !== [];
    }

    /**
     * The name of a tag without its value, such as `pos` for `pos(10,20)` and `1c` for
     * `1c&H00FF00&`, which is also how a conversion counts what it removed.
     */
    public static function nameOf(string $tag): string
    {
        preg_match('/^(?:iclip|alpha|fsc[xy]?|fr[xyz]?|fade|fad|fa[xy]?|bord|shad|blur|clip|move|pos|org|fn|fs|kf|ko|be|[1-4][ac]|an|[caksq]|[a-zA-Z]+)/', $tag, $name);

        return $name[0] ?? 'override';
    }
}
