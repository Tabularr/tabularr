<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\NameMark;
use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatter;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TagSets\TagSetFile;
use App\Library\TitleTags\TagSets\TagSetFileReader;
use App\MediaTable\OnlinePresets\OnlinePreset;
use App\MediaTable\OnlinePresets\OnlinePresetClient;
use App\MediaTable\OnlinePresets\OnlinePresetEntry;
use App\MediaTable\OnlinePresets\OnlinePresetProblem;
use App\MediaTable\OnlinePresets\OnlinePresets;
use App\MediaTable\Presets\PresetFileReader;
use App\MediaTable\Presets\PresetOrigin;
use App\MediaTable\Presets\PresetSource;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\PresetBrowser\PresetCards;
use App\Web\PresetBrowser\TagSetCards;
use App\Web\Repositories\PresetTemplateRepository;
use App\Web\Security\PresetSourceSeal;

/**
 * What a builder's Online shows: the website's presets that do not come with this version, each with its card
 * and standing from the list alone, and one of them as this version reads it. Nothing is saved here.
 *
 * @phpstan-import-type Words from PresetWords
 * @phpstan-import-type Card from PresetCards
 * @phpstan-type EntryArray array{id: string, kind: string, name: string, category: string, description: string, keywords: list<string>, author: string, license: string, number: int, url: string, gone: bool}
 * @phpstan-type BrowsedArray array{id: string, kind: string, name: string, category: string, description: string, keywords: list<string>, author: string, license: string, number: int, url: string, gone: bool, standing: array{count: int, average: float|null, order: float|null}, saves: int, published: string, updated: string, published_ago: string, updated_ago: string, recent: bool, note: string, card: array<string, mixed>|null, refused: string, page: string}
 * @phpstan-import-type SourceArray from PresetSource
 * @phpstan-import-type Change from PresetChanges
 * @phpstan-type SentTagSet array{kind: string, named: bool, entry: EntryArray, source: SourceArray|null, seal: string, file: string}
 * @phpstan-type Preview array{kind: string, named: bool, entry: EntryArray, source: SourceArray|null, seal: string, fingerprint: string, refused: string, made_with: string, maker: string, config: array<int|string, mixed>, notes: list<string>, words: Words|null}
 */
final readonly class OnlinePresetBrowser
{
    public function __construct(
        private OnlinePresets $online,
        private PresetTemplateRepository $templates,
        private PresetFileReader $reader,
        private PresetSourceSeal $seal,
        private PresetCards $cards,
        private UiPresetRepository $presets,
        private PresetSources $sources,
        private IncludedTagSets $tagSets,
    ) {}

    /** How recent an update is to be marked on its card, 7 days. */
    private const int RECENT_SECONDS = 604_800;

    /**
     * Whether Online Presets is on, which is when a page may ask the website without asking the person first.
     *
     * @phpstan-impure
     */
    public function isOn(): bool
    {
        return $this->online->isOn();
    }

    /**
     * How many seconds are left of the wait after a read of the list failed, or 0 when the next request asks.
     *
     * @phpstan-impure
     */
    public function retryIn(int $now): int
    {
        return $this->online->retryIn($now);
    }

    /**
     * The list Online shows, with `fresh_for`, the seconds until it is older than a list kept without
     * asking, after which a page that shows it asks for it again.
     *
     * @return Result<array{presets: list<BrowsedArray>, read_at: int, fresh_for: int, kept: bool, stale: bool, problem: string, passing: bool, retry_in: int, cut: bool, held: int}>
     */
    public function list(string $kind, int $now): Result
    {
        $listed = $this->online->list($kind, $now);
        if ($listed->isFailure()) {
            return $listed;
        }
        $templates = $kind === TagSetFile::KIND ? $this->tagSets->list() : $this->templates->listTemplates($kind);
        if ($templates->isFailure()) {
            return $templates;
        }
        $included = [];
        foreach ($templates->getValue() as $template) {
            $included[IncludedPresets::id($kind, $template['id'])] = true;
        }
        $value = $listed->getValue();
        $shown = array_values(array_filter($value['presets'], static fn(OnlinePresetEntry $entry): bool => !isset($included[$entry->id])));
        $cards = $this->online->cards($kind, $value['read_at'], self::build(), fn(): array => $this->cards($shown, $kind));
        $browsed = array_map(fn(OnlinePresetEntry $entry): array => $this->browsed($entry, $kind, $now, $cards[$entry->id] ?? null), $shown);

        $freshFor = max(0, $value['read_at'] + SettingsRegistry::ONLINE_PRESETS_LIST_TTL_SECONDS - $now);

        return Result::successWithArray(['presets' => $browsed, 'fresh_for' => $freshFor] + $value, 'Listed ' . count($shown) . ' online presets.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One preset of the list, as the kept list holds it, with no request while one is kept.
     *
     * @return Result<OnlinePresetEntry>
     */
    public function listed(string $kind, string $id, int $now): Result
    {
        $listed = $this->online->kept($kind, $now);
        if ($listed->isFailure()) {
            return $listed;
        }
        $entry = array_find($listed->getValue()['presets'], static fn(OnlinePresetEntry $entry): bool => $entry->id === $id);

        return $entry === null
            ? Result::invalidArgumentFailure('That preset is not on the list any more.')->withCategory(LogCategory::forClass(self::class))
            : Result::successWithObject($entry, 'Found online preset ' . $id . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The checked config of a preset whose file the list carries, or the reason this version refuses it.
     *
     * @return array{config: array<int|string, mixed>|null, refused: string}
     */
    public function checked(OnlinePresetEntry $entry, string $kind): array
    {
        if ($entry->file === '') {
            return ['config' => null, 'refused' => ''];
        }
        if ($kind === TagSetFile::KIND) {
            $set = (new TagSetFileReader())->read($entry->file);

            return $set->isFailure() ? ['config' => null, 'refused' => ReaderMessage::of($set)] : ['config' => $set->getValue()->config(), 'refused' => ''];
        }
        $read = $this->reader->read($entry->file, $kind);
        if ($read->isFailure()) {
            return ['config' => null, 'refused' => ReaderMessage::of($read)];
        }

        return ['config' => $read->getValue()->config, 'refused' => ''];
    }

    /**
     * The build of Tabularr that draws the cards, because another build may check a preset or draw its card
     * otherwise.
     */
    private static function build(): string
    {
        return AppVersion::full() . ' ' . AppVersion::commit();
    }

    /**
     * The card of each preset given, or the reason this version refuses it, by the preset's id.
     *
     * @param list<OnlinePresetEntry> $entries
     * @return array<string, array{card: array<string, mixed>|null, refused: string}>
     */
    private function cards(array $entries, string $kind): array
    {
        $cards = [];
        foreach ($entries as $entry) {
            ['config' => $config, 'refused' => $refused] = $this->checked($entry, $kind);
            $cards[$entry->id] = ['card' => $config === null ? null : $this->card($entry, $kind, $config), 'refused' => $refused];
        }

        return $cards;
    }

    /**
     * A preset as the browser shows it: its card, standing, and dates, all from the list. Its card comes from
     * those built for the list, and is built here when they lack it.
     *
     * @return BrowsedArray
     */
    private function browsed(OnlinePresetEntry $entry, string $kind, int $now, mixed $built): array
    {
        $isBuilt = is_array($built) && array_key_exists('card', $built) && ($built['card'] === null || is_array($built['card'])) && is_string($built['refused'] ?? null);
        $card = $isBuilt ? $built : $this->cards([$entry], $kind)[$entry->id];
        $dates = new DateFormatter();
        $ago = static fn(string $day): string => $day === '' ? '' : $dates->relative((int) strtotime($day . ' 12:00:00 UTC'));
        $updated = $entry->updated === '' ? 0 : (int) strtotime($entry->updated . ' 00:00:00 UTC');

        return self::entry($entry) + [
            'standing'      => ['count' => $entry->ratings, 'average' => $entry->average, 'order' => $entry->order],
            'saves'         => $entry->saves,
            'published'     => $entry->published,
            'updated'       => $entry->updated,
            'published_ago' => $ago($entry->published),
            'updated_ago'   => $ago($entry->updated),
            'recent'        => $updated > 0 && $now - $updated < self::RECENT_SECONDS && $entry->updated !== $entry->published,
            'note'          => $entry->note,
            'card'          => is_array($card['card']) ? Cast::toStringKeyedArray($card['card']) : null,
            'refused'       => Cast::toString($card['refused']),
            'page'          => OnlinePresetClient::pageUrl($entry->id),
        ];
    }

    /**
     * One preset as Import would read it. A preset that Import refuses has the reason and no config.
     *
     * @return Result<Preview>
     */
    public function preview(string $kind, string $id, int $now): Result
    {
        $asked = $this->online->preset($id, $now);
        if ($asked->isFailure()) {
            return $asked;
        }

        return $this->review($asked->getValue(), $kind, false);
    }

    /**
     * One preset a person named by its link or sent from the website, as Import would read it, whether
     * Online Presets is on or off. A kind of null takes the preset's own, as Send does. A tag set is answered
     * with its file, for the Title Tags page's own review.
     *
     * @return Result<Preview|SentTagSet>
     */
    public function named(?string $kind, string $id, int $now): Result
    {
        $asked = $this->online->named($id, $now);
        if ($asked->isFailure()) {
            return $asked;
        }
        $preset = $asked->getValue();
        if ($preset->entry->kind !== OnlinePresetEntry::TAG_SET) {
            return $this->review($preset, $kind ?? $preset->entry->kind, true);
        }
        if ($kind !== null) {
            return Result::invalidArgumentFailure(NameMark::fromStars('This link is to a tag set. Import it on the *Title Tags* page, under *Tag Sets*.'), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        // The Title Tags page reads and reviews a tag set itself, as Import from File does.
        return Result::successWithArray([
            'kind'   => OnlinePresetEntry::TAG_SET,
            'named'  => true,
            'entry'  => self::entry($preset->entry),
            'source' => PresetSource::claimed($preset->entry->toArray())?->said(),
            'seal'   => '',
            'file'   => $preset->file,
        ], 'Read online tag set ' . $id . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What the review shows of a preset the website gave, with the seal that lets its save say so.
     *
     * @return Result<Preview>
     */
    private function review(OnlinePreset $preset, string $kind, bool $isNamed): Result
    {
        if ($preset->entry->kind !== $kind) {
            return Result::commandFailure(OnlinePresetProblem::Unreadable->sentence(), LogLevel::Notice)->withFailureReason(OnlinePresetProblem::Unreadable)->withCategory(LogCategory::forClass(self::class));
        }
        $entry = self::entry($preset->entry);
        $source = PresetSource::claimed($preset->entry->toArray());
        $read = $this->reader->read($preset->file, $kind);
        $said = ['kind' => $kind, 'named' => $isNamed, 'entry' => $entry, 'source' => $source?->said(), 'seal' => '', 'fingerprint' => '', 'refused' => '', 'made_with' => '', 'maker' => '', 'config' => [], 'notes' => [], 'words' => null];
        if ($read->isFailure()) {
            $said['refused'] = ReaderMessage::of($read);
        } else {
            $checked = $read->getValue();
            // One that lost a part on the way is not the one its author made.
            $source = $checked->notes === [] ? $source : $source?->changed();
            $fingerprint = PresetSource::fingerprint($checked->config);
            $said = ['source' => $source?->said(), 'seal' => $source === null ? '' : $this->seal->seal($source, $fingerprint), 'fingerprint' => $fingerprint, 'made_with' => $checked->maker?->sentence() ?? '', 'maker' => $checked->maker?->label() ?? '', 'config' => $checked->config, 'notes' => $checked->notes, 'words' => PresetWords::of($kind, $checked->config, $this->cards->vocabulary())] + $said;
        }

        return Result::successWithArray($said, 'Read online preset ' . $preset->entry->id . ' for a review.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The latest version of each preset of a kind, as the daily list says, for the line on a saved preset whose
     * author published a newer one. It asks nothing beyond the list, and nothing at all while the setting is off.
     *
     * @return Result<array{versions: array<string, array{number: int, updated: string, note: string}>}>
     */
    public function newer(string $kind, int $now): Result
    {
        if (!$this->online->isOn()) {
            return Result::successWithArray(['versions' => []], NameMark::fromStars('*Online Presets* is off, so no version is known.'), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $listed = $this->online->list($kind, $now);
        if ($listed->isFailure()) {
            return $listed;
        }
        $versions = [];
        foreach ($listed->getValue()['presets'] as $entry) {
            $versions[$entry->id] = ['number' => $entry->number, 'updated' => $entry->updated, 'note' => $entry->note];
        }

        return Result::successWithArray(['versions' => $versions], 'Listed ' . count($versions) . ' versions.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The review of the newer version of a saved preset: what it adds, changes, and removes, the author's
     * note, and whether the person changed the preset since. The list's file is read when it has one, and
     * the one preset is asked for when it has none.
     *
     * @return Result<array<string, mixed>>
     */
    public function update(string $kind, string $presetId, int $now): Result
    {
        $found = $presetId === '' ? null : $this->presets->findPreset($kind, $presetId);
        $saved = $found !== null && $found->isSuccess() ? $found->getValue() : null;
        $source = $saved === null ? null : $this->sources->ofPreset($saved);
        if ($saved === null || $source === null || $source->id === '' || $source->origin === PresetOrigin::Included) {
            return Result::invalidArgumentFailure('This preset came from no preset on ' . OnlinePresetClient::HOST . '.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $listed = $this->online->list($kind, $now);
        if ($listed->isFailure()) {
            return $listed;
        }
        $entry = array_find($listed->getValue()['presets'], static fn(OnlinePresetEntry $one): bool => $one->id === $source->id);
        $asked = $entry !== null && $entry->file !== '' ? Result::successWithObject(new OnlinePreset($entry, $entry->file)) : $this->online->preset($source->id, $now);
        if ($asked->isFailure()) {
            return $asked;
        }
        $review = $this->review($asked->getValue(), $kind, false);
        if ($review->isFailure()) {
            return $review;
        }
        $said = $review->getValue();

        return Result::successWithArray($said + [
            'preset_id'    => $saved->id,
            'preset_name'  => $saved->name,
            'from_number'  => $source->number,
            'mine_changed' => $source->isChanged,
            'note'         => $entry->note ?? '',
            'updated'      => $entry->updated ?? '',
            'changes'      => $said['refused'] === '' ? PresetChanges::between($kind, $saved->config, $said['config'], $this->cards->vocabulary()) : [],
        ], 'Read the newer version of preset ' . $saved->id . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One collection a person named by its link or sent with Send All, with Online Presets on or off: each
     * of its presets as Import would read it, and what is saved of it here.
     *
     * @return Result<array{collection: array{id: string, name: string, author: string, description: string, number: int, updated: string}, members: list<array<string, mixed>>}>
     */
    public function collection(string $id, int $now): Result
    {
        $asked = $this->online->namedCollection($id);
        if ($asked->isFailure()) {
            return $asked;
        }
        $collection = $asked->getValue();
        $saved = $this->savedSources();
        $members = [];
        foreach ($collection->presets as $preset) {
            if ($preset->entry->kind === OnlinePresetEntry::TAG_SET) {
                $members[] = self::tagSetMember($preset->file, self::entry($preset->entry));
                continue;
            }
            $review = $this->review($preset, $preset->entry->kind, true);
            if ($review->isSuccess()) {
                $member = $review->getValue();
                $members[] = $member + ['saved' => self::savedState($saved, $member['kind'], $member['source']['id'] ?? '', $member['source']['number'] ?? 1)];
            }
        }

        return Result::successWithArray(['collection' => $collection->head(), 'members' => $members], 'Read online collection ' . $id . ' for a review.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One tag set of a collection: what it holds, or why this version refuses it. The review lists it and Save All
     * leaves it out, because a tag set is added on the Title Tags page and not in a builder.
     *
     * @param EntryArray|null $entry The website's entry, which Copy All's file does not carry.
     * @param string $name The name the file gives, for a set this version refuses.
     * @return array<string, mixed>
     */
    public static function tagSetMember(string $file, ?array $entry, string $name = ''): array
    {
        $read = (new TagSetFileReader())->read($file);
        $set = $read->isSuccess() ? $read->getValue() : null;

        return [
            'kind'        => TagSetFile::KIND,
            'named'       => $entry !== null,
            'entry'       => $entry,
            'name'        => $set->name ?? $name,
            'summary'     => $set === null ? '' : TagSetCards::card($set)['summary'],
            'source'      => null,
            'seal'        => '',
            'fingerprint' => '',
            'refused'     => $set === null ? ReaderMessage::of($read) : '',
            'made_with'   => '',
            'maker'       => '',
            'config'      => [],
            'notes'       => [],
            'words'       => null,
            'saved'       => self::savedState([], TagSetFile::KIND, '', 1),
        ];
    }

    /**
     * The saved presets that came from the website, by their kind and the website's id.
     *
     * @return array<string, list<array{preset_id: string, preset_name: string, number: int, changed: bool}>>
     */
    public function savedSources(): array
    {
        $listed = $this->presets->exportUserPresets();
        $saved = [];
        foreach ($listed->isSuccess() ? $listed->getValue() : [] as $preset) {
            $source = $preset->source;
            if ($source !== null && $source->id !== '') {
                $saved[$preset->type . '/' . $source->id][] = ['preset_id' => (string) $preset->id, 'preset_name' => $preset->name, 'number' => $source->number, 'changed' => $source->isChanged];
            }
        }

        return $saved;
    }

    /**
     * What is saved here of one preset of a collection: nothing, the same version, or an older one, which the
     * person may have changed.
     *
     * @param array<string, list<array{preset_id: string, preset_name: string, number: int, changed: bool}>> $saved
     * @return array{state: 'new'|'same'|'older'|'older-changed', preset_id: string, preset_name: string, number: int}
     */
    public static function savedState(array $saved, string $kind, string $id, int $number): array
    {
        $mine = $id === '' ? [] : $saved[$kind . '/' . $id] ?? [];
        if ($mine === []) {
            return ['state' => 'new', 'preset_id' => '', 'preset_name' => '', 'number' => 0];
        }
        usort($mine, static fn(array $one, array $two): int => $two['number'] <=> $one['number']);
        $latest = $mine[0];
        $state = $latest['number'] >= $number ? 'same' : ($latest['changed'] ? 'older-changed' : 'older');

        return ['state' => $state, 'preset_id' => $latest['preset_id'], 'preset_name' => $latest['preset_name'], 'number' => $latest['number']];
    }

    /**
     * A preset's file as the website answers it, for a list that does not carry it.
     *
     * @return Result<string>
     */
    public function askForFile(string $id, int $now): Result
    {
        $asked = $this->online->preset($id, $now);
        if ($asked->isFailure()) {
            return $asked;
        }

        return Result::successWithString($asked->getValue()->file, 'Read online preset ' . $id . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<int|string, mixed> $config
     * @return array<string, mixed>
     */
    private function card(OnlinePresetEntry $entry, string $kind, array $config): array
    {
        if ($kind !== TagSetFile::KIND) {
            return $this->cards->card($kind, $config);
        }
        $set = (new TagSetFileReader())->read($entry->file);

        return $set->isFailure() ? [] : TagSetCards::card($set->getValue());
    }

    /**
     * Tells the website that a preset was saved.
     *
     * @param bool $isNamed Whether the person named it by its link or sent it.
     * @return Result<null>
     */
    public function saved(string $id, bool $isNamed = false): Result
    {
        return $this->online->saved($id, $isNamed);
    }

    /** @return EntryArray */
    private static function entry(OnlinePresetEntry $entry): array
    {
        return [
            'id'          => $entry->id,
            'kind'        => $entry->kind,
            'name'        => $entry->name,
            'category'    => $entry->category,
            'description' => $entry->description,
            'keywords'    => $entry->words === '' ? [] : [$entry->words],
            'author'      => $entry->author,
            'license'     => $entry->license,
            'number'      => $entry->number,
            'url'         => OnlinePresetClient::pageUrl($entry->id),
            'gone'        => $entry->isGone,
        ];
    }
}
