<?php

declare(strict_types=1);

namespace PresetSite\Drawer;

use App\Core\AppVersion;
use App\Core\Utils\Json;
use App\Library\TitleTags\TagSets\TagSetFile;
use App\Library\TitleTags\TagSets\TagSetFileReader;
use App\MediaTable\Presets\PresetFile;
use App\MediaTable\Presets\PresetFileReader;
use App\MediaTable\Presets\PresetMaker;
use PresetSite\Catalog\Kind;
use PresetSite\Catalog\Preset;
use PresetSite\Drawings\DrawMode;
use PresetSite\Preview\PresetFacts;
use PresetSite\Preview\PreviewFrames;

/**
 * Reads a stranger's preset as Tabularr's own Import does, checks it, and draws it.
 *
 * It runs on the host in a process of its own, which holds no password and opens no database but the
 * invented library, read only. The text reaches Tabularr's classes through `PresetFileReader` alone, or
 * `TagSetFileReader` for a tag set, and what is drawn is the config that keeps.
 *
 * @phpstan-import-type RuleArray from Preset
 * @phpstan-import-type ColumnArray from Preset
 * @phpstan-type DrawnArray array{kind: string, name: string, json: string, made_with: string, facts: array{matches: int|null, marks: int, empty: list<string>, said_by: string, said_license: string, columns: list<ColumnArray>, rules: list<RuleArray>, fields: list<string>}, drawings: array<string, string>, notes: list<string>}
 */
final readonly class Drawer
{
    /** How many problems are named at once. */
    private const int MOST_PROBLEMS = 12;

    /** Why a tag set is not taken by a release of the app before tag sets. */
    public const string NO_TAG_SETS = 'Tag sets come with a later release of Tabularr than the one this website draws with.';

    public function __construct(
        private PresetFileReader $reader,
        private SiteRules $rules,
        private PreviewFrames $frames,
        private PresetFacts $facts,
    ) {}

    /**
     * What a preset is and how it looks, or why it is not taken.
     *
     * @param DrawMode $mode Whether a part Import leaves out is a problem, or is named beside the rest.
     *
     * @return array{problems: list<string>}|array{preset: DrawnArray}
     */
    public function draw(string $json, DrawMode $mode = DrawMode::Whole): array
    {
        // The site's own name of the kind, because a release before tag sets has no class that names it.
        if (self::kindOf($json) === Kind::TagSet->value) {
            return $this->drawTagSet($json);
        }
        $read = $this->reader->read($json);
        if ($read->isFailure()) {
            return ['problems' => [$read->getMessage()]];
        }
        $preset   = $read->getValue();
        $notes    = $mode === DrawMode::Whole ? $preset->notes : [];
        $problems = array_slice(array_values(array_unique([...$notes, ...$this->rules->problems($preset)])), 0, self::MOST_PROBLEMS);
        if ($problems !== []) {
            return ['problems' => $problems];
        }
        $kind  = Kind::from($preset->kind);
        $drawn = $this->frames->draw($kind, $preset->config);
        $file  = PresetFile::of($preset->kind, $preset->name, $preset->config, $preset->maker->version ?? AppVersion::VERSION);
        if ($preset->maker === null) {
            unset($file[PresetMaker::KEY]);
        }

        return ['preset' => [
            'kind'      => $preset->kind,
            'name'      => $preset->name,
            'json'      => json_encode($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
            'made_with' => ucfirst($preset->maker?->label() ?? ''),
            'facts'     => ['matches' => $drawn['matches'], 'marks' => $drawn['marks'], 'empty' => $drawn['empty'], 'said_by' => $preset->source->author ?? '', 'said_license' => $preset->source->license ?? ''] + $this->facts->of($kind, $preset->config),
            'drawings'  => $drawn['drawings'],
            'notes'     => $preset->notes,
        ]];
    }

    /**
     * A tag set, which is whole or refused, so no part of it is ever left out.
     *
     * @return array{problems: list<string>}|array{preset: DrawnArray}
     */
    private function drawTagSet(string $json): array
    {
        if (!$this->frames->drawsTagSets() || !class_exists(TagSetFileReader::class)) {
            return ['problems' => [self::NO_TAG_SETS]];
        }
        $read = (new TagSetFileReader())->read($json);
        if ($read->isFailure()) {
            return ['problems' => [$read->getMessage()]];
        }
        $set      = $read->getValue();
        $problems = array_slice(array_values(array_unique($this->rules->tagSetProblems($set))), 0, self::MOST_PROBLEMS);
        if ($problems !== []) {
            return ['problems' => $problems];
        }
        $drawn = $this->frames->drawTagSet($set);
        $file  = TagSetFile::of($set, $set->maker->version ?? AppVersion::VERSION);
        if ($set->maker === null) {
            unset($file[PresetMaker::KEY]);
        }

        return ['preset' => [
            'kind'      => TagSetFile::KIND,
            'name'      => $set->name,
            'json'      => json_encode($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
            'made_with' => ucfirst($set->maker?->label() ?? ''),
            'facts'     => ['matches' => $drawn['matches'], 'marks' => $drawn['marks'], 'empty' => $drawn['empty'], 'said_by' => $set->source->author ?? '', 'said_license' => $set->source->license ?? ''] + $this->facts->ofTagSet($set),
            'drawings'  => $drawn['drawings'],
            'notes'     => [],
        ]];
    }

    /** The `preset_type` a file names, read before any reader, or empty. */
    private static function kindOf(string $json): string
    {
        $file = Json::decodeValue(trim(Json::withoutBom($json)), $error);

        return is_array($file) && is_string($file['preset_type'] ?? null) ? $file['preset_type'] : '';
    }
}
