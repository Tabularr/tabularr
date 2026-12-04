<?php

declare(strict_types=1);

namespace App\MediaTable\Presets;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use JsonSerializable;

/**
 * Typed model for a row in the ui_presets table.
 *
 * config_json is decoded into $config. Serializing to JSON keeps the shape the frontend
 * reads, with its is_system, is_hidden, description, columns, and rules keys. A filter preset's config is an object
 * holding its rules and its default Also Show mode.
 */
final readonly class UiPreset implements JsonSerializable
{
    /** The filter preset config key that holds the rule list. */
    public const string FILTER_RULES_KEY = 'rules';

    /** The filter preset config key that holds the default Also Show mode, as the URL names it. */
    public const string ADDITIONAL_FILES_KEY = 'additional_files';

    /** The version of the style preset config, in which a style lists its columns. */
    public const int STYLE_VERSION = 2;

    public function __construct(
        public int    $id,
        public string $type,
        public string $name,
        public bool   $isSystem,
        public bool   $isHidden,
        /** @var array<int|string, mixed> */
        public array  $config,
        public string $createdAt,
        public string $updatedAt,
        public ?PresetSource $source = null,
        public string $uid = '',
        /** What the preset does, in the words of whoever saved it, which its menus show under its name. */
        public string $description = '',
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     * @return Result<self>
     */
    public static function fromRow(array $row): Result
    {
        $problems = [];
        $config = RowCast::jsonToMap($row['config_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('ui_presets', 'config_json', RowCast::int($row['id'] ?? null), $problem, 'no preset configuration');
        }

        $model = new self(
            id       : RowCast::int($row['id'] ?? null),
            type     : RowCast::string($row['kind'] ?? null),
            name     : RowCast::string($row['name'] ?? null),
            isSystem : RowCast::bool($row['is_system'] ?? null),
            isHidden : RowCast::bool($row['is_hidden'] ?? null),
            config   : $config,
            createdAt: RowCast::string($row['created_at'] ?? null),
            updatedAt: RowCast::string($row['updated_at'] ?? null),
            source   : PresetSource::stored(RowCast::string($row['source_json'] ?? null)),
            uid      : RowCast::string($row['uid'] ?? null),
            description: RowCast::string($row['description'] ?? null),
        );
        return Result::successWithObject($model, implode(' ', $problems), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A filter preset's rules.
     *
     * @return array<int|string, mixed>
     */
    public function filterRules(): array
    {
        $rules = $this->config[self::FILTER_RULES_KEY] ?? [];

        return is_array($rules) ? $rules : [];
    }

    /** The Also Show mode a filter preset opens in. */
    public function additionalFiles(): AdditionalFiles
    {
        $value = $this->config[self::ADDITIONAL_FILES_KEY] ?? '';

        return AdditionalFiles::fromRequestValue(is_string($value) ? $value : '');
    }

    /**
     * Serializes to the JSON shape the frontend modules read.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $out = [
            'id'         => (string) $this->id,
            'type'       => $this->type,
            'name'       => $this->name,
            'is_system'  => $this->isSystem,
            'is_hidden'  => $this->isHidden,
            'description' => $this->description,
        ];

        if ($this->source !== null) {
            $out[PresetSource::KEY] = $this->source->toArray();
        }
        if ($this->type === 'column') {
            $out['columns'] = $this->config;
        } elseif ($this->type === 'style') {
            // The builder draws only what the check knows, and says what it changed.
            $checked = StylePresetCheck::forBuilder($this->config);
            $out['styles'] = $checked['styles'];
            if ($checked['notes'] !== []) {
                $out['notes'] = PresetNote::sentences($checked['notes']);
            }
        } elseif ($this->type === 'rename') {
            // Rename config is wrapped as {version, mode, rules, template}. Mode is
            // required after schema 80. A missing mode is left absent rather than
            // defaulted, so a row the migration did not stamp does not appear in either
            // preset list.
            $out['rules'] = $this->config['rules'] ?? [];
            if (array_key_exists('mode', $this->config)) {
                $out['mode'] = $this->config['mode'];
            }
            if (array_key_exists('template', $this->config)) {
                $out['template'] = $this->config['template'];
            }
        } elseif ($this->type === 'filter') {
            $out['rules'] = $this->filterRules();
            $out['additional_files'] = $this->additionalFiles()->value;
        } else {
            $out['rules'] = $this->config;
        }

        return $out;
    }
}
