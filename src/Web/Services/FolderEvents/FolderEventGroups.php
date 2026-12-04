<?php

declare(strict_types=1);

namespace App\Web\Services\FolderEvents;

use App\Config\SettingsRegistry;

/**
 * Puts a folder's events into groups, newest first.
 *
 * A job's events of one kind are one group. No file row names its scan, so events without a
 * job are one scan's while each follows the last within
 * {@see SettingsRegistry::FOLDER_EVENTS_SCAN_GAP_SECONDS}.
 */
final class FolderEventGroups
{
    /**
     * @param list<FolderEvent> $events
     * @return list<FolderEventGroup>
     */
    public static function from(array $events): array
    {
        usort($events, static fn(FolderEvent $a, FolderEvent $b): int => [$a->at, $a->fileId()] <=> [$b->at, $b->fileId()]);
        /** @var list<non-empty-list<FolderEvent>> $groups */
        $groups = [];
        $open = [];
        foreach ($events as $event) {
            $run = implode('|', [$event->kind->value, $event->jobId ?? 0, $event->taskKey, $event->reason]);
            $index = $open[$run] ?? null;
            if ($index !== null) {
                $last = $groups[$index][count($groups[$index]) - 1];
                if ($event->jobId !== null || $event->at - $last->at <= SettingsRegistry::FOLDER_EVENTS_SCAN_GAP_SECONDS) {
                    $groups[$index][] = $event;

                    continue;
                }
            }
            $open[$run] = count($groups);
            $groups[] = [$event];
        }

        $built = [];
        $earliest = $events[0]->at ?? 0;
        $addedSeen = false;
        foreach ($groups as $group) {
            // What the folder already held when it was first scanned. Its files can be years
            // old, so it does not read as files found then.
            $isAdded = !$addedSeen && $group[0]->kind === FolderEventKind::Found && $group[0]->at === $earliest;
            $addedSeen = $addedSeen || $isAdded;
            $built[] = new FolderEventGroup($isAdded ? FolderEventKind::Added : $group[0]->kind, $group);
        }
        usort($built, self::newestFirst(...));

        return $built;
    }

    /**
     * The groups after a cursor, which is the last group already shown. A group newer than the
     * cursor arrived since, so it is left for the next time the history opens.
     *
     * @param list<FolderEventGroup> $groups newest first
     * @return list<FolderEventGroup>
     */
    public static function after(array $groups, int $at, string $key): array
    {
        return array_values(array_filter(
            $groups,
            static fn(FolderEventGroup $group): bool => $group->lastAt() < $at || ($group->lastAt() === $at && $group->key() < $key),
        ));
    }

    private static function newestFirst(FolderEventGroup $a, FolderEventGroup $b): int
    {
        return [$b->lastAt(), $b->key()] <=> [$a->lastAt(), $a->key()];
    }
}
