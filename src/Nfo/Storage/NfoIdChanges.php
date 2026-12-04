<?php

declare(strict_types=1);

namespace App\Nfo\Storage;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\MetadataProvider\MetadataProviderIdChanges;

/**
 * Tells the metadata providers and the merge which titles' NFO files name other ids than before, and the
 * providers which name another episode order.
 *
 * The titles are those of the files, and those another file names the same id for, because a repeated
 * id is no title's. A title's other files count too, because a file that takes over leaves their ids
 * behind. Everything is owed in the transaction of the write, so a process that ends right after it
 * loses nothing.
 *
 * @phpstan-import-type FileIds from NfoTitleIdRepository
 */
class NfoIdChanges
{
    public function __construct(
        private readonly NfoTitleIdRepository $ids,
        private readonly MetadataProviderIdChanges $providers,
        private readonly MediaTitleOwedMergeRepository $owedMerges,
    ) {}

    /**
     * Runs a write of the files' values, and owes what their ids changed. It is called inside the
     * write's transaction, and a failure is the caller's to roll back.
     *
     * @template T
     * @param list<int> $fileIds
     * @param callable(): Result<T> $write
     * @return Result<T>
     */
    public function around(array $fileIds, callable $write): Result
    {
        $before = $this->ids->ofFiles($fileIds);
        if ($before->isFailure()) {
            return $before;
        }
        $written = $write();
        if ($written->isFailure()) {
            return $written;
        }
        $after = $this->ids->ofFiles($fileIds);
        if ($after->isFailure()) {
            return $after;
        }
        if ($after->getValue() === $before->getValue()) {
            return $written;
        }
        $owed = $this->owe($before->getValue(), $after->getValue());

        return $owed->isFailure() ? $owed : $written;
    }

    /**
     * Owes a fetch to each title the write gave or took an id, but for one whose row no file replaces,
     * and a merge to each title whose file names the same id, because an id two files name is neither
     * title's.
     *
     * @param list<FileIds> $before
     * @param list<FileIds> $now
     * @return Result<null>
     */
    private function owe(array $before, array $now): Result
    {
        $about = array_values(array_unique(array_filter(array_column([...$before, ...$now], 'title'), is_int(...))));
        $others = $this->ids->ofTitles($about);
        if ($others->isFailure()) {
            return $others;
        }
        $orders = $this->oweOrders($before, $now);
        if ($orders->isFailure()) {
            return $orders;
        }
        $titles = [];
        $ids = [];
        $named = [];
        foreach ([...$before, ...$now, ...$others->getValue()] as $row) {
            if ($row['title'] !== null) {
                $titles[$row['title']] ??= [];
            }
            foreach (['tmdb', 'tvdb', 'imdb'] as $scheme) {
                if ($row[$scheme] !== null) {
                    $ids[$scheme][] = $row[$scheme];
                    $named[$row['kind']][$scheme][] = $row[$scheme];
                }
            }
        }
        foreach ($now as $row) {
            foreach (['tmdb', 'tvdb', 'imdb'] as $scheme) {
                if ($row['title'] !== null && $row[$scheme] !== null) {
                    $titles[$row['title']][$scheme][] = $row[$scheme];
                }
            }
        }
        if ($ids === []) {
            return Result::success('', LogLevel::Debug);
        }
        $sharing = $this->ids->titlesSharing(array_keys($titles), $ids);
        if ($sharing->isFailure()) {
            return $sharing;
        }
        $fetches = $this->providers->nfoIdsChanged($sharing->getValue(), $titles);

        return $fetches->isFailure() ? $fetches : $this->oweMerges($named, $titles);
    }

    /**
     * Owes a fetch to each title whose file names another order, in which the provider then lists its
     * episodes. One that stands on the same order is not asked for it.
     *
     * @param list<FileIds> $before
     * @param list<FileIds> $now
     * @return Result<null>
     */
    private function oweOrders(array $before, array $now): Result
    {
        $was = self::ordersOf($before);
        $is = self::ordersOf($now);
        $moved = array_filter(array_keys($was + $is), static fn(int $titleId): bool => ($was[$titleId] ?? '') !== ($is[$titleId] ?? ''));

        return $this->providers->nfoOrdersChanged(array_values($moved));
    }

    /**
     * @param list<FileIds> $rows
     * @return array<int, string> the order each title's file names
     */
    private static function ordersOf(array $rows): array
    {
        $orders = [];
        foreach ($rows as $row) {
            if ($row['title'] !== null && $row['order'] !== '') {
                $orders[$row['title']] = $row['order'];
            }
        }

        return $orders;
    }

    /**
     * @param array<string, array<string, list<string>>> $named the ids by kind of title and scheme
     * @param array<int, array<string, list<string>>> $own the titles the write itself owes a merge
     * @return Result<null>
     */
    private function oweMerges(array $named, array $own): Result
    {
        foreach ($named as $kind => $ids) {
            $titles = $this->ids->titlesNaming($kind, $ids);
            if ($titles->isFailure()) {
                return $titles;
            }
            $owed = $this->owedMerges->owe(array_values(array_diff($titles->getValue(), array_keys($own))));
            if ($owed->isFailure()) {
                return $owed;
            }
        }

        return Result::success('', LogLevel::Debug);
    }
}
