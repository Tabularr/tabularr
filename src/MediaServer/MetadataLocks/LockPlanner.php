<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\EpisodeGuard\ShownEpisodeKind;

/**
 * Says what a run locks of one series or movie on one server.
 *
 * The last sync says which item a file is and whether it is wrong, and the item's page what is locked.
 * An item whose page shows another episode than the sync read is left, and so is one a dry run did not show.
 */
class LockPlanner
{
    /**
     * @param list<LockTarget> $targets
     * @param array<string, string>|null $preview What the dry run showed, by item, null for a run that had none.
     * @return Result<LockPlan>
     */
    public function plan(LockServer $server, array $targets, LockOptions $options, ?array $preview): Result
    {
        $wrong = [ShownEpisodeKind::Another->value => [], ShownEpisodeKind::Unmatched->value => []];
        $anotherWork = false;
        $settled = [];
        $asked = [];
        foreach ($targets as $target) {
            if ($options->skipWrong && $target->anotherWork) {
                $anotherWork = true;
                $settled[$target->path] = true;
            } elseif ($options->skipWrong && $target->wrong !== null) {
                $wrong[$target->wrong->value][$target->remoteId] = $target->shown();
                $settled[$target->path] = true;
            } else {
                $asked[] = $target;
            }
        }
        $read = $server->items(array_values(array_unique(array_map(static fn(LockTarget $target): string => $target->remoteId, $asked))));
        if ($read->isFailure()) {
            return $read;
        }
        $items = $read->getValue();
        $episodes = [];
        $unmatchedMovies = [];
        foreach ($asked as $target) {
            $item = $items[$target->remoteId] ?? null;
            if ($item === null || !$item->kind->isOfAFile() || $item->guid !== $target->guid || !$server->holds($item, $target->path)) {
                continue;
            }
            $settled[$target->path] = true;
            if ($options->skipWrong && !$item->matched() && $item->kind === LockItemKind::Movie) {
                $unmatchedMovies[$item->remoteId] = true;
            } elseif ($options->skipWrong && !$item->matched()) {
                $wrong[ShownEpisodeKind::Unmatched->value][$item->remoteId] = ['text' => $item->code(), 'title' => $item->title];
            } else {
                $episodes[$item->remoteId] = $item;
            }
        }
        $changed = count(array_filter(
            array_unique(array_map(static fn(LockTarget $target): string => $target->path, $asked)),
            static fn(string $path): bool => !isset($settled[$path]),
        ));
        $parents = $options->parents ? $this->parents($server, $episodes, $options->skipWrong) : Result::successWithArray([], '', LogLevel::Debug);
        if ($parents->isFailure()) {
            return $parents;
        }

        $locks = [];
        $already = [];
        $empty = [];
        $unseen = 0;
        foreach ([...array_values($episodes), ...$parents->getValue()] as $item) {
            $fields = [];
            foreach ($options->fields as $field) {
                if ($item->isLocked($field)) {
                    $already[$field->value] = ($already[$field->value] ?? 0) + 1;
                } elseif (trim($item->text($field)) === '') {
                    $empty[$field->value] = ($empty[$field->value] ?? 0) + 1;
                } else {
                    $fields[] = $field;
                }
            }
            if ($fields === []) {
                continue;
            }
            if ($preview !== null && ($preview[self::key($server, $item)] ?? '') !== $item->signature()) {
                $unseen++;
                continue;
            }
            $locks[] = new PlannedLock($item, $fields);
        }

        return Result::successWithObject(new LockPlan(
            $locks,
            $already,
            $empty,
            array_values($wrong[ShownEpisodeKind::Another->value]),
            array_values($wrong[ShownEpisodeKind::Unmatched->value]),
            $anotherWork,
            $changed,
            $unseen,
            array_values(array_unique(array_map(static fn(LockItem $item): string => $item->showId, $episodes))),
            count($unmatchedMovies),
        ), '', LogLevel::Debug);
    }

    /** The name an item has in a preview. */
    public static function key(LockServer $server, LockItem $item): string
    {
        return $server->connection->id . ':' . $server->id . ':' . $item->remoteId;
    }

    /**
     * The seasons and series of these episodes, where the server matched them and they are still theirs.
     * A movie has neither.
     *
     * @param array<array-key, LockItem> $episodes
     * @return Result<list<LockItem>>
     */
    private function parents(LockServer $server, array $episodes, bool $skipWrong): Result
    {
        $expected = [];
        foreach (array_filter($episodes, static fn(LockItem $item): bool => $item->kind === LockItemKind::Episode) as $episode) {
            $expected[$episode->seasonId] = [LockItemKind::Season, $episode->showId, $episode->libraryId];
            $expected[$episode->showId] = [LockItemKind::Show, $episode->showId, $episode->libraryId];
        }
        unset($expected['']);
        $read = $server->items(array_map(strval(...), array_keys($expected)));
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_values(array_filter(
            $read->getValue(),
            static fn(LockItem $item): bool => ($expected[$item->remoteId] ?? null) === [$item->kind, $item->showId, $item->libraryId] && (!$skipWrong || $item->matched()),
        )), '', LogLevel::Debug);
    }
}
