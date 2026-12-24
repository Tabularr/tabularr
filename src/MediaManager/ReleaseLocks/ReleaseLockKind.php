<?php

declare(strict_types=1);

namespace App\MediaManager\ReleaseLocks;

use App\Config\SettingsRegistry;

/**
 * What a lock holds a title to, and where a release name carries it.
 *
 * The term of a lock is a pattern that Sonarr and Radarr take as `/pattern/i`. Both take a pattern
 * they cannot read and fail on it at the next release, so every character of a value that means
 * something in a pattern is escaped.
 */
enum ReleaseLockKind: string
{
    case ReleaseGroup = 'release_group';
    case StreamingService = 'streaming_service';
    case Word = 'word';

    /** The characters that mean something in a pattern. A hyphen does only inside brackets. */
    private const string SPECIAL = '\\/^$.|?*+()[]{}#';

    /** What the sample release names stand beside a value, which no real release holds. */
    private const string OTHER = 'QZXJ';

    /**
     * The term that a release name with `$value` matches.
     *
     * A release group stands after a hyphen or a bracket, as in `x264-MARK` and `[MARK] Show`, or
     * at the end of the name or of its brackets, as in `(1080p x265 MARK)`. A service whose code is
     * also a word, such as `NOW`, stands just before the WEB source, as Tabularr reads it in a file
     * name. Any other service and a word stand between characters that are no letter and no digit.
     */
    public function term(string $value): string
    {
        $value = trim($value);
        $escaped = addcslashes($value, self::SPECIAL);

        return match (true) {
            $this === self::ReleaseGroup => '/[-\[]' . $escaped . '(?!\w)|(?<!\w)' . $escaped . '(?=[\])]|$)/i',
            $this === self::StreamingService && in_array(strtolower($value), SettingsRegistry::RELEASE_STREAMING_SERVICE_WORDS, true) => '/(?<![a-z0-9])' . $escaped . '(?=[ ._-]+WEB)/i',
            default => '/(?<![a-z0-9])' . $escaped . '(?![a-z0-9])/i',
        };
    }

    /**
     * Whether a term of a release profile asks for `$value`: it matches a release name that carries
     * the value, and does not match the same name with another value in its place. A term such as
     * `1080p` in a list of release groups therefore asks for no group.
     */
    public function isAskedForBy(string $term, string $value): bool
    {
        if ($term === $this->term($value)) {
            return true;
        }

        return !array_any($this->names(self::OTHER), static fn(string $name): bool => ReleaseProfileTerm::matches($term, $name))
            && array_any($this->names(trim($value)), static fn(string $name): bool => ReleaseProfileTerm::matches($term, $name));
    }

    /** @return list<string> Release names that carry `$value`, one for each place it can stand. */
    private function names(string $value): array
    {
        return match ($this) {
            self::ReleaseGroup => ['Tabularr.Check-' . $value, '[' . $value . '] Tabularr Check', 'Tabularr Check (S01 ' . $value . ')'],
            self::StreamingService => ['Tabularr.Check.' . $value . '.WEB'],
            self::Word => ['Tabularr.Check.' . $value . '.End'],
        };
    }
}
