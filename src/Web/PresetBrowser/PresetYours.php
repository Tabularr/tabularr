<?php

declare(strict_types=1);

namespace App\Web\PresetBrowser;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TagSets\TagSetFile;
use App\Library\TitleTags\TagSets\TagSetFileReader;
use App\MediaTable\Presets\StylePresetRepository;
use App\MediaTable\Presets\UiPreset;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Services\ActiveStylePresets;
use App\Web\Services\OnlinePresetBrowser;
use App\Web\Services\StyleEvaluator;
use App\Web\Services\StyleEvaluatorFactory;

/**
 * Your Library in a preset's details: the preset, from the app or the kept list, drawn over the
 * person's own library when they ask. It sends nothing to the preset website.
 */
final readonly class PresetYours
{
    public function __construct(
        private PresetTemplateRepository $templates,
        private OnlinePresetBrowser $online,
        private LibraryPresetPreview $library,
        private LibraryTagSetPreview $tagSetLibrary,
        private IncludedTagSets $tagSets,
        private StylePresetRepository $stylePresets,
        private StyleEvaluatorFactory $styleEvaluators,
    ) {}

    /**
     * How many of the person's titles each rule of a tag set would tag.
     *
     * @param string $drawId The page's ID of the drawing, so a newer drawing of the same page takes the turn from it.
     * @return Result<array{total: int, rules: list<array{name: string, found: int, titles: list<string>}>, milliseconds: int}>
     */
    public function tagSet(string $origin, string $id, int $now, string $drawId = ''): Result
    {
        if ($origin === 'online') {
            $listed = $this->online->listed(TagSetFile::KIND, $id, $now);
            if ($listed->isFailure()) {
                return $listed;
            }
            $file = $listed->getValue()->file;
            if ($file === '') {
                return Result::invalidArgumentFailure('Open the tag set first, so its text is read.')->withCategory(LogCategory::forClass(self::class));
            }
            $read = (new TagSetFileReader())->read($file);
            if ($read->isFailure()) {
                return $read;
            }

            return $this->tagSetLibrary->draw($read->getValue(), $drawId);
        }
        $found = $this->tagSets->find($id);
        if ($found->isFailure()) {
            return $found;
        }
        $set = $found->getValue();

        return $set === null
            ? Result::invalidArgumentFailure('That tag set no longer comes with Tabularr.')->withCategory(LogCategory::forClass(self::class))
            : $this->tagSetLibrary->draw($set['set'], $drawId);
    }

    /**
     * A preset drawn over the person's own library. A person's preset is read from the kept list, or
     * from the website's answer an older list asked for, and never asked for again here.
     *
     * A column or filter preset is drawn with the style presets the person's Media page has on,
     * which `$styleIds` names as the Styles menu sends them, so the drawing looks as their table
     * would. A style preset is drawn with its own styles alone.
     *
     * @param string $drawId The page's ID of the drawing, which drops it when the page moves on.
     * @param list<string> $styleIds
     * @return Result<array{found: int, total: int, table_html: string, milliseconds: int, more: bool}>
     */
    public function yours(string $kind, string $origin, string $id, int $now, string $drawId = '', array $styleIds = []): Result
    {
        $config = $origin === 'online' ? $this->onlineConfig($kind, $id, $now) : $this->includedConfig($kind, $id);
        if ($config->isFailure()) {
            return $config;
        }

        return $this->library->draw($kind, $config->getValue(), $drawId, $kind === 'style' ? null : $this->pageStyles($styleIds));
    }

    /**
     * The evaluator of the style presets the ids name, or null when they name none.
     *
     * @param list<string> $styleIds
     */
    private function pageStyles(array $styleIds): ?StyleEvaluator
    {
        if ($styleIds === []) {
            return null;
        }
        $state = $this->stylePresets->getStylePresets();
        if ($state->isFailure()) {
            return null;
        }
        /** @var array{presets?: list<UiPreset>} $presets */
        $presets = $state->getValue();
        $active = ActiveStylePresets::of($presets['presets'] ?? [], $styleIds);

        return $active === [] ? null : $this->styleEvaluators->create($active);
    }

    /** @return Result<array<int|string, mixed>> */
    private function includedConfig(string $kind, string $id): Result
    {
        $listed = $this->templates->listTemplates($kind);
        if ($listed->isFailure()) {
            return $listed;
        }
        $template = array_find($listed->getValue(), static fn(array $template): bool => $template['id'] === $id);

        return $template === null
            ? Result::invalidArgumentFailure('That preset no longer comes with Tabularr.')->withCategory(LogCategory::forClass(self::class))
            : Result::successWithArray($template['config'], 'Read included preset ' . $id . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array<int|string, mixed>> */
    private function onlineConfig(string $kind, string $id, int $now): Result
    {
        $listed = $this->online->listed($kind, $id, $now);
        if ($listed->isFailure()) {
            return $listed;
        }
        ['config' => $config, 'refused' => $refused] = $this->online->checked($listed->getValue(), $kind);
        if ($config !== null) {
            return Result::successWithArray($config, 'Read online preset ' . $id . ' from the list.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::invalidArgumentFailure($refused === '' ? 'Open the preset first, so its text is read.' : $refused . ' It cannot be drawn.')->withCategory(LogCategory::forClass(self::class));
    }
}
