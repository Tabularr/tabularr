<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

use App\Config\SettingsRegistry;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ImportLimit;
use App\Core\Utils\Json;
use App\Core\Utils\UnicodeLower;
use App\Core\Utils\VisibleText;
use App\Library\TitleTags\TitleTagFileScope;
use App\Library\TitleTags\TitleTagRuleConditionValidator;
use App\Library\TitleTags\TitleTagRuleService;
use App\Library\TitleTags\TitleTagService;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Presets\LibraryRuleReferences;
use App\MediaTable\Presets\PresetLimits;
use App\MediaTable\Presets\PresetMaker;
use App\MediaTable\Presets\PresetNote;
use App\MediaTable\Presets\PresetSource;

/**
 * Reads a tag set file, whoever wrote it, for Import on the Title Tags page, Import from File, and
 * the preset website.
 *
 * A set is whole or refused. A part the format does not have is refused by name, and so is one
 * that carries a connection, a link, a send, a safety policy, a switch that is on, or anything that
 * names a library, because a set goes from one person's library to another's.
 */
final readonly class TagSetFileReader
{
    /** The most groups, tags, and rules of one set. */
    public const int MOST_GROUPS = 50;
    public const int MOST_TAGS = 200;
    public const int MOST_RULES = 100;

    /** The most characters of a set's name, and of a rule's description. A tag's description takes what the app takes. */
    public const int NAME_LENGTH = 100;
    public const int DESCRIPTION_LENGTH = 300;

    /** The most characters of a rule's name, as a rule's save takes it. */
    public const int RULE_NAME_LENGTH = 120;

    /** A key that names a group or a tag inside the set. */
    private const string KEY_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';
    private const int KEY_LENGTH = 60;

    private const array FILE_KEYS = ['version', PresetMaker::KEY, 'preset_type', 'name', 'config', PresetSource::KEY];
    private const array CONFIG_KEYS = ['groups', 'tags', 'rules'];
    private const array GROUP_KEYS = ['key', 'name', 'color', 'icon'];
    private const array TAG_KEYS = ['key', 'label', 'description', 'color', 'icon', 'group', 'follow_group_color', 'follow_group_icon', 'media_panel'];
    private const array RULE_KEYS = ['name', 'description', 'tags', 'assignment_mode', 'file_match_mode', 'file_extensions', 'conditions'];
    private const array CONDITION_KEYS = ['id', 'source', 'field', 'operator', 'values', 'enabled', 'connector', 'track'];

    /**
     * What a set never carries, by the keys that would carry it. A part that holds one is refused with
     * the reason, wherever it stands in the file.
     */
    private const array FORBIDDEN = [
        'A tag set never carries a connection.' => ['connections', 'connection', 'connection_key', 'connection_id', 'connection_type', 'config_key', 'tag_sync_connections', 'sync', 'sync_settings'],
        'A tag set never carries a link to a connection.' => ['links', 'link', 'tag_mappings', 'mappings', 'mapping', 'remote_key', 'remote_name', 'direction', 'former_links', 'tag_former_links', 'tag_remote_skips', 'skips', 'remote_tags'],
        'A tag set never sends to a connection.' => ['sends', 'send', 'send_to', 'sends_to', 'push', 'pushes', 'owed_pushes', 'tag_mapping_titles'],
        'A tag set never carries a safety policy.' => ['policies', 'policy', 'safety_policies', 'safety_policy', 'kind', 'protect_destructive', 'block_mutation', 'require_dry_run', 'tag_definitions'],
        'Every rule of a tag set arrives turned off.' => ['enabled'],
        'A tag set never names a library.' => ['libraries', 'library', 'library_id', 'library_key', 'keys', 'by', 'paths', 'root_folder', 'exclusions', 'tag_definition_titles', 'titles', 'media_title_tags'],
    ];

    /** A value that starts where a folder of a disk, a share, or a home starts. */
    private const string FOLDER = '#^(?:[A-Za-z]:[\\\\/]|\\\\\\\\|~[\\\\/]|/)#';

    /** A value that holds a drive's or a share's folder anywhere in it. */
    private const string FOLDER_ANYWHERE = '#(?:^|[^A-Za-z])[A-Za-z]:\\\\|\\\\\\\\[^\\\\]+\\\\#';

    /** The operators that match a value anywhere in a path rather than at its start. */
    private const array UNANCHORED = ['contains', 'not_contains', 'ends_with', 'not_ends_with'];

    public function __construct(
        private TitleTagRuleConditionValidator $validator = new TitleTagRuleConditionValidator(),
    ) {}

    /** @return Result<TagSet> */
    public function read(string $json): Result
    {
        // A browser sends each line end of a form's text as CRLF, so the set is measured with LF
        // line ends, the size the Import from File dialog measured it at.
        $tooLarge = TagSetFile::tooLarge(ImportLimit::bytesOf($json));
        if ($tooLarge !== null) {
            return self::failure($tooLarge);
        }
        $file = RequestJson::decodeValue(trim(Json::withoutBom($json)), $jsonError);
        if ($jsonError !== null) {
            return self::failure('The tag set could not be read. Its text is not valid JSON.');
        }
        if (!is_array($file) || ($file['preset_type'] ?? null) !== TagSetFile::KIND) {
            return self::failure('This file is not a tag set.');
        }
        $maker = PresetMaker::fromFile($file[PresetMaker::KEY] ?? null);
        $read = $this->readFile($file, $maker);
        if ($read instanceof TagSetProblem) {
            return self::failure(($maker !== null && $maker->isLater() ? $maker->sentence() . ' ' : '') . $read->message);
        }

        return Result::successWithObject($read, 'Read a tag set file.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @param array<array-key, mixed> $file */
    private function readFile(array $file, ?PresetMaker $maker): TagSet|TagSetProblem
    {
        $version = $file['version'] ?? null;
        if (!is_int($version) || $version < 1) {
            return new TagSetProblem(PresetNote::notAVersion($version, 'a tag set'));
        }
        if ($version > TagSetFile::VERSION) {
            return new TagSetProblem('The tag set is in format ' . $version . ', and this version reads up to format ' . TagSetFile::VERSION . '.');
        }
        $problem = self::keys($file, self::FILE_KEYS, 'The file');
        if ($problem !== null) {
            return $problem;
        }
        $name = self::text($file['name'] ?? null, 'The tag set', self::NAME_LENGTH);
        if ($name instanceof TagSetProblem) {
            return $name;
        }
        if ($name === '') {
            return new TagSetProblem('The tag set has no name.');
        }
        $config = $file['config'] ?? null;
        if (!is_array($config)) {
            return new TagSetProblem('This file is not a tag set.');
        }
        $problem = self::keys($config, self::CONFIG_KEYS, 'The set');
        if ($problem !== null) {
            return $problem;
        }
        $groups = self::groups($config['groups'] ?? []);
        if ($groups instanceof TagSetProblem) {
            return $groups;
        }
        $tags = self::tags($config['tags'] ?? null, $groups);
        if ($tags instanceof TagSetProblem) {
            return $tags;
        }
        $rules = $this->rules($config['rules'] ?? [], $tags);
        if ($rules instanceof TagSetProblem) {
            return $rules;
        }

        return new TagSet($name, $groups, $tags, $rules, $maker, PresetSource::claimed($file[PresetSource::KEY] ?? null));
    }

    /** @return list<TagSetGroup>|TagSetProblem */
    private static function groups(mixed $value): array|TagSetProblem
    {
        $rows = self::parts($value, 'The groups', self::MOST_GROUPS);
        if ($rows instanceof TagSetProblem) {
            return $rows;
        }
        $groups = [];
        $keys = [];
        $names = [];
        foreach ($rows as $position => $row) {
            $group = self::group($row, 'Group ' . ($position + 1), $keys, $names);
            if ($group instanceof TagSetProblem) {
                return $group;
            }
            $groups[] = $group;
        }

        return $groups;
    }

    /**
     * @param array<array-key, mixed> $row
     * @param array<string, int> $keys
     * @param array<string, int> $names
     */
    private static function group(array $row, string $where, array &$keys, array &$names): TagSetGroup|TagSetProblem
    {
        $problem = self::keys($row, self::GROUP_KEYS, $where);
        $key = self::key($row['key'] ?? null, $where);
        $name = self::text($row['name'] ?? null, $where, SettingsRegistry::TITLE_TAG_GROUP_NAME_MAX_LENGTH);
        $color = self::color($row['color'] ?? null, $where);
        $icon = self::icon($row['icon'] ?? null, $where);
        foreach ([$problem, $key, $name, $color, $icon] as $part) {
            if ($part instanceof TagSetProblem) {
                return $part;
            }
        }
        if (!is_string($key) || !is_string($name) || $name === '') {
            return new TagSetProblem($where . ' has no name.');
        }
        $problem = self::once($keys, $key, $where, 'key', 'group') ?? self::once($names, UnicodeLower::lower($name), $where, 'name', 'group');

        return $problem ?? new TagSetGroup($key, $name, is_string($color) ? $color : null, is_string($icon) ? $icon : null);
    }

    /**
     * @param list<TagSetGroup> $groups
     * @return list<TagSetTag>|TagSetProblem
     */
    private static function tags(mixed $value, array $groups): array|TagSetProblem
    {
        $rows = self::parts($value, 'The tags', self::MOST_TAGS);
        if ($rows instanceof TagSetProblem) {
            return $rows;
        }
        if ($rows === []) {
            return new TagSetProblem('The tag set holds no tags.');
        }
        $groupKeys = array_map(static fn(TagSetGroup $group): string => $group->key, $groups);
        $tags = [];
        $keys = [];
        $labels = [];
        foreach ($rows as $position => $row) {
            $tag = self::tag($row, 'Tag ' . ($position + 1), $groupKeys, $keys, $labels);
            if ($tag instanceof TagSetProblem) {
                return $tag;
            }
            $tags[] = $tag;
        }

        return $tags;
    }

    /**
     * @param array<array-key, mixed> $row
     * @param list<string> $groupKeys
     * @param array<string, int> $keys
     * @param array<string, int> $labels
     */
    private static function tag(array $row, string $where, array $groupKeys, array &$keys, array &$labels): TagSetTag|TagSetProblem
    {
        $problem = self::keys($row, self::TAG_KEYS, $where);
        $key = self::key($row['key'] ?? null, $where);
        $label = self::text($row['label'] ?? null, $where, SettingsRegistry::TITLE_TAG_LABEL_MAX_LENGTH);
        $group = self::text($row['group'] ?? '', $where, self::KEY_LENGTH);
        $description = self::text($row['description'] ?? '', $where, TitleTagService::DESCRIPTION_MAX_LENGTH);
        $color = self::color($row['color'] ?? null, $where);
        $icon = self::icon($row['icon'] ?? null, $where);
        $flags = self::flags($row, ['follow_group_color' => false, 'follow_group_icon' => false, 'media_panel' => true], $where);
        foreach ([$problem, $key, $label, $group, $description, $color, $icon, $flags] as $part) {
            if ($part instanceof TagSetProblem) {
                return $part;
            }
        }
        if (!is_string($key) || !is_string($label) || !is_string($group) || !is_string($description) || !is_array($flags)) {
            return new TagSetProblem($where . ' cannot be read.');
        }
        $problem = match (true) {
            $label === '' => new TagSetProblem($where . ' has no label.'),
            $group !== '' && !in_array($group, $groupKeys, true) => new TagSetProblem($where . ' is in the group ' . PresetNote::quote($group) . ', which the set does not hold.'),
            default => self::once($keys, $key, $where, 'key', 'tag') ?? self::once($labels, TitleTagService::normalizeLabel($label), $where, 'label', 'tag'),
        };

        return $problem ?? new TagSetTag(
            $key,
            $label,
            $description,
            is_string($color) ? $color : null,
            is_string($icon) ? $icon : null,
            $group === '' ? null : $group,
            $flags['follow_group_color'],
            $flags['follow_group_icon'],
            $flags['media_panel'],
        );
    }

    /**
     * @param list<TagSetTag> $tags
     * @return list<TagSetRule>|TagSetProblem
     */
    private function rules(mixed $value, array $tags): array|TagSetProblem
    {
        $rows = self::parts($value, 'The rules', self::MOST_RULES);
        if ($rows instanceof TagSetProblem) {
            return $rows;
        }
        $tagKeys = array_map(static fn(TagSetTag $tag): string => $tag->key, $tags);
        $rules = [];
        $names = [];
        foreach ($rows as $position => $row) {
            $rule = $this->rule($row, 'Rule ' . ($position + 1), $tagKeys, $names);
            if ($rule instanceof TagSetProblem) {
                return $rule;
            }
            $rules[] = $rule;
        }

        return $rules;
    }

    /**
     * @param array<array-key, mixed> $row
     * @param list<string> $tagKeys
     * @param array<string, int> $names
     */
    private function rule(array $row, string $where, array $tagKeys, array &$names): TagSetRule|TagSetProblem
    {
        $problem = self::keys($row, self::RULE_KEYS, $where);
        $name = self::text($row['name'] ?? null, $where, self::RULE_NAME_LENGTH);
        $description = self::text($row['description'] ?? '', $where, self::DESCRIPTION_LENGTH);
        foreach ([$problem, $name, $description] as $part) {
            if ($part instanceof TagSetProblem) {
                return $part;
            }
        }
        if (!is_string($name) || !is_string($description) || $name === '') {
            return new TagSetProblem($where . ' has no name.');
        }
        $given = self::given($row['tags'] ?? [], $tagKeys, $where);
        if ($given instanceof TagSetProblem) {
            return $given;
        }
        $conditions = $this->conditions($row['conditions'] ?? null, $where);
        if ($conditions instanceof TagSetProblem) {
            return $conditions;
        }
        $assignment = $row['assignment_mode'] ?? null;
        $fileMatch = $row['file_match_mode'] ?? null;
        if (!is_string($assignment) || !in_array($assignment, TitleTagRuleService::ASSIGNMENT_MODES, true)) {
            return new TagSetProblem($where . ' has an assignment Tabularr does not have.');
        }
        if (!is_string($fileMatch) || !in_array($fileMatch, TitleTagRuleService::FILE_MATCH_MODES, true)) {
            return new TagSetProblem($where . ' has a file match Tabularr does not have.');
        }
        // A set written before rules had file extensions has none, so its rule looks at every file.
        // The groups are those of the install the set comes from, so only their spelling is read here.
        $extensions = $row['file_extensions'] ?? TitleTagFileScope::EVERY_FILE;
        if (!is_string($extensions) || mb_strlen($extensions) > self::DESCRIPTION_LENGTH) {
            return new TagSetProblem($where . '’s file extensions are not a line of text.');
        }
        $extensionProblem = TitleTagFileScope::problem($extensions, null);
        if ($extensionProblem !== null) {
            return new TagSetProblem($where . ': ' . $extensionProblem);
        }

        return self::once($names, UnicodeLower::lower($name), $where, 'name', 'rule')
            ?? new TagSetRule($name, $description, $given, $assignment, $fileMatch, $conditions, TitleTagFileScope::normalize($extensions));
    }

    /**
     * The keys of the set's tags a rule gives, each once.
     *
     * @param list<string> $tagKeys
     * @return list<string>|TagSetProblem
     */
    private static function given(mixed $value, array $tagKeys, string $where): array|TagSetProblem
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > self::MOST_TAGS) {
            return new TagSetProblem($where . '’s tags are not a list.');
        }
        $given = [];
        foreach ($value as $key) {
            $key = is_string($key) ? $key : '';
            if (!in_array($key, $tagKeys, true)) {
                return new TagSetProblem($where . ' gives the tag ' . PresetNote::quote($key) . ', which the set does not hold.');
            }
            $given[$key] = true;
        }

        return $given === [] ? new TagSetProblem($where . ' gives no tag.') : array_map(strval(...), array_keys($given));
    }

    /** @return list<array<string, mixed>>|TagSetProblem */
    private function conditions(mixed $value, string $where): array|TagSetProblem
    {
        $rows = self::parts($value, $where . '’s conditions', PresetLimits::FILTER_RULES);
        if ($rows instanceof TagSetProblem) {
            return $rows;
        }
        if ($rows === []) {
            return new TagSetProblem($where . ' has no conditions.');
        }
        $conditions = [];
        foreach ($rows as $position => $condition) {
            $at = $where . ', condition ' . ($position + 1);
            $problem = self::local($condition, $at) ?? self::keys($condition, self::CONDITION_KEYS, $at);
            if ($problem !== null) {
                return $problem;
            }
            $conditions[] = Cast::toStringKeyedArray($condition);
        }
        $valid = $this->validator->validateStored($conditions);
        if ($valid->isFailure()) {
            return new TagSetProblem($where . ': ' . ReaderMessage::of($valid));
        }

        return $conditions;
    }

    /**
     * Why a condition reads what only the library it came from has: a library, one item of an app,
     * the tags here, or a folder.
     *
     * @param array<array-key, mixed> $condition
     */
    private static function local(array $condition, string $where): ?TagSetProblem
    {
        $source = Cast::toString($condition['source'] ?? '');
        $field = Cast::toString($condition['field'] ?? '');
        $meta = MediaTableMetadata::filterFields()[$source . '.' . $field] ?? [];
        $label = Cast::toString($meta['label'] ?? $field);
        if (LibraryRuleReferences::isLibraryField($source, $field)) {
            return new TagSetProblem($where . ' reads ' . $label . '. A tag set never names a library.');
        }
        if ($field === 'remote_id' || str_ends_with($field, '_remote_id')) {
            return new TagSetProblem($where . ' reads ' . $label . ', which names one item of a connection. A tag set never names a library.');
        }
        if (($meta['lookup_type'] ?? '') === 'title_tags') {
            return new TagSetProblem($where . ' reads the title tags. A rule of a tag set reads what a title and its files are, never the tags of the library it came from.');
        }
        $anchored = !in_array(Cast::toString($condition['operator'] ?? ''), self::UNANCHORED, true);
        $values = $condition['values'] ?? [];
        foreach (is_array($values) ? $values : [$values] as $value) {
            $value = trim(Cast::toString($value));
            if (preg_match(self::FOLDER_ANYWHERE, $value) === 1 || ($anchored && preg_match(self::FOLDER, $value) === 1)) {
                return new TagSetProblem($where . ' holds the folder ' . PresetNote::quote($value) . '. A tag set never names a library.');
            }
        }

        return null;
    }

    /**
     * Why a part holds a key its place does not have, or null. A key that would carry what a set
     * never carries says so.
     *
     * @param array<array-key, mixed> $part
     * @param list<string> $known
     */
    private static function keys(array $part, array $known, string $where): ?TagSetProblem
    {
        foreach (array_keys($part) as $key) {
            if (in_array($key, $known, true)) {
                continue;
            }
            $key = (string) $key;
            $reason = array_find_key(self::FORBIDDEN, static fn(array $keys): bool => in_array(strtolower($key), $keys, true));

            return new TagSetProblem($where . ' holds ' . PresetNote::quote($key) . ($reason === null ? ', which a tag set does not have.' : '. ' . $reason));
        }

        return null;
    }

    /** @return list<array<array-key, mixed>>|TagSetProblem */
    private static function parts(mixed $value, string $what, int $most): array|TagSetProblem
    {
        if (!is_array($value) || !array_is_list($value)) {
            return new TagSetProblem($what . ' are not a list.');
        }
        if (count($value) > $most) {
            return new TagSetProblem($what . ' are more than ' . $most . '.');
        }
        $parts = [];
        foreach ($value as $part) {
            if (!is_array($part)) {
                return new TagSetProblem($what . ' are not a list.');
            }
            $parts[] = $part;
        }

        return $parts;
    }

    private static function key(mixed $value, string $where): string|TagSetProblem
    {
        return is_string($value) && strlen($value) <= self::KEY_LENGTH && preg_match(self::KEY_PATTERN, $value) === 1
            ? $value
            : new TagSetProblem($where . ' has no key of lowercase letters, digits, and dashes.');
    }

    /** A text without its ends, refused when it hides a character or is too long. */
    private static function text(mixed $value, string $where, int $most): string|TagSetProblem
    {
        if (!is_string($value)) {
            return new TagSetProblem($where . ' holds a text that is not one.');
        }
        if (VisibleText::hidesCharacters($value) || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return new TagSetProblem($where . ' holds a character that does not show.');
        }
        $value = trim($value);

        return mb_strlen($value) > $most ? new TagSetProblem($where . ' holds a text longer than ' . $most . ' characters.') : $value;
    }

    private static function color(mixed $value, string $where): string|TagSetProblem|null
    {
        $color = self::text($value ?? '', $where, 40);
        if ($color instanceof TagSetProblem) {
            return $color;
        }
        if ($color !== '' && !TitleTagService::isValidColor($color)) {
            return new TagSetProblem($where . ' has a color Tabularr does not take.');
        }

        return $color === '' ? null : $color;
    }

    private static function icon(mixed $value, string $where): string|TagSetProblem|null
    {
        $icon = self::text($value ?? '', $where, 64);
        if ($icon instanceof TagSetProblem) {
            return $icon;
        }
        $problem = TitleTagService::iconValidationError($icon);
        if ($problem !== null) {
            return new TagSetProblem($where . ': ' . $problem);
        }

        return $icon === '' ? null : $icon;
    }

    /**
     * The switches of a tag, each true or false, with their defaults when the file leaves one out.
     *
     * @param array<array-key, mixed> $row
     * @param array<string, bool> $defaults
     * @return array<string, bool>|TagSetProblem
     */
    private static function flags(array $row, array $defaults, string $where): array|TagSetProblem
    {
        $flags = [];
        foreach ($defaults as $key => $default) {
            $value = $row[$key] ?? $default;
            if (!is_bool($value)) {
                return new TagSetProblem($where . ' holds a switch that is not true or false.');
            }
            $flags[$key] = $value;
        }

        return $flags;
    }

    /** @param array<string, int> $seen */
    private static function once(array &$seen, string $value, string $where, string $what, string $noun): ?TagSetProblem
    {
        if (isset($seen[$value])) {
            return new TagSetProblem($where . ' has the ' . $what . ' of ' . $noun . ' ' . $seen[$value] . '.');
        }
        $seen[$value] = (int) substr($where, (int) strrpos($where, ' ') + 1);

        return null;
    }

    /** @return Result<never> */
    private static function failure(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
