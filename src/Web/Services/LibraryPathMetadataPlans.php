<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\MetadataChoices\LibraryPathChoices;
use App\Library\MetadataChoices\MetadataChoicePart;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\MetadataChoices;
use App\Library\MetadataChoices\MetadataChoiceSet;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\MetadataProvider\EpisodeOrderChain;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\Web\Repositories\MetadataChoiceTitleRepository;

/**
 * Works out what a change of a library path's metadata choices comes to, which the path dialog says
 * before the save and the save acts on.
 *
 * A title's own choice wins over its path's, so a title that has one is not due. A provider is asked
 * only for a title it answered in another language or country, or whose episode order moves.
 */
final readonly class LibraryPathMetadataPlans
{
    public function __construct(
        private LibraryRegistry $libraries,
        private TitleMetadataChoiceRepository $titles,
        private MetadataChoiceTitleRepository $rows,
        private MetadataChoiceResolver $resolver,
        private MetadataChoiceRequests $requests,
        private EpisodeOrderChain $orders,
    ) {}

    /** @return Result<LibraryPathMetadataPlan> */
    public function of(?LibraryPath $before, LibraryPath $after): Result
    {
        $was = $before === null ? new MetadataChoices() : LibraryPathChoices::of($before);
        $then = LibraryPathChoices::of($after);
        $orderMoves = ($before->episodeOrder ?? '') !== $after->episodeOrder && $after->kind() !== MediaKind::Music && $after->kind() !== MediaKind::Movie;
        $parts = [
            ...($was->firstSource !== $then->firstSource ? [MetadataChoicePart::FirstSource] : []),
            ...($orderMoves ? [MetadataChoicePart::EpisodeOrder] : []),
            ...($was->providerLanguage !== $then->providerLanguage ? [MetadataChoicePart::Language] : []),
            ...($was->certificationCountry !== $then->certificationCountry ? [MetadataChoicePart::CertificationCountry] : []),
            ...($was->useOriginalTitle !== $then->useOriginalTitle ? [MetadataChoicePart::OriginalTitle] : []),
        ];
        if ($parts === []) {
            return self::planned(new LibraryPathMetadataPlan([]));
        }
        $titles = $this->titlesUnder($after->path);
        if ($titles->isFailure()) {
            return $titles;
        }
        $ids = $titles->getValue();
        $own = $this->titles->forTitles($ids);
        if ($own->isFailure()) {
            return $own;
        }
        $changed = [];
        $firstMoved = [];
        $askedOtherwise = [];
        $originalTitle = [];
        $byTitle = [];
        $shared = [];
        foreach ($ids as $id) {
            $choices = $own->getValue()[$id] ?? new MetadataChoices();
            $now = $choices->over($was);
            $next = $choices->over($then);
            $byTitle[$id] = $shared[$next->key()] ??= $this->resolver->resolved($next);
            if ($now->key() === $next->key()) {
                continue;
            }
            $changed[] = $id;
            if ($now->firstSource !== $next->firstSource) {
                $firstMoved[] = $id;
            }
            if ($now->useOriginalTitle !== $next->useOriginalTitle && $next->useOriginalTitle === true) {
                $originalTitle[] = $id;
            }
            if ($now->providerLanguage !== $next->providerLanguage || $now->certificationCountry !== $next->certificationCountry) {
                $askedOtherwise[$id] = true;
            }
        }
        $order = $orderMoves ? $this->ordersMoved($after->path, $ids, $before->episodeOrder ?? '', $after->episodeOrder) : null;
        if ($order !== null && $order->isFailure()) {
            return $order;
        }
        $moved = $order === null ? [] : $order->getValue()['moved'];
        $due = $this->due(array_keys($askedOtherwise + $moved), new MetadataChoiceSet($this->resolver->install(), $byTitle), $moved);
        if ($due->isFailure()) {
            return $due;
        }

        return self::planned(new LibraryPathMetadataPlan(
            $parts,
            count($ids),
            $changed,
            $firstMoved,
            $originalTitle,
            count($moved),
            $due->getValue(),
            self::kept($parts, $own->getValue()) + ($order === null ? [] : [MetadataChoicePart::EpisodeOrder->value => $order->getValue()['kept']]),
        ));
    }

    /**
     * The titles each provider is due for, read a chunk at a time, because a path of movies holds tens of
     * thousands.
     *
     * @param list<int> $ids
     * @param array<int, list<string>> $moved
     * @return Result<array<string, array{titles: list<int>, requests: int}>>
     */
    private function due(array $ids, MetadataChoiceSet $choices, array $moved): Result
    {
        $due = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = $this->rows->providerRows($chunk);
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($this->requests->due($rows->getValue(), $choices, $moved) as $service => $of) {
                $due[$service]['titles'] = [...$due[$service]['titles'] ?? [], ...$of['titles']];
                $due[$service]['requests'] = ($due[$service]['requests'] ?? 0) + $of['requests'];
            }
        }
        $ordered = [];
        foreach (array_intersect($this->requests->services(), array_keys($due)) as $service) {
            $ordered[$service] = $due[$service];
        }

        return Result::successWithArray($ordered, 'Due titles counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The titles the path holds, without those of a library path inside it.
     *
     * @return Result<list<int>>
     */
    private function titlesUnder(string $path): Result
    {
        $under = $this->titles->pathsUnder([$path]);
        if ($under->isFailure()) {
            return $under;
        }
        $inside = false;
        foreach ($this->libraries->getLibraries() as $library) {
            foreach ($library->paths as $other) {
                $inside = $inside || (!PathNormalizer::equalsOnDisk($other->path, $path) && PathNormalizer::isAncestorOrEqualOnDisk($path, $other->path));
            }
        }
        $ids = array_keys(!$inside ? $under->getValue() : array_filter($under->getValue(), function (string $titlePath) use ($path): bool {
            $owner = $this->libraries->findLibraryPathForPath($titlePath);

            return $owner === null || PathNormalizer::equalsOnDisk($owner->path, $path);
        }));

        return Result::successWithArray($ids, 'Titles of the path read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The providers whose order moves for each title, and how many series a person, a media manager,
     * or a media server names an order for.
     *
     * @param list<int> $ids
     * @return Result<array{moved: array<int, list<string>>, kept: int}>
     */
    private function ordersMoved(string $path, array $ids, string $before, string $after): Result
    {
        $series = $this->titles->seriesUnder($path);
        if ($series->isFailure()) {
            return $series;
        }
        $ids = array_values(array_intersect($series->getValue(), $ids));
        $moved = [];
        $kept = [];
        foreach ($this->requests->services() as $service) {
            $was = $this->orders->resolve($service, $ids, libraryOrder: $before);
            if ($was->isFailure()) {
                return $was;
            }
            $then = $this->orders->resolve($service, $ids, libraryOrder: $after);
            if ($then->isFailure()) {
                return $then;
            }
            foreach ($then->getValue() as $id => $order) {
                if (($was->getValue()[$id] ?? null)?->requestKey() !== $order->requestKey()) {
                    $moved[$id][] = $service;
                }
                if (!in_array($order->source, [EpisodeOrderSource::Library, EpisodeOrderSource::Default], true)) {
                    $kept[$id] = true;
                }
            }
        }

        return Result::successWithArray(['moved' => $moved, 'kept' => count($kept)], 'Episode orders compared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<MetadataChoicePart> $parts
     * @param array<int, MetadataChoices> $own
     * @return array<string, int>
     */
    private static function kept(array $parts, array $own): array
    {
        $kept = [];
        foreach ($parts as $part) {
            $count = $part === MetadataChoicePart::EpisodeOrder ? 0 : count(array_filter($own, static fn(MetadataChoices $choices): bool => match ($part) {
                MetadataChoicePart::FirstSource          => $choices->firstSource !== null,
                MetadataChoicePart::Language             => $choices->providerLanguage !== null,
                MetadataChoicePart::CertificationCountry => $choices->certificationCountry !== null,
                default                                  => $choices->useOriginalTitle !== null,
            }));
            if ($count > 0) {
                $kept[$part->value] = $count;
            }
        }

        return $kept;
    }

    /** @return Result<LibraryPathMetadataPlan> */
    private static function planned(LibraryPathMetadataPlan $plan): Result
    {
        return Result::successWithObject($plan, 'Path choices compared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
