<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Registry\LibraryRegistry;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ImportLimit;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\VisibleText;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TagSets\TagSetFile;
use App\Library\TitleTags\TagSets\TagSetFileReader;
use App\MediaTable\OnlinePresets\OnlinePresetCollection;
use App\MediaTable\Presets\PresetFileReader;
use App\MediaTable\Presets\PresetSource;
use App\MediaTable\Presets\UiPreset;
use App\Web\Http\Request;
use App\Web\Presenters\LibraryVocabulary;
use App\Web\Repositories\PresetTemplateRepository;

/**
 * What moves a set of presets in, and a preset out, without the website: the review of Copy All's file of a
 * collection, and Share…'s checks of a preset or a tag set before the person's browser carries it to the
 * website's form. Nothing here is saved or sent.
 */
final readonly class PresetFlows
{
    public function __construct(
        private PresetFileReader $presetFileReader,
        private PresetTemplateRepository $presetTemplateRepository,
        private OnlinePresetBrowser $onlinePresets,
        private TagSetFileReader $tagSetReader,
        private IncludedTagSets $includedTagSets,
        private ResultHandler $resultHandler,
        private LibraryRegistry $libraryRegistry,
    ) {}

    /**
     * One review of every preset in Copy All's file of a collection, as Import reads each, and what is saved
     * of each here, with each tag set as the review lists it. A part that is neither is refused alone.
     *
     * @return Result<array{collection: array{id: string, name: string, author: string, description: string, number: int, updated: string}, members: list<array<string, mixed>>}>
     */
    public function checkCollectionFile(string $json): Result
    {
        $tooLarge = ImportLimit::refusal(ImportLimit::bytesOf($json), 'collection');
        if ($tooLarge !== null) {
            return Result::invalidArgumentFailure($tooLarge, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $file = RequestJson::decodeValue(trim(Json::withoutBom($json)), $jsonError);
        $head = is_array($file) ? $file['collection'] ?? null : null;
        $presets = is_array($file) ? $file['presets'] ?? null : null;
        $name = is_array($head) ? self::text($head['name'] ?? null, 100) : '';
        if (!is_array($head) || !is_array($presets) || !array_is_list($presets) || $name === '') {
            return Result::invalidArgumentFailure('This file is not a collection of presets.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $id = is_string($head['id'] ?? null) && preg_match('/^[0-9a-f]{8}$/D', $head['id']) === 1 ? $head['id'] : '';
        // Copy All gives a collection no version, as the website's answer gives none.
        $number = is_int($head['number'] ?? null) && $head['number'] >= 1 ? $head['number'] : 0;
        // Copy All on the website names the author `by`.
        $author = self::text($head['author'] ?? $head['by'] ?? null, 60);
        $description = self::text($head['description'] ?? null, 400);
        $saved = $this->onlinePresets->savedSources();
        $members = [];
        foreach (array_slice($presets, 0, OnlinePresetCollection::MOST_PRESETS) as $preset) {
            if (is_array($preset) && ($preset['preset_type'] ?? null) === TagSetFile::KIND) {
                $members[] = OnlinePresetBrowser::tagSetMember(Json::encodeValue($preset) ?? '', null, self::text($preset['name'] ?? null, 100));
                continue;
            }
            $read = $this->presetFileReader->read(Json::encodeValue($preset) ?? '');
            if ($read->isFailure()) {
                $members[] = ['kind' => '', 'name' => '', 'refused' => ReaderMessage::of($read), 'config' => [], 'notes' => [], 'source' => null, 'seal' => '', 'fingerprint' => '', 'made_with' => '', 'maker' => '', 'words' => null, 'saved' => OnlinePresetBrowser::savedState([], '', '', 1)];
                continue;
            }
            $checked = $read->getValue();
            $source = $checked->source();
            $members[] = $checked->toArray() + [
                'kind'        => $checked->kind,
                'refused'     => '',
                'seal'        => '',
                'maker'       => $checked->maker?->label() ?? '',
                'fingerprint' => PresetSource::fingerprint($checked->config),
                'words'       => PresetWords::of($checked->kind, $checked->config, LibraryVocabulary::of($this->libraryRegistry)),
                'saved'       => OnlinePresetBrowser::savedState($saved, $checked->kind, $source->id ?? '', $source->number ?? 1),
            ];
        }

        return Result::successWithArray([
            'collection' => ['id' => $id, 'name' => $name, 'author' => $author, 'description' => $description, 'number' => $number, 'updated' => ''],
            'members'    => $members,
        ], 'Checked a collection file.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What Share… shows of an exported preset before it goes to the website's form: whether it passes the
     * website's checks as this version reads it, the categories the form takes, and the words and license
     * it came with. Nothing is sent from here.
     *
     * @return Result<array{passes: bool, said: string, categories: list<string>, description: string, category: string, words: string, license: string}>
     */
    public function checkSharedPreset(Request $request): Result
    {
        $kind = trim($request->getStringInput('type'));
        if ($kind === TagSetFile::KIND) {
            return $this->checkSharedTagSet($request->getStringInput('file'));
        }
        $read = $this->presetFileReader->read($request->getStringInput('file'), $kind);
        if ($read->isFailure()) {
            return $read;
        }
        $checked = $read->getValue();
        $parts = match ($checked->kind) {
            'column' => array_filter(Cast::toList($checked->config), static fn(mixed $column): bool => Cast::toBool(Cast::toStringKeyedArray($column)['enabled'] ?? true)),
            'filter' => Cast::toList($checked->config[UiPreset::FILTER_RULES_KEY] ?? []),
            default  => Cast::toList($checked->config['styles'] ?? []),
        };
        $noun = ['column' => ['column', 'columns', 'columns'], 'filter' => ['rule', 'rules', 'fields'], 'style' => ['style', 'styles', 'columns']][$checked->kind];
        $passes = $checked->notes === [];
        $said = $passes
            ? 'Passes the website’s checks: ' . CountFormatter::withNoun(count($parts), $noun[0], $noun[1]) . ', on ' . $noun[2] . ' this version has.'
            : 'It would not pass the website’s checks, which take a preset whole. ' . implode(' ', $checked->notes);
        $templates = $this->presetTemplateRepository->listTemplates($checked->kind)->log($this->resultHandler, __METHOD__);
        $categories = $templates->isSuccess() ? array_values(array_unique(array_filter(array_column($templates->getValue(), 'category'), static fn(string $category): bool => $category !== ''))) : [];
        sort($categories);
        $source = $checked->source;

        return Result::successWithArray([
            'passes'      => $passes,
            'said'        => $said,
            'categories'  => $categories,
            // A preset of the person's own has no source, so its own description is the one to offer.
            'description' => $checked->description !== '' ? $checked->description : ($source->description ?? ''),
            'category'    => $source->categoryName ?? '',
            'words'       => $source->words ?? '',
            'license'     => ($source->license ?? '') === 'CC BY 4.0' ? 'CC-BY-4.0' : 'CC0-1.0',
        ], 'Checked a preset to share.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** A text of a collection's file, which a stranger wrote, cut and cleaned as the website's answer is. */
    private static function text(mixed $text, int $length): string
    {
        return is_string($text) ? VisibleText::withoutStackedMarks(VisibleText::clean(mb_substr($text, 0, $length, 'UTF-8'))) : '';
    }

    /**
     * Share…'s checks of a tag set Export Tag Set wrote, with the categories of the sets that come with the app.
     *
     * @return Result<array{passes: bool, said: string, categories: list<string>, description: string, category: string, words: string, license: string}>
     */
    private function checkSharedTagSet(string $json): Result
    {
        $read = $this->tagSetReader->read($json);
        if ($read->isFailure()) {
            return $read;
        }
        $set = $read->getValue();
        $included = $this->includedTagSets->list()->log($this->resultHandler, __METHOD__);
        $categories = $included->isSuccess() ? array_values(array_unique(array_filter(array_map(static fn(array $one): string => $one['category'], $included->getValue()), static fn(string $category): bool => $category !== ''))) : [];
        sort($categories);
        $said = 'Passes the website’s checks: ' . CountFormatter::withNoun(count($set->tags), 'tag', 'tags') . ' and ' . CountFormatter::withNoun(count($set->rules), 'rule', 'rules') . ', which arrive turned off wherever it is imported.';

        return Result::successWithArray([
            'passes'      => true,
            'said'        => $said,
            'categories'  => $categories,
            'description' => $set->source->description ?? '',
            'category'    => $set->source->categoryName ?? '',
            'words'       => $set->source->words ?? '',
            'license'     => ($set->source->license ?? '') === 'CC BY 4.0' ? 'CC-BY-4.0' : 'CC0-1.0',
        ], 'Checked a tag set to share.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
