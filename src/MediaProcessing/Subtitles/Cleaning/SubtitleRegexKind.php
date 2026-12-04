<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

/**
 * What a section of `SubtitleCleanerRegex.php` does to a line its patterns match.
 *
 * A section is named for its kind, as `PURGE_REGEX`, or for its kind and a category, as
 * `PURGE_REGEX_NAMES`. The value is the kind's section name.
 */
enum SubtitleRegexKind: string
{
    case Whitelist = 'WHITELIST_REGEX';
    case AlwaysWarn = 'ALWAYS_WARN_REGEX';
    case Warning = 'WARNING_REGEX';
    case Purge = 'PURGE_REGEX';

    /** The word the task options of this kind start with, which is the first word of their labels. */
    public function optionPrefix(): string
    {
        return match ($this) {
            self::Whitelist => 'keep',
            self::AlwaysWarn => 'flag',
            self::Warning => 'score',
            self::Purge => 'remove',
        };
    }

    /** The task option of a section of this kind, as `remove_names` is of `PURGE_REGEX_NAMES`. */
    public function optionKey(string $section): string
    {
        return $this->optionPrefix() . strtolower(substr($section, strlen($this->value)));
    }

    /** The section a task option turns on and off, or null for a key no section has. */
    public static function sectionOfOption(string $key): ?string
    {
        foreach (self::cases() as $kind) {
            $prefix = $kind->optionPrefix() . '_';
            if (str_starts_with($key, $prefix)) {
                return $kind->value . '_' . strtoupper(substr($key, strlen($prefix)));
            }
        }

        return null;
    }

    /** The kind a section name belongs to, or null for a section that holds no patterns. */
    public static function ofSection(string $section): ?self
    {
        foreach (self::cases() as $kind) {
            if ($section === $kind->value || str_starts_with($section, $kind->value . '_')) {
                return $kind;
            }
        }

        return null;
    }
}
