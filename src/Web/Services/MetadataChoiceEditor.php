<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\MediaKind;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Merge\MetadataMergeService;
use App\Library\MetadataChoices\MetadataChoicePatch;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\MetadataChoices;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\Web\Presenters\MetadataChoicesChanges;
use App\Web\Presenters\MetadataChoicesDialog;
use App\Web\Presenters\MetadataSourceName;
use App\Web\Repositories\MetadataChoiceTitle;
use App\Web\Repositories\MetadataChoiceTitleRepository;

/**
 * The Metadata Choices dialog of one title or of a selection: what it shows, what a save would change,
 * and the save.
 *
 * A save stores the choices and merges the titles at once, so the values every source already gave
 * follow. A provider that was asked in another language or country is asked again in the background by
 * its owed pass, whose own merge follows. See docs/METADATA_SOURCES.md "Choices for one title".
 */
readonly class MetadataChoiceEditor
{
    /** The titles one dialog takes. */
    public const int MAX_TITLES = 1000;

    public function __construct(
        private MetadataChoiceTitleRepository $titles,
        private TitleMetadataChoiceRepository $choices,
        private MetadataChoiceResolver $resolver,
        private MetadataChoiceFields $fields,
        private MetadataChoicePreview $preview,
        private MetadataChoicePlans $plans,
        private MetadataChoiceOrders $orders,
        private MetadataChoiceRequests $requests,
        private MetadataMergeService $merge,
        private CachedTitleArtwork $artwork,
        private OwedProviderFetches $owed,
        private EpisodeMatchingPlaces $places,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * @param list<int> $titleIds
     * @return Result<MetadataChoicesDialog>
     */
    public function dialog(array $titleIds): Result
    {
        $read = $this->read($titleIds);
        if ($read->isFailure()) {
            return $read;
        }
        ['titles' => $titles, 'current' => $current, 'orders' => $orders] = $read->getValue();
        $changes = $this->preview->changes($titles, $current, new MetadataChoicePatch([]), $orders);
        if ($changes->isFailure()) {
            return $changes;
        }
        $first = $titles[(int) array_key_first($titles)];
        // One series opens its card on Episode Matching, where its order is changed, so only then is
        // its place read, whether or not a provider Tabularr can use offers an order of it.
        $places = count($titles) === 1 && $first->kind === MediaKind::Series ? $this->places->of([$first->id])->log($this->resultHandler, __METHOD__) : null;

        return Result::successWithObject(new MetadataChoicesDialog(
            array_keys($titles),
            count($titles) === 1 ? $first->caption() : CountFormatter::withNoun(count($titles), 'title', 'titles'),
            $this->fields->of($titles, $current, $orders, $places?->isSuccess() === true ? $places->getValue()[$first->id] ?? null : null),
            $changes->getValue(),
        ), 'Metadata choices read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<int> $titleIds
     * @return Result<MetadataChoicesChanges>
     */
    public function changes(array $titleIds, MetadataChoicePatch $patch): Result
    {
        $read = $this->read($titleIds);

        return $read->isFailure() ? $read : $this->preview->changes($read->getValue()['titles'], $read->getValue()['current'], $patch, $read->getValue()['orders']);
    }

    /**
     * @param list<int> $titleIds
     * @return Result<MetadataChoiceSaved>
     */
    public function save(array $titleIds, MetadataChoicePatch $patch): Result
    {
        $read = $this->read($titleIds);
        if ($read->isFailure()) {
            return $read;
        }
        ['titles' => $titles, 'current' => $current, 'orders' => $orders] = $read->getValue();
        $plan = $this->plans->of($titles, $current, $patch, $orders);
        $after = array_intersect_key($plan->after, $plan->changed);
        $firstMoved = array_keys(array_filter(
            $after,
            static fn(MetadataChoices $then, int $id): bool => $then->firstSource !== ($current[$id] ?? null)?->firstSource,
            ARRAY_FILTER_USE_BOTH,
        ));
        if ($after === []) {
            return Result::successWithObject(new MetadataChoiceSaved([], false, 'Nothing changed.', false), 'Nothing changed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $saved = $this->choices->save($after);
        if ($saved->isFailure()) {
            return $saved;
        }
        // The choices are stored by now, so an order that is refused is said, and the rest goes on.
        $moved = $plan->moved;
        foreach (array_keys($moved) as $id) {
            $ordered = isset($orders[$id]) ? $this->orders->save($id, $orders[$id], $plan->picks[$id] ?? null)->log($this->resultHandler, __METHOD__) : null;
            if ($ordered !== null && $ordered->isFailure()) {
                unset($moved[$id]);
            }
        }
        $unordered = count($plan->moved) - count($moved);
        $ids = array_keys($after);
        $merged = $this->merge->mergeTitles($ids)->log($this->resultHandler, __METHOD__);
        $this->artwork->forget($firstMoved);
        $problems = [
            ...($unordered > 0 ? ['The episode order of ' . CountFormatter::withNoun($unordered, 'series', 'series') . ' could not be saved.'] : []),
            ...($merged->isFailure() ? ['The titles could not be merged, so their values follow after the next scan.'] : []),
        ];
        $asked = $this->askAgain($titles, array_intersect_key($after, array_flip($plan->asked)), $moved, $problems);
        $count = count($ids) === 1 ? 'Metadata choices saved.' : 'Metadata choices of ' . CountFormatter::withNoun(count($ids), 'title', 'titles') . ' saved.';

        return Result::successWithObject(
            new MetadataChoiceSaved($ids, $firstMoved !== [], implode(' ', [$count, ...($asked === '' ? [] : [$asked]), ...$problems]), $problems !== [], $problems),
            $count,
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Owes each provider the titles it was asked for in another language or country, or holds the episodes
     * of in another order, and queues its pass. It answers the sentence that says so, or ''.
     *
     * @param array<int, MetadataChoiceTitle> $titles
     * @param array<int, MetadataChoices> $after The choices of the titles whose language, country, or order changes.
     * @param array<int, list<string>> $moved
     * @param list<string> $problems
     */
    private function askAgain(array $titles, array $after, array $moved, array &$problems): string
    {
        $rows = $this->titles->providerRows(array_keys($after))->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            $problems[] = NameMark::fromStars('The providers could not be asked again. The next *Get Recent Changes from Metadata Providers* asks them.');

            return '';
        }
        $queued = [];
        foreach ($this->requests->due($rows->getValue(), $this->resolver->of($after, MetadataChoiceTitle::paths($titles)), $moved) as $service => $due) {
            $launched = $this->owed->ask($service, $due['titles'])->log($this->resultHandler, __METHOD__);
            $label = MetadataSourceName::of($service, null);
            if ($launched->isSuccess()) {
                $queued[] = $label;
            } else {
                $problems[] = $label . ' could not be asked again. ' . ReaderMessage::of($launched) . NameMark::fromStars(' The next *Get Recent Changes from Metadata Providers* asks it.');
            }
        }

        return $queued === [] ? '' : ListWords::joined($queued) . (count($queued) === 1 ? ' is' : ' are') . ' asked again in the background.';
    }

    /**
     * @param list<int> $titleIds
     * @return Result<array{titles: non-empty-array<int, MetadataChoiceTitle>, current: array<int, MetadataChoices>, orders: array<int, EpisodeOrderState>}>
     */
    private function read(array $titleIds): Result
    {
        if (count($titleIds) > self::MAX_TITLES) {
            return self::invalid(NameMark::fromStars('*Metadata Choices* takes at most ') . CountFormatter::format(self::MAX_TITLES) . ' titles at once.');
        }
        $titles = $this->titles->titles($titleIds);
        if ($titles->isFailure()) {
            return $titles;
        }
        if ($titles->getValue() === []) {
            return self::invalid('None of the selected titles is in the library.');
        }
        $current = $this->choices->forTitles(array_keys($titles->getValue()));
        if ($current->isFailure()) {
            return $current;
        }

        $orders = $this->orders->states(array_keys($titles->getValue()));
        if ($orders->isFailure()) {
            return $orders;
        }

        return Result::successWithArray(['titles' => $titles->getValue(), 'current' => $current->getValue(), 'orders' => $orders->getValue()], 'Titles read.', LogLevel::Debug);
    }

    /** @return Result<never> */
    private static function invalid(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
