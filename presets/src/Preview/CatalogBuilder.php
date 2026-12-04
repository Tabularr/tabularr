<?php

declare(strict_types=1);

namespace PresetSite\Preview;

use App\Core\AppVersion;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TagSets\TagSet;
use App\Library\TitleTags\TagSets\TagSetFileReader;
use App\MediaTable\Presets\ImportedPreset;
use App\MediaTable\Presets\PresetFile;
use App\MediaTable\Presets\PresetFileReader;
use App\MediaTable\Presets\PresetMaker;
use App\Web\PresetPreview\PresetPreview;
use App\Web\PresetPreview\TagSetPreview;
use PresetSite\Catalog\Catalog;
use PresetSite\Catalog\Drawing;
use PresetSite\Catalog\Kind;
use PresetSite\Catalog\Preset;
use PresetSite\Catalog\Slug;
use RuntimeException;

/**
 * Prepares everything the preset website shows: the app's own templates with their drawings, and
 * the files the drawings load.
 *
 * @phpstan-import-type CatalogArray from Catalog
 * @phpstan-import-type PresetArray from Preset
 */
final readonly class CatalogBuilder
{
    public const string TEMPLATES = 'web/assets/templates';

    private PresetFacts $facts;

    /**
     * @param string $app   The folder of the app that draws, which holds `web/assets/`.
     * @param int    $files How many files the invented library holds.
     * @param TagSetPreview|null $tagSets What draws a tag set, or null when the app that draws ships none.
     */
    public function __construct(
        private string $app,
        private PresetPreview $preview,
        private RuleWords $words,
        private PresetFileReader $reader,
        public int $files,
        private ?TagSetPreview $tagSets = null,
    ) {
        $this->facts = new PresetFacts($words);
    }

    public function preview(): PresetPreview
    {
        return $this->preview;
    }

    /**
     * A preset file as the app's Import reads it, which is what a preview draws. The failure's
     * message and the preset's notes are the words the app says.
     *
     * @return Result<ImportedPreset>
     */
    public function read(string $json): Result
    {
        return $this->reader->read($json);
    }

    /**
     * A tag set file as the app's Import reads it, which is what its preview draws.
     *
     * @return Result<TagSet>
     */
    public function readTagSet(string $json): Result
    {
        return (new TagSetFileReader())->read($json);
    }

    /** What draws a tag set, or null when the app that draws ships none. */
    public function tagSetPreview(): ?TagSetPreview
    {
        return $this->tagSets;
    }

    /**
     * A tag set template as its file reads, made with the version given.
     *
     * @param array{kind: Kind, id: string, name: string, category: string, description: string, keywords: list<string>, config: array<int|string, mixed>} $template
     * @return Result<TagSet>
     */
    public function tagSetOf(array $template, string $madeWith = AppVersion::UNSTAMPED): Result
    {
        return $this->readTagSet(self::json($template, $madeWith));
    }

    /**
     * Every template of the app, by kind and the name of its file. Tag sets are left out when the
     * app that draws ships none.
     *
     * @return list<array{kind: Kind, id: string, name: string, category: string, description: string, keywords: list<string>, config: array<int|string, mixed>}>
     */
    public function templates(): array
    {
        $templates = [];
        foreach (Kind::cases() as $kind) {
            if ($kind === Kind::TagSet && $this->tagSets === null) {
                continue;
            }
            foreach (glob($this->app . '/' . self::TEMPLATES . '/' . $kind->value . '/*.json') ?: [] as $file) {
                $data = Cast::toStringKeyedArray(json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR));
                $templates[] = [
                    'kind'        => $kind,
                    'id'          => basename($file, '.json'),
                    'name'        => Cast::toString($data['name'] ?? ''),
                    'category'    => Cast::toString($data['category'] ?? ''),
                    'description' => Cast::toString($data['description'] ?? ''),
                    'keywords'    => Cast::toStringList($data['keywords'] ?? []),
                    'config'      => is_array($data['config'] ?? null) ? $data['config'] : [],
                ];
            }
        }
        usort($templates, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['kind']->value, $b['kind']->value));

        return $templates;
    }

    /**
     * The site's data and its drawings.
     *
     * @param string       $version  The version of Tabularr that draws. One that is no release's is a
     *                               development build, which the files are then made with.
     * @param string       $assets   The address the drawings load their files from.
     * @param list<string> $sections The documentation sections of tabularr.com that hold a page.
     * @return array{data: CatalogArray, drawings: array<string, string>} The drawings by their file's name.
     */
    public function build(string $version, string $assets, array $sections): array
    {
        $frames   = new PreviewFrames($this->preview, $this->words, $assets, $this->tagSets);
        $presets  = [];
        $drawings = [];
        foreach ($this->templates() as $template) {
            $id    = substr(hash('sha256', $template['kind']->value . '/' . $template['id']), 0, 8);
            $json  = self::json($template, PresetMaker::fromFile($version)->version ?? AppVersion::UNSTAMPED);
            if ($template['kind'] === Kind::TagSet) {
                $set = $this->readTagSet($json);
                if ($set->isFailure()) {
                    throw new RuntimeException("{$template['name']} cannot be imported. {$set->getMessage()}");
                }
                $drawn = $frames->drawTagSet($set->getValue());
                foreach ($drawn['drawings'] as $name => $html) {
                    $drawings[Drawing::from($name)->fileName($id)] = $html;
                }
                if (isset($presets[$id])) {
                    throw new RuntimeException("Two presets have the id {$id}.");
                }
                $presets[$id] = $this->entry($id, $template, $json, ucfirst($set->getValue()->maker?->label() ?? ''), $this->facts->ofTagSet($set->getValue()), $drawn);
                continue;
            }
            $read  = $this->read($json);
            if ($read->isFailure()) {
                throw new RuntimeException("{$template['name']} cannot be imported. {$read->getMessage()}");
            }
            $preset = $read->getValue();
            if ($preset->notes !== []) {
                throw new RuntimeException("{$template['name']} loses a part when it is imported. {$preset->notes[0]}");
            }
            $drawn = $frames->draw($template['kind'], $preset->config);
            foreach ($drawn['drawings'] as $name => $html) {
                $drawings[Drawing::from($name)->fileName($id)] = $html;
            }
            if (isset($presets[$id])) {
                throw new RuntimeException("Two presets have the id {$id}.");
            }
            $presets[$id] = $this->preset($id, $template, $preset, $json, $drawn);
        }

        return self::printed(['data' => ['version' => $version, 'files' => $this->files, 'assets' => $assets, 'sections' => $sections, 'presets' => array_values($presets)], 'drawings' => $drawings]);
    }

    /**
     * A catalog drawn with `Catalog::ASSETS_MARK` for the folder of the previews' files, placed in the
     * folder the build names once it has written those files from what the drawings use.
     *
     * @param array{data: CatalogArray, drawings: array<string, string>} $built
     * @return array{data: CatalogArray, drawings: array<string, string>}
     */
    public static function placed(array $built, string $assets): array
    {
        $built['data']['assets'] = $assets;
        $built['drawings']       = array_map(static fn(string $html): string => str_replace(Catalog::ASSETS_MARK, $assets, $html), $built['drawings']);

        return self::printed($built);
    }

    /**
     * Each preset with the fingerprint of its drawings, which their addresses carry.
     *
     * @param array{data: CatalogArray, drawings: array<string, string>} $built
     * @return array{data: CatalogArray, drawings: array<string, string>}
     */
    private static function printed(array $built): array
    {
        foreach ($built['data']['presets'] as $position => $preset) {
            $bytes = '';
            foreach (Drawing::cases() as $drawing) {
                $bytes .= $drawing->value . "
" . ($built['drawings'][$drawing->fileName($preset['id'])] ?? '') . "
";
            }
            $built['data']['presets'][$position]['print'] = substr(hash('sha256', $bytes), 0, 10);
        }

        return $built;
    }

    /**
     * @param array{kind: Kind, id: string, name: string, category: string, description: string, keywords: list<string>, config: array<int|string, mixed>} $template
     * @param array{drawings: array<string, string>, matches: int|null, marks: int, empty: list<string>} $drawn
     * @return PresetArray
     */
    private function preset(string $id, array $template, ImportedPreset $preset, string $json, array $drawn): array
    {
        return $this->entry($id, $template, $json, ucfirst($preset->maker?->label() ?? ''), $this->facts->of($template['kind'], $preset->config), $drawn);
    }

    /**
     * @param array{kind: Kind, id: string, name: string, category: string, description: string, keywords: list<string>, config: array<int|string, mixed>} $template
     * @param array{columns: list<array{label: string, group: string}>, rules: list<array{field: string, operator: string, values: string, join: string}>, fields: list<string>} $facts
     * @param array{drawings: array<string, string>, matches: int|null, marks: int, empty: list<string>} $drawn
     * @return PresetArray
     */
    private function entry(string $id, array $template, string $json, string $madeWith, array $facts, array $drawn): array
    {
        $kind = $template['kind'];
        $slug = Slug::of($template['name']);

        return [
            'id'          => $id,
            'slug'        => $slug,
            'kind'        => $kind->value,
            'name'        => $template['name'],
            'category'    => $template['category'],
            'description' => $template['description'],
            'file'        => $kind->fileName($slug),
            'json'        => $json,
            'made_with'   => $madeWith,
            'search'      => strtolower(implode("\n", array_unique([$template['name'], $template['category'], $template['description'], $kind->label(), ...$template['keywords'], ...$facts['fields']]))),
            'matches'     => $drawn['matches'],
            'marks'       => $drawn['marks'],
            'rules'       => $facts['rules'],
            'columns'     => $facts['columns'],
            'empty'       => $drawn['empty'],
        ];
    }

    /**
     * The file of a template, as the app's own Export writes it.
     *
     * @param array{kind: Kind, name: string, config: array<int|string, mixed>, ...} $template
     * @param string $madeWith The version of Tabularr the template comes with.
     */
    private static function json(array $template, string $madeWith): string
    {
        if ($template['kind'] === Kind::TagSet) {
            $file = IncludedTagSets::fileOf(['version' => 1, 'preset_type' => $template['kind']->value, 'name' => $template['name'], 'config' => $template['config']], $madeWith);

            return Json::encodeValue($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        }
        $file = PresetFile::of($template['kind']->value, $template['name'], $template['config'], $madeWith);

        return json_encode($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }
}
