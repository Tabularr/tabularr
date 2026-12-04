<?php

declare(strict_types=1);

namespace App\Web\PresetBrowser;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TagSets\TagSetFile;
use App\Library\TitleTags\TagSets\TagSetFileReader;
use App\MediaTable\OnlinePresets\OnlinePresetClient;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Services\IncludedPresets;
use App\Web\Services\OnlinePresetBrowser;

/**
 * The presets a builder's Templates view browses, with what each card and each preset's details show.
 *
 * @phpstan-import-type Template from PresetTemplateRepository
 * @phpstan-import-type Card from PresetCards
 * @phpstan-import-type Details from PresetCards
 * @phpstan-import-type Preview from OnlinePresetBrowser
 */
final readonly class PresetBrowser
{
    /** The kinds the builders' browser shows. */
    public const array KINDS = ['column', 'filter', 'style'];

    /** Every kind the browser shows: the builders' and the Title Tags page's tag sets. */
    public const array BROWSED_KINDS = [...self::KINDS, TagSetFile::KIND];

    public function __construct(
        private PresetTemplateRepository $templates,
        private PresetCards $cards,
        private OnlinePresetBrowser $online,
        private IncludedTagSets $tagSets,
    ) {}

    /**
     * The presets that come with the app, each with its card.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function included(string $kind): Result
    {
        if ($kind === TagSetFile::KIND) {
            return $this->includedTagSets();
        }
        $listed = $this->templates->listTemplates($kind);
        if ($listed->isFailure()) {
            return $listed;
        }
        $presets = array_map(fn(array $template): array => $template + [
            'card' => $this->cards->card($kind, $template['config']),
            'page' => OnlinePresetClient::pageUrl(IncludedPresets::id($kind, $template['id'])),
        ], $listed->getValue());

        return Result::successWithArray($presets, 'Drew ' . count($presets) . ' included ' . $kind . ' cards.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The details of one preset that comes with the app.
     *
     * @return Result<array<string, mixed>>
     */
    public function includedDetails(string $kind, string $id): Result
    {
        if ($kind === TagSetFile::KIND) {
            $found = $this->tagSets->find($id);
            if ($found->isFailure()) {
                return $found;
            }
            $set = $found->getValue();

            return $set === null
                ? Result::invalidArgumentFailure('That tag set no longer comes with Tabularr.')->withCategory(LogCategory::forClass(self::class))
                : Result::successWithArray(TagSetCards::details($set['set'], $this->cards->vocabulary()), 'Drew the details of tag set ' . $id . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $listed = $this->templates->listTemplates($kind);
        if ($listed->isFailure()) {
            return $listed;
        }
        foreach ($listed->getValue() as $template) {
            if ($template['id'] === $id) {
                return Result::successWithArray($this->cards->details($kind, $template['config'], $template['name']), 'Drew the details of ' . $kind . ' template ' . $id . '.', LogLevel::Debug)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::invalidArgumentFailure('That preset no longer comes with Tabularr.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The details of a person's preset. A list that carries its file answers with no request. An older list
     * asks the website for the preset once, and hands what it answered to Import, which then asks nothing.
     *
     * @return Result<array{details: array<string, mixed>, preview: Preview|null}>
     */
    public function onlineDetails(string $kind, string $id, int $now): Result
    {
        $listed = $this->online->listed($kind, $id, $now);
        if ($listed->isFailure()) {
            return $listed;
        }
        $entry = $listed->getValue();
        if ($kind === TagSetFile::KIND) {
            return $this->onlineTagSetDetails($entry->file === '' ? null : $entry->file, $id, $now);
        }
        if ($entry->file !== '') {
            ['config' => $config, 'refused' => $refused] = $this->online->checked($entry, $kind);
            if ($config === null) {
                return Result::invalidArgumentFailure($refused . ' It cannot be imported.')->withCategory(LogCategory::forClass(self::class));
            }

            return Result::successWithArray(['details' => $this->cards->details($kind, $config, $entry->name, $entry->file), 'preview' => null], 'Drew the details of online preset ' . $id . '.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $asked = $this->online->preview($kind, $id, $now);
        if ($asked->isFailure()) {
            return $asked;
        }
        $preview = $asked->getValue();
        if ($preview['refused'] !== '') {
            return Result::invalidArgumentFailure($preview['refused'] . ' It cannot be imported.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(['details' => $this->cards->details($kind, $preview['config'], $entry->name), 'preview' => $preview], 'Drew the details of online preset ' . $id . ' as the website answered it.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The tag sets that come with the app, each with its card.
     *
     * @return Result<list<array<string, mixed>>>
     */
    private function includedTagSets(): Result
    {
        $listed = $this->tagSets->list();
        if ($listed->isFailure()) {
            return $listed;
        }
        $presets = array_map(static fn(array $set): array => [
            'id'          => $set['id'],
            'name'        => $set['name'],
            'category'    => $set['category'],
            'description' => $set['description'],
            'keywords'    => $set['keywords'],
            'card'        => TagSetCards::card($set['set']),
            'page'        => OnlinePresetClient::pageUrl(IncludedPresets::id(TagSetFile::KIND, $set['id'])),
        ], $listed->getValue());

        return Result::successWithArray($presets, 'Drew ' . count($presets) . ' included tag set cards.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A person's tag set from the list's file, or from the website when an older list has none.
     *
     * @return Result<array{details: array<string, mixed>, preview: null}>
     */
    private function onlineTagSetDetails(?string $file, string $id, int $now): Result
    {
        if ($file === null) {
            $asked = $this->online->askForFile($id, $now);
            if ($asked->isFailure()) {
                return $asked;
            }
            $file = $asked->getValue();
        }
        $read = (new TagSetFileReader())->read($file);
        if ($read->isFailure()) {
            return Result::invalidArgumentFailure(ReaderMessage::of($read) . ' It cannot be imported.')->withCause($read)->withCategory(LogCategory::forClass(self::class));
        }

        // Import reads this file, which names the release its author made it with.
        return Result::successWithArray(['details' => TagSetCards::details($read->getValue(), $this->cards->vocabulary(), $file), 'preview' => null], 'Drew the details of online tag set ' . $id . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
