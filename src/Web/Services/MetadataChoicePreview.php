<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Config\Registry\ProviderAvailability;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\ChosenSourceOrders;
use App\Library\Merge\MergeExplanation;
use App\Library\Merge\MetadataMergeService;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\Merge\UntranslatedText;
use App\Library\MetadataChoices\MetadataChoicePart;
use App\Library\MetadataChoices\MetadataChoicePatch;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\MetadataChoices;
use App\Library\MetadataChoices\ResolvedMetadataChoices;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\Web\Presenters\EpisodeOrderLine;
use App\Web\Presenters\EpisodeOrderPanel;
use App\Web\Presenters\MetadataChoicesChanges;
use App\Web\Presenters\MetadataSourceName;
use App\Web\Presenters\ViewEscape;
use App\Web\Repositories\MetadataChoiceProviderRow;
use App\Web\Repositories\MetadataChoiceTitle;
use App\Web\Repositories\MetadataChoiceTitleRepository;

/**
 * What saving the Metadata Choices dialog would change, said before the save.
 *
 * A source's stored values answer for a first source. A title in another language is not stored, so
 * one request to the provider that would give it answers for a single title, and one more to the next
 * provider where it has none. A selection says only that its titles are known after the save.
 */
final readonly class MetadataChoicePreview
{
    private const string LATER = 'Rename Files, Rename Title Folders to Match Media Manager, and templates use ';

    public function __construct(
        private MetadataChoiceTitleRepository $rows,
        private MetadataChoiceResolver $resolver,
        private MetadataChoiceRequests $requests,
        private MetadataChoiceFields $fields,
        private MetadataChoicePlans $plans,
        private EpisodeOrderReview $review,
        private MetadataMergeService $merge,
        private MetadataSourcePrecedence $precedence,
        private MetadataProviderTitlesRegistry $providers,
        private ProviderAvailability $availability,
        private LanguageUtils $languages,
        private UntranslatedText $untranslated,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * @param array<int, MetadataChoiceTitle> $titles
     * @param array<int, MetadataChoices> $current
     * @param array<int, EpisodeOrderState> $orders
     * @return Result<MetadataChoicesChanges>
     */
    public function changes(array $titles, array $current, MetadataChoicePatch $patch, array $orders = []): Result
    {
        $plan = $this->plans->of($titles, $current, $patch, $orders);
        $after = $plan->after;
        $changed = array_intersect_key($titles, $plan->changed);
        $lines = [];
        foreach ($this->fields->parts($titles, $current, $orders) as $part) {
            $lines[$part->value] = $this->fields->line($part, $titles, $current, $patch, $orders);
        }
        if ($changed === []) {
            return $this->said([count($titles) > 1
                ? 'Nothing yet. A field left at <span class="option-name">No Change</span> stays as each title has it.'
                : 'Nothing yet.'], [], $lines);
        }
        $rows = $this->rows->providerRows($plan->asked);
        if ($rows->isFailure()) {
            return $rows;
        }
        $due = $this->requests->due($rows->getValue(), $this->resolver->of($after, MetadataChoiceTitle::paths($titles)), $plan->moved);

        return count($titles) === 1
            ? $this->one(reset($changed), $current[array_key_first($changed)] ?? new MetadataChoices(), $after[array_key_first($changed)], $rows->getValue()[array_key_first($changed)] ?? [], $due, $lines, $plan->picks[array_key_first($changed)] ?? null)
            : $this->many($changed, $after, $patch, $due, $lines, $plan);
    }

    /**
     * @param list<MetadataChoiceProviderRow> $rows
     * @param array<string, array{titles: list<int>, requests: int}> $due
     * @param array<string, string> $fieldLines
     * @return Result<MetadataChoicesChanges>
     */
    private function one(MetadataChoiceTitle $title, MetadataChoices $now, MetadataChoices $then, array $rows, array $due, array $fieldLines, ?EpisodeOrderPick $pick): Result
    {
        $set = $this->resolver->of([$title->id => $then], [$title->id => $title->path]);
        $chosen = $set->for($title->id);
        $explained = $this->merge->explain($title->id, $chosen);
        $before = $this->merge->explain($title->id, $this->resolver->of([$title->id => $now], [$title->id => $title->path])->for($title->id));
        if ($explained->isFailure() || $before->isFailure()) {
            return Result::databaseFailure('The title could not be read.')->withCategory(LogCategory::forClass(self::class));
        }
        $merged = $explained->getValue();
        $was = $before->getValue();
        if (!$merged instanceof MergeExplanation || !$was instanceof MergeExplanation) {
            return Result::invalidArgumentFailure('The title no longer exists.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $lines = [];
        $warnings = [];
        $name = static fn(string $source): string => ViewEscape::escape(MetadataSourceName::of($source, $title->kind));
        $languageMoves = $then->providerLanguage !== $now->providerLanguage && $due !== [];

        // The title. Its original title is the same in any language, and every source's is stored.
        $asked = $languageMoves && !$merged->originalTitle ? $this->titleInLanguage($title->id, $rows, $chosen, $merged) : ['title' => $merged->text('title'), 'failed' => ''];
        $becomes = $asked['title'] !== '' ? $asked['title'] : $merged->text('title');
        if ($asked['failed'] !== '') {
            $lines[] = $name($asked['failed']) . ' did not answer, so the title is known after the save. Now it is ' . self::bold($title->name) . '.';
        } elseif ($becomes === $title->name || $becomes === '') {
            $lines[] = 'The title stays ' . self::bold($title->name) . '.';
        } else {
            $lines[] = 'The title becomes ' . self::bold($becomes) . '. Now it is ' . self::bold($title->name) . '.';
        }
        if (($asked['failed'] !== '' || ($becomes !== '' && $becomes !== $title->name))) {
            $warnings[] = self::LATER . 'the new title from their next run.';
        }
        if ($chosen->useOriginalTitle && !$merged->originalTitle && $then->useOriginalTitle !== $now->useOriginalTitle) {
            $lines[] = 'No source has an original title for it, so it keeps its usual one.';
        }
        if ($title->kind === MediaKind::Music && $title->artist !== '' && $merged->text('artist') !== '') {
            $lines[] = $merged->text('artist') === $title->artist
                ? 'The artist stays ' . self::bold($title->artist) . '.'
                : 'The artist becomes ' . self::bold($merged->text('artist')) . '. Now it is ' . self::bold($title->artist) . '.';
        }

        // The episode order.
        $line = $pick === null ? null : $this->lineOf($title->id, $pick);
        $compare = $pick === null || $line === null ? '' : ' ' . self::compareButton($title->id, $pick);
        if ($pick !== null) {
            $lines[] = $this->orderLine($pick, $line) . (isset($merged->namesFrom[$pick->service]) && !$languageMoves ? '' : $compare);
        }

        // The first source.
        if ($then->firstSource !== $now->firstSource && $then->firstSource !== null && !$merged->firstHolds()) {
            $holder = MetadataSourceName::of($merged->first, $title->kind);
            $warnings[] = match (true) {
                $then->firstSource->isMetadataProvider()            => $holder . ' has no match for it, so nothing changes until it has one.',
                $then->firstSource->value === MetadataSource::NFO   => 'No NFO file speaks for it, so nothing changes until one does.',
                default                                             => $holder . ' does not hold it, so nothing changes until it does.',
            };
        }
        if ($languageMoves && $title->kind === MediaKind::Series) {
            $lines[] = 'The episode titles and summaries are known after the save.';
        } elseif (in_array($title->kind, [MediaKind::Series, MediaKind::Music], true)) {
            array_push($lines, ...$this->memberLines($title->kind, $merged, $was, $compare, $pick->service ?? ''));
        }

        // The certification.
        if ($then->certificationCountry !== $now->certificationCountry && $due !== []) {
            $holder = $was->source('certification');
            $lines[] = 'The certification is known after the save.' . ($title->certification === '' ? '' : ' Now it is ' . self::bold($title->certification)
                . ($holder === '' || $holder === MergeExplanation::STORED ? '' : ', from ' . $name($holder)) . '.');
        } elseif ($merged->text('certification') !== $was->text('certification')) {
            $lines[] = 'The certification becomes ' . self::bold($merged->text('certification') !== '' ? $merged->text('certification') : 'none') . '.'
                . ($was->text('certification') !== '' ? ' Now it is ' . self::bold($was->text('certification')) . '.' : '');
        }

        // What the save asks.
        if ($due !== []) {
            $lines[] = 'Saving asks ' . ListWords::joined(array_map($name, array_keys($due))) . ' for the ' . ($title->kind === MediaKind::Series ? 'series' : 'movie') . ' again, '
                . self::bold(CountFormatter::withNoun(array_sum(array_column($due, 'requests')), 'request', 'requests')) . '.';
        } elseif (($then->providerLanguage !== $now->providerLanguage || $then->certificationCountry !== $now->certificationCountry) && $rows === []) {
            $warnings[] = 'No metadata provider has a match for it, so the language and the country change nothing until one has.';
        }

        return $this->said($lines, $warnings, $fieldLines);
    }

    /**
     * What a first source does to the names of a series' episodes or an album's tracks. `$compare` follows
     * the names of the provider whose order was picked.
     *
     * @return list<string>
     */
    private function memberLines(?MediaKind $kind, MergeExplanation $merged, MergeExplanation $was, string $compare, string $provider): array
    {
        $noun = $kind === MediaKind::Music ? 'track' : 'episode';
        $name = static fn(string $source): string => ViewEscape::escape(MetadataSourceName::of($source, $kind));
        $lines = [];
        foreach ($merged->namesFrom as $source => $count) {
            $lines[] = self::bold(CountFormatter::withNoun($count, $noun . ' title', $noun . ' titles')) . ($count === 1 ? ' comes' : ' come') . ' from ' . $name($source)
                . ($was->first !== $source && $was->firstHolds() ? ' in place of ' . $name($was->first) : '') . '.' . ($source === $provider ? $compare : '');
        }
        if ($merged->firstHolds() && $merged->namesMissing > 0 && $merged->namesMissing < $merged->names) {
            $next = $merged->next();
            $lines[] = $name($merged->first) . ' has no title for ' . CountFormatter::withNoun($merged->namesMissing, $noun, $noun . 's')
                . ($next === '' ? '.' : ', so ' . $name($next) . ($merged->namesMissing === 1 ? "'s stays." : "'s stay."));
        }

        return $lines;
    }

    /** What a first source with nothing for some of the titles leaves as it is. */
    public static function lacking(MetadataSource $source, int $titles, ?MediaKind $kind = null): string
    {
        $said = CountFormatter::withNoun($titles, 'title', 'titles');
        $keep = $titles === 1 ? 'it keeps its values' : 'those keep their values';

        return $source->value === MetadataSource::NFO
            ? 'No NFO file speaks for ' . $said . ', so ' . $keep . ' until one does.'
            : MetadataSourceName::of($source->value, $kind) . ' has nothing for ' . $said . ', so ' . $keep . ' until it does.';
    }

    /**
     * @param array<int, MetadataChoiceTitle> $changed
     * @param array<int, MetadataChoices> $after
     * @param array<string, array{titles: list<int>, requests: int}> $due
     * @param array<string, string> $fieldLines
     * @return Result<MetadataChoicesChanges>
     */
    private function many(array $changed, array $after, MetadataChoicePatch $patch, array $due, array $fieldLines, MetadataChoicePlan $plan): Result
    {
        $lines = [];
        $warnings = [];
        if ($due !== []) {
            $titles = array_unique(array_merge(...array_column($due, 'titles')));
            $requests = array_sum(array_column($due, 'requests'));
            $lines[] = self::bold(CountFormatter::withNoun(count($titles), 'title', 'titles')) . (count($titles) === 1 ? ' asks ' : ' ask ')
                . ListWords::joined(array_map(static fn(string $service): string => ViewEscape::escape(MetadataSourceName::of($service, null)), array_keys($due)))
                . ' again, about ' . self::bold(CountFormatter::withNoun($requests, 'request', 'requests')) . ' and ' . MetadataChoiceRequests::duration($requests) . '.';
        }
        if ($patch->sets(MetadataChoicePart::FirstSource) && $patch->firstSource !== null) {
            $source = $patch->firstSource;
            $taking = array_keys(array_filter($after, static fn(MetadataChoices $choices, int $id): bool => isset($changed[$id]) && $choices->firstSource === $source, ARRAY_FILTER_USE_BOTH));
            $held = $this->rows->countHeldBy($source, $taking);
            if ($held->isFailure()) {
                return $held;
            }
            $without = count($taking) - $held->getValue();
            $name = MetadataSourceName::of($source->value, null);
            $lines[] = self::bold(CountFormatter::withNoun(count($taking), 'title', 'titles')) . (count($taking) === 1 ? ' gets ' : ' get ') . ViewEscape::escape($name) . ' as ' . (count($taking) === 1 ? 'its' : 'their') . ' first source.';
            if ($without > 0) {
                $warnings[] = self::lacking($source, $without);
            }
        }
        if ($patch->sets(MetadataChoicePart::OriginalTitle) && $patch->useOriginalTitle === true) {
            $using = array_keys(array_filter($after, static fn(MetadataChoices $choices, int $id): bool => isset($changed[$id]) && $choices->useOriginalTitle === true, ARRAY_FILTER_USE_BOTH));
            $without = $this->rows->countWithoutOriginalTitle($using);
            if ($without->isFailure()) {
                return $without;
            }
            array_push($lines, ...self::originalTitleLines(count($using), $without->getValue()));
        }
        $byProvider = $patch->sets(MetadataChoicePart::FirstSource) ? [] : array_count_values(array_map(static fn(EpisodeOrderPick $pick): string => $pick->service, array_intersect_key($plan->picks, $changed)));
        if ($byProvider !== []) {
            $total = array_sum($byProvider);
            $each = [];
            foreach ($byProvider as $service => $count) {
                $each[] = CountFormatter::format($count) . ' ' . ViewEscape::escape(MetadataSourceName::of($service, null));
            }
            $lines[] = self::bold(CountFormatter::withNoun($total, 'series', 'series')) . ($total === 1 ? ' gets' : ' get') . ' the provider that has ' . ViewEscape::escape(EpisodeOrder::tryFrom($patch->episodeOrder ?? '')?->label() ?? 'the order') . ' as ' . ($total === 1 ? 'its' : 'their') . ' first source: ' . implode(', ', $each) . '.';
        }
        $lacking = $plan->picks === [] ? null : $this->review->lacking($plan->picks)->log($this->resultHandler, __METHOD__);
        if ($lacking !== null && $lacking->isSuccess() && $lacking->getValue() !== []) {
            $lines[] = $this->lackingLine(array_intersect_key($changed, array_flip($lacking->getValue())), $patch->episodeOrder ?? '');
        }
        if ($lines === []) {
            $lines[] = self::bold(CountFormatter::withNoun(count($changed), 'title', 'titles')) . (count($changed) === 1 ? ' changes.' : ' change.');
        }
        $warnings[] = 'The titles are known after the save. ' . self::LATER . 'them from their next run.';

        return $this->said($lines, $warnings, $fieldLines);
    }

    /**
     * How many titles use the one they were released under, and how many have none.
     *
     * @return list<string>
     */
    public static function originalTitleLines(int $titles, int $without): array
    {
        if ($titles === 0) {
            return [];
        }

        return [
            self::bold(CountFormatter::withNoun($titles, 'title', 'titles')) . ($titles === 1 ? ' is the one it was' : ' are the ones they were') . ' released under.',
            ...($without > 0 ? ['No source has an original title for ' . CountFormatter::withNoun($without, 'title', 'titles') . ', so ' . ($without === 1 ? 'it keeps its usual one.' : 'those keep their usual one.')] : []),
        ];
    }

    /**
     * The series with files their order does not hold, under a button that lists them.
     *
     * @param array<int, MetadataChoiceTitle> $titles
     */
    private function lackingLine(array $titles, string $order): string
    {
        $names = array_map(static fn(MetadataChoiceTitle $title): string => '<li>' . ViewEscape::escape($title->caption()) . '</li>', $titles);

        return self::bold(CountFormatter::withNoun(count($titles), 'series', 'series')) . (count($titles) === 1 ? ' has' : ' have') . ' files that '
            . ViewEscape::escape(EpisodeOrder::tryFrom($order)?->label() ?? $order) . " does not hold. Those files keep the next source's names."
            . '<details class="reference-disclosure"><summary>Show Series</summary><ul>' . implode('', $names) . '</ul></details>';
    }

    /** The button that opens an order beside the files, over the dialog. */
    private static function compareButton(int $titleId, EpisodeOrderPick $pick): string
    {
        $url = '/partials/title/' . $titleId . '/episode-compare?' . http_build_query(['service' => $pick->service, 'order' => EpisodeOrderPanel::valueOf($pick->order)]);
        $attributes = ' hx-get="' . ViewEscape::escape($url) . '" hx-target="#task-monitor-stack-anchor" hx-swap="innerHTML" hx-trigger="click"';

        return '<button type="button" class="btn btn--link"' . $attributes . '>Show Episodes</button>';
    }

    /** The stored order's fit, or null where the order's episodes are not stored. */
    private function lineOf(int $titleId, EpisodeOrderPick $pick): ?EpisodeOrderLine
    {
        $lines = $this->review->linesFor($titleId)->log($this->resultHandler, __METHOD__);

        return $lines->isFailure() ? null : array_find(
            $lines->getValue(),
            static fn(EpisodeOrderLine $line): bool => $line->service === $pick->service && $line->value === EpisodeOrderPanel::valueOf($pick->order) && $line->score !== null,
        );
    }

    /** How many files a picked order has at the same episode number. */
    private function orderLine(EpisodeOrderPick $pick, ?EpisodeOrderLine $line): string
    {
        $order = ViewEscape::escape(MetadataSourceName::of($pick->service, null)) . "'s " . ViewEscape::escape($pick->order->name);
        if ($line === null || $line->score === null) {
            return 'How many of your files ' . $order . ' has at the same episode number is known after the save.';
        }
        $total = $line->total();

        return $order . ' has ' . self::bold($line->score->fits()
            ? ($total === 1 ? 'the episode' : 'all ' . CountFormatter::withNoun($total, 'episode', 'episodes'))
            : CountFormatter::format($line->score->same) . ' of ' . CountFormatter::withNoun($total, 'episode', 'episodes')) . ' at your files\' numbers.';
    }

    /**
     * The title's name in the chosen language, from the provider that would give it, or '' where none
     * names the title or another source goes ahead of it. One request for each provider that only
     * knows its original name, and one more. `failed` names a provider that did not answer.
     *
     * @param list<MetadataChoiceProviderRow> $rows
     * @return array{title: string, failed: string}
     */
    private function titleInLanguage(int $titleId, array $rows, ResolvedMetadataChoices $chosen, MergeExplanation $merged): array
    {
        $original = [];
        $order = ChosenSourceOrders::of($chosen, ['title'], MetadataSource::toValues($this->precedence->resolve()), $this->precedence->resolveFieldValues())['title'];
        foreach ($order as $service) {
            // A source that is no provider answers in one language, so what it stored stands.
            if ($service === $merged->source('title') && MetadataSource::tryFrom($service)?->isMetadataProvider() !== true) {
                break;
            }
            $row = array_find($rows, static fn(MetadataChoiceProviderRow $row): bool => $row->service === $service && $row->names());
            $connection = $this->availability->usableConnections($service)[0] ?? null;
            $titles = $this->providers->forType($service);
            $kind = $row === null ? null : $this->rows->titles([$row->row->mediaTitleId])->log($this->resultHandler, __METHOD__);
            if ($row === null || $connection === null || $titles === null || $kind === null || $kind->isFailure()) {
                continue;
            }
            $of = ($kind->getValue()[$row->row->mediaTitleId] ?? null)?->kind;
            if ($of === null) {
                continue;
            }
            $answer = $titles->titles($connection, [[
                'kind'   => $of,
                'id'     => $row->row->providerId,
                'locale' => new MetadataProviderLocale($chosen->providerLanguage, $chosen->certificationCountry),
            ]], new MetadataProviderPass())[0] ?? null;
            if ($answer === null || $answer->log($this->resultHandler, __METHOD__)->isFailure()) {
                return ['title' => '', 'failed' => $service];
            }

            $held = $answer->getValue();
            $named = trim($held->title);
            if ($chosen->languageChosen && $this->untranslated->isTitle($named, $held->originalTitle, $this->languages->nameFromProviderCode($held->originalLanguageCode) ?? '', $chosen->providerLanguage)) {
                $original[$service] = $named;
                continue;
            }

            return ['title' => $named, 'failed' => ''];
        }
        if ($original === []) {
            return ['title' => '', 'failed' => ''];
        }
        // No provider has the title in the language, so another source's stands, or the original one.
        $kept = $this->merge->explain($titleId, $chosen, array_keys($original))->log($this->resultHandler, __METHOD__);
        $without = $kept->isSuccess() ? $kept->getValue() : null;
        $source = $without?->source('title') ?? '';

        return ['title' => $original[$source] ?? $without?->text('title') ?? '', 'failed' => ''];
    }

    /**
     * @param list<string> $lines
     * @param list<string> $warnings
     * @param array<string, string> $fieldLines
     * @return Result<MetadataChoicesChanges>
     */
    private function said(array $lines, array $warnings, array $fieldLines): Result
    {
        return Result::successWithObject(new MetadataChoicesChanges($lines, $warnings, $fieldLines), 'Changes described.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    private static function bold(string $text): string
    {
        return '<b>' . ViewEscape::escape($text) . '</b>';
    }
}
