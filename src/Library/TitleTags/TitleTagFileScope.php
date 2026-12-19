<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Utils\NameMark;
use App\Core\Utils\ListWords;
use App\Library\Exclusions\ExtensionListParser;

/**
 * The files an Auto Tagging rule looks at, which its File Extensions field names with file
 * extensions and extension groups, such as `@video, iso`, the way the Scanning settings page's
 * extension fields name them.
 *
 * A file outside the field is no part of the rule, so it neither matches nor leaves a title
 * unknown, and a title with no file inside the field is a title the rule does not match. An empty
 * field looks at every file, which is what a rule saved before the field existed does, so its tags
 * do not move by themselves. A new rule starts with {@see NEW_RULE}, because most rules ask about
 * video files and a person then sees at once that the rule looks only at them.
 */
final class TitleTagFileScope
{
    /** What the field of a new rule holds. */
    public const string NEW_RULE = '@video';

    /** What the field of a rule saved before it existed holds: nothing, so every file counts. */
    public const string EVERY_FILE = '';

    /** An extension as `media_files.file_extension` holds it, lowercase and without its dot. */
    private const string EXTENSION = '/^[a-z0-9][a-z0-9_+-]{0,15}$/';

    /** A group's name after its `@`. */
    private const string GROUP = '/^@[a-z0-9_-]{1,40}$/';

    /**
     * The field as it is stored: each extension and group in lowercase, without a leading dot,
     * once, in the order written, joined by a comma and a space.
     */
    public static function normalize(string $raw): string
    {
        return implode(', ', self::tokens($raw));
    }

    /**
     * The field's extensions and groups as a sentence names them, such as "@video or @disc" or
     * "@video, @disc, or iso", because a rule looks at a file of any of them.
     */
    public static function listed(string $raw): string
    {
        return ListWords::joined(self::tokens($raw), 'or');
    }

    /**
     * Why the field cannot be saved, as a sentence a person reads, or null when it can.
     *
     * @param array<string, list<string>>|null $groups The install's extension groups by name, or
     *        null where they are not known, as in a tag set file, whose groups are those of the
     *        install it comes from, so only the spelling of a group is read.
     */
    public static function problem(string $raw, ?array $groups): ?string
    {
        foreach (self::tokens($raw) as $token) {
            if (str_starts_with($token, '@')) {
                if (preg_match(self::GROUP, $token) !== 1 || ($groups !== null && !isset($groups[substr($token, 1)]))) {
                    return sprintf(
                        NameMark::fromStars('Tabularr has no extension group named %s. The *Extension Groups* section of the *Scanning* settings page lists the groups, such as @video and @audio.'),
                        $token,
                    );
                }
                continue;
            }
            if (preg_match(self::EXTENSION, $token) !== 1) {
                return sprintf(
                    '“%s” is not a file extension. Write an extension the way it ends a file name, such as mkv, or an extension group, such as @video.',
                    $token,
                );
            }
        }

        return null;
    }

    /**
     * The extensions the field names, with each group expanded by {@see ExtensionListParser},
     * or null when it is empty and the rule looks at every file. A group the install no longer
     * has expands to nothing and is put in `$unknownGroups` with its `@`, so the caller can leave
     * the rule's titles unknown rather than untag them.
     *
     * @param array<string, list<string>> $groups The install's extension groups by name.
     * @param list<string> $unknownGroups
     * @return list<string>|null
     */
    public static function extensions(string $raw, array $groups, array &$unknownGroups = []): ?array
    {
        $unknownGroups = [];
        if (self::tokens($raw) === []) {
            return null;
        }
        $names = [];
        $extensions = ExtensionListParser::parse($raw, $groups, $names);
        $unknownGroups = array_map(static fn(string $name): string => '@' . $name, $names);

        return $extensions;
    }

    /**
     * The field's extensions and groups, split on commas, semicolons, and spaces, lowercase,
     * without a leading dot, and each once.
     *
     * @return list<string>
     */
    private static function tokens(string $raw): array
    {
        $parts = preg_split('/[\s,;]+/u', strtolower(trim($raw)));
        $tokens = [];
        foreach ($parts === false ? [] : $parts as $part) {
            $token = ltrim($part, '.');
            if ($token !== '') {
                $tokens[$token] = true;
            }
        }

        // An all-digit word becomes an int key, so each is cast back.
        return array_map(static fn(int|string $word): string => (string) $word, array_keys($tokens));
    }
}
