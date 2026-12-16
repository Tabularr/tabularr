<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Utils\MountMapResolver;
use App\Library\Scanner\FilmFileRole;

/**
 * Renders a Sonarr and Radarr file-token template against a pre-resolved context.
 *
 * It stays in step with `web/assets/js/app/filename-template.js`. The shared parity
 * fixture `tests/Fixtures/filename-template-parity.json` runs the same cases through both.
 *
 * `{file.file_path}` and other blocked `{group.field}` ids skip the file. A file whose
 * template names a number its scope requires, such as a series file's `{season}` or
 * `{episode}`, skips when that number is missing. A season or episode number a template names
 * is needed whatever the file's media kind, so a film or a file in a work folder skips too. So is
 * the air date in a template that numbers its episodes by it alone, because every episode with no
 * date would take one name. A file of two or more episodes skips with such a template too, because
 * its name would hold the first episode's date alone. A film's extra and a disc's own files keep
 * their names, because the film's name is not theirs. Each part of a multi-part film keeps its
 * name too, and so does each part of an episode in parts, such as `pt1` and `pt2`, because no
 * token spells a part and Plex stacks the parts by their names. Rendered, two parts of one
 * episode would take one name, and the part number would be lost.
 *
 * A file holding episodes in a row names them as a range, as Sonarr's Prefixed Range does:
 * `S{season:00}E{episode:00}` renders `S01E01-E03` and `{absolute:000}` renders `001-003`. The
 * letter right before `{episode}` starts the second number, so a template with none skips.
 *
 * A render that resolved no token at all is a skip rather than a name. A template of
 * literals alone still renders, because those literals are the name the user asked for.
 */
final class FilenameTemplateEngine
{
    /** The context key that holds a movie file's role when it is not the feature, as a {@see FilmFileRole} value. */
    public const string FILM_ROLE_KEY = 'file.film_role';

    /** The context key that holds how many parts a multi-part film has, set only above one. */
    public const string FILM_PARTS_KEY = 'file.film_parts';

    /** The context key that holds how many parts an episode in parts has, set only above one. */
    public const string EPISODE_PARTS_KEY = 'file.episode_parts';

    /** Set when Sonarr gives every episode of the file an absolute number, which the anime format needs. */
    public const string ABSOLUTE_NUMBERS_KEY = 'file.absolute_numbers';

    /** The tokens whose length counts the bytes of the title, because Sonarr shortens an episode title apart from every other text. */
    private const array EPISODE_TITLE_KEYS = ['episodetitle', 'episodecleantitle'];

    /**
     * Sonarr wrapping, the tags `{edition-{…}}`, `{imdb-{…}}`, `{tmdb-{…}}` and `{tvdb-{…}}`,
     * then `{group.field}`. A tag with no value prints nothing, its braces included.
     *
     * `{{` and `}}` are escaped braces.
     */
    public const string TOKEN_PATTERN = '/\{\{|\}\}|\{(?<wrap>edition|imdb(?:id)?|tmdb(?:id)?|tvdb(?:id)?)-\{(?<edtoken>[^{}:]+)(?::(?<edfmt>[^}]+))?\}(?<edclose>\})|\{(?<prefix>[- ._\[(]*)(?<token>[A-Za-z0-9]+(?:(?<separator>[- ._]+)[A-Za-z0-9]+)?)(?::(?<fmt>[ ,A-Za-z0-9+-]+(?<![- ])))?(?<suffix>[- ._)\]]*)\}|\{(?<gfield>[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*)\}/iu';

    public static function render(string $template, TemplateContext $context): FilenameTemplateRender
    {
        return self::renderParsed(FilenameTemplate::parse($template), $context);
    }

    public static function renderParsed(FilenameTemplate $template, TemplateContext $context): FilenameTemplateRender
    {
        $skip = self::skipReason($template, $context);
        if ($skip !== null) {
            return FilenameTemplateRender::skip($skip);
        }

        $out = '';
        $tokens = 0;
        $resolved = 0;
        $previous = null;
        foreach ($template->parts as $part) {
            $out .= self::renderPart($part, $context, $tokens, $resolved, self::rangeLetter($previous, $part));
            $previous = $part;
        }
        // Every token came back empty, so the stem is whatever punctuation the template
        // held between them. That is a rename to `.mkv` or to `SE`, not a name.
        if ($tokens > 0 && $resolved === 0) {
            return FilenameTemplateRender::skip('No metadata resolved for this file.');
        }

        $stem = str_replace('{ellipsis}', '...', self::clean($out));
        if ($stem === '') {
            return FilenameTemplateRender::skip('The template renders an empty name.');
        }

        return FilenameTemplateRender::stem($stem);
    }

    public static function skipReason(FilenameTemplate $template, TemplateContext $context): ?string
    {
        $role = $context->print(self::FILM_ROLE_KEY);
        if ($role === FilmFileRole::DiscMember->value) {
            return "A disc's own files keep their names.";
        }
        if ($role !== '') {
            return 'An extra keeps its own name.';
        }
        if (($context->intOrNull(self::FILM_PARTS_KEY) ?? 0) > 1) {
            return 'Each part of a multi-part film keeps its name.';
        }
        if (($context->intOrNull(self::EPISODE_PARTS_KEY) ?? 0) > 1) {
            return 'Each part of an episode in parts keeps its name.';
        }
        $named = [];
        $needsEpisode = false;
        $everyEpisodeHasALetter = true;
        foreach ($template->parts as $index => $part) {
            $previous = $template->parts[$index - 1] ?? null;
            if ($part->kind === 'field') {
                $id = $part->group . '.' . $part->field;
                if (FilenameTemplateTokenTable::isBlockedField($id)) {
                    return FilenameTemplateTokenTable::blockedSkipReason($id);
                }
                continue;
            }
            if ($part->kind !== 'naming' && $part->kind !== 'edition') {
                continue;
            }
            $key = $part->kind === 'edition'
                ? FilenameTemplateTokenTable::simplify($part->name)
                : $part->simplifiedName();
            $named[$key] = true;
            if ($key === 'episode') {
                $needsEpisode = true;
                $everyEpisodeHasALetter = $everyEpisodeHasALetter && self::rangeLetter($previous, $part) !== '';
            }
        }
        // One file, two or more episodes. The loader leaves out the last episode when the
        // numbers have a gap, because no range names episodes 1 and 3 alone.
        $multiEpisode = ($context->intOrNull('entry.count') ?? 0) > 1;
        if ($needsEpisode && $multiEpisode) {
            if ($context->intOrNull('lastepisode') === null) {
                return "The file's episodes are not numbered in a row.";
            }
            if (!$everyEpisodeHasALetter) {
                return 'This template cannot name a range of episodes without an E or x right before {episode}.';
            }
        }
        // An absolute number with no last one would name one episode of the file's two or more.
        if (isset($named['absolute']) && $multiEpisode
            && $context->intOrNull('absolute') !== null && $context->intOrNull('lastabsolute') === null) {
            return "The file's absolute numbers are not in a row.";
        }
        $requiredKeys = array_unique([...FilenameTemplateTokenTable::requiredKeys($context->scope), ...FilenameTemplateTokenTable::NEEDED_NUMBER_KEYS]);
        foreach ($requiredKeys as $required) {
            if (isset($named[$required]) && $context->intOrNull($required) === null) {
                return ucfirst($required) . ' is missing.';
            }
        }
        if (isset($named[FilenameTemplateTokenTable::AIR_DATE_KEY]) && !self::printsAnEpisodeNumber($named, $context)) {
            if (!$context->hasValue(FilenameTemplateTokenTable::AIR_DATE_KEY)) {
                return 'Air date is missing.';
            }
            // Sonarr reads such a name as the first episode alone and counts the others as missing.
            if ($multiEpisode) {
                return 'The file holds more than one episode, and this template would name it by the first air date alone.';
            }
        }

        return null;
    }

    /**
     * Whether the template names a token that numbers an episode and has a number to print.
     *
     * @param array<string, true> $named
     */
    private static function printsAnEpisodeNumber(array $named, TemplateContext $context): bool
    {
        foreach (FilenameTemplateTokenTable::EPISODE_NUMBER_KEYS as $key) {
            if (isset($named[$key]) && $context->intOrNull($key) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<FilenameTemplatePart>
     */
    public static function parseParts(string $source): array
    {
        preg_match_all(self::TOKEN_PATTERN, $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $parts = [];
        $cursor = 0;
        foreach ($matches as $match) {
            $offset = (int) $match[0][1];
            $raw = $match[0][0];
            if ($offset > $cursor) {
                $parts[] = new FilenameTemplatePart('literal', substr($source, $cursor, $offset - $cursor));
            }
            $parts[] = self::partFromMatch($raw, $match);
            $cursor = $offset + strlen($raw);
        }
        if ($cursor < strlen($source)) {
            $parts[] = new FilenameTemplatePart('literal', substr($source, $cursor));
        }

        return $parts;
    }

    public static function clean(string $value): string
    {
        $value = preg_replace('/\(\s*\)|\[\s*\]/u', '', $value) ?? $value;
        // A dropped middle token leaves ` - - `. The repeat collapse below only folds a
        // run of one character, so the separators have to go first. Both ends need
        // whitespace, which keeps `Blu--ray` a hyphen rather than turning it into ` - `.
        $value = preg_replace('/\s+-(?:\s*-)+\s+/u', ' - ', $value) ?? $value;
        $value = preg_replace('/([- ._])\1+/u', '$1', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        $value = trim($value);
        $value = preg_replace('/^[\s\-._]+|[\s\-._]+$/u', '', $value) ?? $value;

        return $value;
    }

    /**
     * @param array<int|string, mixed> $match
     */
    private static function partFromMatch(string $raw, array $match): FilenameTemplatePart
    {
        if ($raw === '{{' || $raw === '}}') {
            return new FilenameTemplatePart('escape', $raw);
        }
        $wrap = self::named($match, 'wrap');
        if ($wrap !== '') {
            return new FilenameTemplatePart(
                'edition',
                $raw,
                self::named($match, 'edtoken'),
                '',
                '}',
                '',
                self::named($match, 'edfmt'),
                strtolower($wrap),
            );
        }
        $gfield = self::named($match, 'gfield');
        if ($gfield !== '') {
            [$group, $field] = explode('.', $gfield, 2);

            return new FilenameTemplatePart('field', $raw, $gfield, '', '', '', '', '', $group, $field);
        }
        $name = self::named($match, 'token');
        if (self::looksLikeField($name)) {
            [$group, $field] = explode('.', $name, 2);

            // The wrapping form `{-video.height}` reaches this branch through the Sonarr
            // alternative, so the prefix and suffix travel with the field or they are
            // dropped and `{Series.Title}{-video.height}` renders `A.B1080`. The captured
            // separator does not travel: the dot in `video.height` separates the group
            // from the column, it is not an instruction to spell the value with dots.
            return new FilenameTemplatePart(
                'field',
                $raw,
                $name,
                self::named($match, 'prefix'),
                self::named($match, 'suffix'),
                '',
                '',
                '',
                $group,
                $field,
            );
        }

        return new FilenameTemplatePart(
            'naming',
            $raw,
            $name,
            self::named($match, 'prefix'),
            self::named($match, 'suffix'),
            self::named($match, 'separator'),
            self::named($match, 'fmt'),
        );
    }

    private static function looksLikeField(string $name): bool
    {
        return (bool) preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $name);
    }

    /**
     * @param array<int|string, mixed> $match
     */
    private static function named(array $match, string $name): string
    {
        $value = $match[$name] ?? '';
        if (is_array($value)) {
            $first = $value[0] ?? '';

            return is_string($first) ? $first : '';
        }

        return is_string($value) ? $value : '';
    }

    /**
     * The letter right before an `{episode}` token, `E` or `x`, which starts the second number
     * of a range. Empty for any other part, or when the literal before it ends otherwise.
     */
    private static function rangeLetter(?FilenameTemplatePart $previous, FilenameTemplatePart $part): string
    {
        if ($part->kind !== 'naming' || $part->prefix !== '' || $part->simplifiedName() !== FilenameTemplateTokenTable::EPISODE_KEY) {
            return '';
        }
        if ($previous === null || $previous->kind !== 'literal' || preg_match('/[EeXx]$/', $previous->raw) !== 1) {
            return '';
        }

        return substr($previous->raw, -1);
    }

    /**
     * @param int $tokens Incremented for every part that reads the context.
     * @param int $resolved Incremented for every one of those that printed something.
     * @param string $rangeLetter The letter before an `{episode}` token, from {@see rangeLetter()}.
     */
    private static function renderPart(
        FilenameTemplatePart $part,
        TemplateContext $context,
        int &$tokens,
        int &$resolved,
        string $rangeLetter = '',
    ): string {
        if ($part->kind === 'literal') {
            return $part->raw;
        }
        if ($part->kind === 'escape') {
            return $part->raw === '{{' ? '{' : '}';
        }
        if ($part->kind === 'field') {
            $tokens++;
            $text = $context->print($part->group . '.' . $part->field);
            if ($text === '') {
                return '';
            }
            $text = self::cleanFileName($text);
            if ($text === '') {
                return '';
            }
            $resolved++;

            return $part->prefix . $text . $part->suffix;
        }
        if ($part->kind === 'edition') {
            $tokens++;
            $text = self::cleanFileName(self::resolveSonarrName($part->name, $part->formatter, $context));
            if ($text === '') {
                return '';
            }
            $resolved++;

            return '{' . $part->wrap . '-' . $text . '}';
        }
        // An unknown `{Token}` stays literal, so it is the user's own text rather than
        // metadata and it never counts as something this file resolved.
        if (!FilenameTemplateTokenTable::isKnown($part->name)) {
            return $part->raw;
        }
        $tokens++;
        $text = self::resolveSonarrName($part->name, $part->formatter, $context, $rangeLetter);
        if ($text === '') {
            return '';
        }
        if ($part->separator !== '') {
            $text = str_replace(' ', $part->separator, $text);
        }
        // A number has no letters of its own, and a range's letter keeps the template's case.
        if (!in_array(FilenameTemplateTokenTable::simplify($part->name), FilenameTemplateTokenTable::NUMBER_KEYS, true)) {
            $text = self::applyTokenCase($part->name, $text);
        }
        $text = self::cleanFileName($text);
        if ($text === '') {
            return '';
        }
        $resolved++;

        return $part->prefix . $text . $part->suffix;
    }

    private static function resolveSonarrName(string $name, string $formatter, TemplateContext $context, string $rangeLetter = ''): string
    {
        $key = FilenameTemplateTokenTable::simplify($name);
        if (in_array($key, FilenameTemplateTokenTable::NUMBER_KEYS, true)) {
            $number = $context->intOrNull($key);
            if ($number === null) {
                return '';
            }
            $text = self::formatNumber($number, $formatter);
            // A file holding episodes in a row: `01` becomes `01-E03`, and `001` becomes `001-003`.
            $last = match ($key) {
                FilenameTemplateTokenTable::EPISODE_KEY => $rangeLetter === '' ? null : $context->intOrNull('lastepisode'),
                'absolute'                              => $context->intOrNull('lastabsolute'),
                default                                 => null,
            };
            if ($last !== null && $last !== $number) {
                $text .= '-' . $rangeLetter . self::formatNumber($last, $formatter);
            }

            return $text;
        }
        if ($key === 'customformat') {
            if ($formatter === '') {
                return '';
            }
            $named = $context->print('customformat:' . $formatter);

            return $named !== '' ? $named : '';
        }
        if ($key === 'customformats') {
            $joined = $context->print('customformats');
            if ($formatter === '' || $joined === '') {
                return $joined;
            }

            return self::filterCustomFormats($joined, $formatter);
        }
        $text = $context->print($key);
        if ($formatter !== '' && preg_match('/^-?\d+$/', $formatter) === 1 && preg_match('/^0+$/', $formatter) !== 1) {
            $first = $context->print($key . ':first');

            return match (true) {
                $first !== ''                                 => self::truncateTitles($text, $first, $context->print($key . ':last'), (int) $formatter),
                in_array($key, self::EPISODE_TITLE_KEYS, true) => self::truncateTitles($text, $text, $text, (int) $formatter),
                default                                       => self::truncate($text, (int) $formatter),
            };
        }

        return $text;
    }

    private static function formatNumber(int $number, string $formatter): string
    {
        if ($formatter !== '' && preg_match('/^0+$/', $formatter) === 1) {
            return sprintf('%0' . strlen($formatter) . 'd', $number);
        }

        return (string) $number;
    }

    private static function filterCustomFormats(string $joined, string $filter): string
    {
        $names = $joined === '' ? [] : explode(' ', $joined);
        if (str_starts_with($filter, '-')) {
            $exclude = explode(',', substr($filter, 1));
            $names = array_values(array_filter($names, static fn(string $name): bool => !in_array($name, $exclude, true)));
        } else {
            $include = explode(',', $filter);
            $names = array_values(array_filter($names, static fn(string $name): bool => in_array($name, $include, true)));
        }

        return implode(' ', $names);
    }

    /**
     * The text in capitals for a token in all capitals, and in lowercase for one in all lowercase.
     *
     * Sonarr gives each letter the one letter that stands for its other case, so `ß` stays as it is
     * rather than become `SS`, a sigma at the end of a word becomes `σ`, and the Turkish `İ` and `ı`,
     * whose other case depends on the language, stay. The JavaScript preview does the same.
     */
    private static function applyTokenCase(string $name, string $text): string
    {
        $letters = preg_replace('/[^A-Za-z]/', '', $name);
        if (!is_string($letters) || $letters === '') {
            return $text;
        }
        if (strtoupper($letters) === $letters) {
            return self::withCase($text, MB_CASE_UPPER_SIMPLE, 'ı');
        }
        if (strtolower($letters) === $letters) {
            return self::withCase($text, MB_CASE_LOWER_SIMPLE, 'İ');
        }

        return $text;
    }

    /**
     * The text in the case, with each `$kept` letter as it was.
     *
     * @param non-empty-string $kept
     */
    private static function withCase(string $text, int $case, string $kept): string
    {
        return implode($kept, array_map(
            static fn(string $part): string => mb_convert_case($part, $case, 'UTF-8'),
            explode($kept, $text),
        ));
    }

    /**
     * The text cut to the length a token names, from its end, or from its start for a negative length.
     *
     * Sonarr and Radarr cut a text only when it has more characters than the length, counted as
     * UTF-16 does, and then keep as many whole characters as fit in that many bytes of UTF-8 with the
     * three dots. A text of two-byte or three-byte letters so keeps fewer of them.
     */
    private static function truncate(string $input, int $maxLength): string
    {
        if ($input === '' || $maxLength === 0 || MountMapResolver::utf16Length($input) <= abs($maxLength)) {
            return $input;
        }
        $keep = max(0, abs($maxLength) - strlen('...'));
        if ($maxLength > 0) {
            return rtrim(mb_strcut($input, 0, $keep, 'UTF-8'), ' .') . '{ellipsis}';
        }
        $start = max(0, strlen($input) - $keep);
        while ($start < strlen($input) && (ord($input[$start]) & 0xC0) === 0x80) {
            $start++;
        }

        return '{ellipsis}' . ltrim(substr($input, $start), ' .');
    }

    /**
     * The joined titles of a file of two or more episodes, or the title of one, in at most
     * `$maxLength` bytes, as Sonarr shortens them: the first and the last title around an ellipsis,
     * else the first title before one, else as much of the first title as fits. Sonarr reads no
     * negative length here.
     */
    private static function truncateTitles(string $joined, string $first, string $last, int $maxLength): string
    {
        if ($maxLength <= 0 || strlen($joined) <= $maxLength) {
            return $joined;
        }
        $room = $maxLength - strlen('...');
        if ($first !== $last && strlen($first) + strlen($last) <= $room) {
            return rtrim($first, ' .') . '{ellipsis}' . $last;
        }
        if ($first !== $last && strlen($first) <= $room) {
            return rtrim($first, ' .') . '{ellipsis}';
        }

        return rtrim(mb_strcut($first, 0, max(0, $room), 'UTF-8'), ' .') . '{ellipsis}';
    }

    /**
     * A title made safe for a file name the way Sonarr cleans its title tokens: a colon becomes
     * a dash, a slash a plus, a question mark an exclamation mark, and quotes and angle
     * brackets go.
     */
    public static function cleanFileName(string $name): string
    {
        $name = str_replace(': ', ' - ', $name);
        $name = str_replace(':', '-', $name);
        $name = str_replace(['\\', '/', '<', '>', '?', '*', '|', '"'], ['+', '+', '', '', '!', '-', '', ''], $name);

        return rtrim(ltrim($name, ' .'), ' ');
    }
}
