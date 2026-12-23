<?php

declare(strict_types=1);

namespace App\MediaManager\ReleaseLocks;

use App\Core\Utils\StringUtils;
use App\MediaManager\Models\MediaManagerReleaseProfile;

/**
 * Works out which value of a list a title is locked to, or should be, from its tags, the release
 * profiles of its media manager, and what its files are. It asks nothing and changes nothing.
 *
 * A title gets one lock from a list, because a release has to pass every profile that holds for the
 * title, and no release comes from two groups. So a title that a profile already holds to a value
 * keeps that lock, whoever made the profile and whatever its tag is called. A profile counts only
 * when each of its terms asks for the same value, because one term is enough for a release to
 * pass, so a profile for `dual` or MARK lets every dual release through.
 */
final readonly class ReleaseLockPlanner
{
    /** What every tag of a lock starts with, which tells it from a tag that only marks a title. */
    public const string TAG_PREFIX = 'lock-';

    public function __construct(private StringUtils $stringUtils) {}

    /** The tag of the lock on `$value`, or '' when no letter or digit of it can be in a tag. */
    public function tag(string $value): string
    {
        $slug = trim($this->stringUtils->toSlug($value), '-');

        return $slug === '' ? '' : self::TAG_PREFIX . $slug;
    }

    /**
     * @param list<string> $listed The values a person listed, in their order.
     * @param list<list<string>> $files The values of `$known` and `$listed` that each file of the title has.
     * @param list<string> $titleTags
     * @param list<MediaManagerReleaseProfile> $profiles
     * @param list<string> $known More values a profile may hold a title to, such as every streaming service.
     */
    public function plan(ReleaseLockKind $kind, array $listed, array $files, array $titleTags, array $profiles, array $known = []): ReleaseLockPlan
    {
        $values = self::unique([...$listed, ...array_merge(...$files), ...$known]);
        $carried = array_map(strtolower(...), $titleTags);
        $counts = self::counts($listed, $files);

        $locks = [];
        foreach ($profiles as $profile) {
            $value = $profile->holdsFor($carried) ? self::lockedValue($kind, $profile, $values) : null;
            if ($value !== null) {
                $locks[strtolower($value)] ??= ['value' => $value, 'profile' => $profile];
            }
        }
        $locks = array_values($locks);
        if ($locks !== []) {
            $others = array_values(array_map(static fn(array $lock): string => $lock['value'], array_slice($locks, 1)));
            // Two words can stand in one release name, while two groups or two services cannot.
            $twice = $others !== [] && $kind !== ReleaseLockKind::Word;

            return new ReleaseLockPlan($kind, $twice ? ReleaseLockState::LockedTwice : ReleaseLockState::Locked, $locks[0]['value'], $this->tag($locks[0]['value']), profile: $locks[0]['profile'], others: $others, counts: $counts, files: count($files));
        }

        $value = array_find($listed, fn(string $value): bool => in_array($this->tag($value), $carried, true));
        $addsTag = $value === null;
        $value ??= array_key_first($counts);
        if ($value === null) {
            return new ReleaseLockPlan($kind, ReleaseLockState::NoneListed, files: count($files));
        }
        $value = (string) $value;
        $tag = $this->tag($value);
        if ($tag === '') {
            return new ReleaseLockPlan($kind, ReleaseLockState::NoTag, $value, counts: $counts, files: count($files));
        }

        $ofTag = array_values(array_filter($profiles, static fn(MediaManagerReleaseProfile $profile): bool => in_array($tag, $profile->tags, true)));
        foreach ($ofTag as $profile) {
            $other = $profile->enabled ? self::lockedValue($kind, $profile, $values) : null;
            if ($other !== null && strcasecmp($other, $value) !== 0) {
                return new ReleaseLockPlan($kind, ReleaseLockState::TagTaken, $value, $tag, profile: $profile, others: [$other], counts: $counts, files: count($files));
            }
        }
        $there = array_values(array_filter($ofTag, static fn(MediaManagerReleaseProfile $profile): bool => self::asksFor($kind, $profile, $value)));
        $profile = array_find($there, static fn(MediaManagerReleaseProfile $profile): bool => $profile->enabled) ?? $there[0] ?? null;

        return new ReleaseLockPlan($kind, $addsTag || $profile === null ? ReleaseLockState::ToLock : ReleaseLockState::Off, $value, $tag, $addsTag, $profile, counts: $counts, files: count($files));
    }

    /**
     * The value each term of the profile asks for, or null when a term asks for something else. The
     * shortest value wins, because the text `-MARK` asks for MARK and lets MARKET through as well.
     *
     * @param list<string> $values
     */
    private static function lockedValue(ReleaseLockKind $kind, MediaManagerReleaseProfile $profile, array $values): ?string
    {
        // A group a person locked by hand need not be in the list or among the title's files.
        if ($kind === ReleaseLockKind::ReleaseGroup) {
            foreach ($profile->required as $term) {
                if (preg_match('/\A(?:-([^\s\/]+)|\[([^\]\/]+)\])\z/', $term, $named) === 1) {
                    $values[] = ($named[2] ?? '') !== '' ? $named[2] : $named[1];
                }
            }
        }
        $asked = array_values(array_filter($values, static fn(string $value): bool => self::asksFor($kind, $profile, $value)));
        usort($asked, static fn(string $a, string $b): int => mb_strlen($a) <=> mb_strlen($b));

        return $asked[0] ?? null;
    }

    private static function asksFor(ReleaseLockKind $kind, MediaManagerReleaseProfile $profile, string $value): bool
    {
        return $profile->required !== []
            && array_all($profile->required, static fn(string $term): bool => $kind->isAskedForBy($term, $value));
    }

    /**
     * How many files have each value of the list, the most first, and the one listed first where two
     * have as many.
     *
     * @param list<string> $listed
     * @param list<list<string>> $files
     * @return array<string, int>
     */
    private static function counts(array $listed, array $files): array
    {
        $counts = [];
        foreach ($listed as $value) {
            $has = count(array_filter($files, static fn(array $values): bool => in_array(strtolower($value), array_map(strtolower(...), $values), true)));
            if ($has > 0) {
                $counts[$value] = $has;
            }
        }
        // A sort in PHP keeps the order of equal values, so the list's own order decides a tie.
        arsort($counts);

        return $counts;
    }

    /**
     * @param list<string> $values
     * @return list<string> Each value once, whatever its letter case, in its first spelling.
     */
    private static function unique(array $values): array
    {
        $unique = [];
        foreach ($values as $value) {
            if (trim($value) !== '') {
                $unique[strtolower($value)] ??= $value;
            }
        }

        return array_values($unique);
    }
}
