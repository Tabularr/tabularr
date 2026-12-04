<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ListWords;
use App\Library\Extensions\FileTypeService;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Config\Icon;
use App\Web\Services\FolderEvents\FolderEvent;
use App\Web\Services\FolderEvents\FolderEventGroup;
use App\Web\Services\FolderEvents\FolderEventKind;
use App\Web\Services\FolderEvents\FolderEventScope;

/**
 * The rows of a folder's events as a person reads them: what happened, to which files, when,
 * and the log of the run that did it while that is kept.
 *
 * @phpstan-type FileLine array{old: string, name: string, detail: string}
 * @phpstan-type EventRow array{key: string, status: string, tone: BadgeTone, label: string, icon: string, tags: list<string>, task: string, task_is_lead: bool, count: string, where: string, line: FileLine|null, time: string, log_job_id: int, date: string}
 */
final class FolderEventsPresenter
{
    /** How a category of files reads beside its count. */
    private const array NOUNS = [
        FileTypeService::CATEGORY_VIDEO => ['video', 'videos'],
        FileTypeService::CATEGORY_AUDIO => ['audio file', 'audio files'],
        FileTypeService::CATEGORY_SUBTITLE => ['subtitle', 'subtitles'],
        FileTypeService::CATEGORY_IMAGE => ['image', 'images'],
        FileTypeService::CATEGORY_TEXT => ['text file', 'text files'],
    ];

    public function __construct(
        private readonly TaskRegistry $taskRegistry,
        private readonly DateFormatterFactory $dateFormatterFactory,
    ) {}

    /**
     * @param list<FolderEventGroup> $groups
     * @param list<int> $jobsWithLogs
     * @return list<EventRow>
     */
    public function rows(array $groups, FolderEventScope $scope, array $jobsWithLogs): array
    {
        $dates = $this->dateFormatterFactory->create();
        $rows = [];
        foreach ($groups as $group) {
            [$status, $tone, $label, $icon] = $this->look($group);
            $fileCount = $group->fileCount();
            $task = $this->taskLabel($group);
            $first = $dates->dateAndTime($group->firstAt());
            $last = $dates->dateAndTime($group->lastAt());
            $jobId = $group->jobId() ?? 0;
            $rows[] = [
                'key'          => $group->key(),
                'status'       => $status,
                'tone'         => $tone,
                'label'        => $label,
                'icon'         => $icon,
                'tags'         => $group->kind === FolderEventKind::Tagged ? self::tags($group) : [],
                'task'         => $task,
                'task_is_lead' => in_array($group->kind, [FolderEventKind::Task, FolderEventKind::Trashed, FolderEventKind::Consumed], true),
                'count'        => $fileCount > 1 ? CountFormatter::withNoun($fileCount, 'file', 'files') : '',
                'where'        => $fileCount > 1 ? self::where($group, $scope) : '',
                'line'         => $fileCount > 1 ? null : $this->line($group->events[count($group->events) - 1], $scope),
                'time'         => self::span($first, $last),
                'log_job_id'   => in_array($jobId, $jobsWithLogs, true) ? $jobId : 0,
                'date'         => $last['date'] ?? '',
            ];
        }

        return $rows;
    }

    /**
     * The files of one group, one line per file and change.
     *
     * @param list<FolderEvent> $events
     * @return list<FileLine>
     */
    public function lines(array $events, FolderEventScope $scope): array
    {
        return array_map(fn(FolderEvent $event): array => $this->line($event, $scope), $events);
    }

    /** @return array{string, BadgeTone, string, string} the status class, the badge's tone and word, and the icon */
    private function look(FolderEventGroup $group): array
    {
        return match ($group->kind) {
            FolderEventKind::Added => ['live', BadgeTone::Success, 'Added to library', Icon::AddedItem->classes()],
            FolderEventKind::Found => ['live', BadgeTone::Success, 'Found', Icon::AddedItem->classes()],
            FolderEventKind::Returned => ['live', BadgeTone::Success, 'Came back', Icon::AddedItem->classes()],
            FolderEventKind::Missing => ['missing', BadgeTone::Neutral, 'Missing', Icon::MissingFromDisk->classes()],
            FolderEventKind::Moved => ['moved', BadgeTone::Warning, 'Moved', 'fa-solid fa-arrow-right-arrow-left'],
            FolderEventKind::Renamed => ['moved', BadgeTone::Warning, 'Renamed', Icon::RenamedFile->classes()],
            FolderEventKind::Replaced => ['replaced', BadgeTone::Info, 'Replaced', 'fa-solid fa-rotate'],
            FolderEventKind::Changed => ['replaced', BadgeTone::Info, 'Changed on disk', Icon::ChangedTo->classes()],
            FolderEventKind::Task => ['task', BadgeTone::Accent, 'Changed', Icon::TaskFallback->classes()],
            FolderEventKind::Tagged => ['task', BadgeTone::Accent, 'Tagged', Icon::Tag->classes()],
            FolderEventKind::Trashed => ['removed', BadgeTone::Danger, 'Trashed', Icon::DeleteItem->classes()],
            FolderEventKind::Restored => ['live', BadgeTone::Success, 'Restored', Icon::RestoreVersion->classes()],
            FolderEventKind::Consumed => ['replaced', BadgeTone::Info, 'Consumed', 'fa-solid fa-arrows-split-up-and-left'],
            FolderEventKind::Removed => self::removed($group->reason()),
        };
    }

    /** @return array{string, BadgeTone, string, string} */
    private static function removed(string $reason): array
    {
        $word = DeleteReasonVocabulary::of($reason);
        $tone = match ($word['key']) {
            'moved' => BadgeTone::Warning,
            'replaced' => BadgeTone::Info,
            'missing' => BadgeTone::Neutral,
            default => BadgeTone::Danger,
        };

        return [$word['key'], $tone, $word['label'], $word['icon']];
    }

    private function taskLabel(FolderEventGroup $group): string
    {
        $taskKey = $group->taskKey();
        if ($taskKey !== '') {
            return $this->taskRegistry->labelFor($taskKey);
        }
        $jobId = $group->jobId() ?? 0;
        if ($jobId > 0) {
            return 'Job #' . $jobId;
        }

        return $group->kind === FolderEventKind::Task ? 'Unknown task' : '';
    }

    /** @return list<string> */
    private static function tags(FolderEventGroup $group): array
    {
        $tags = array_unique(array_filter(array_map(static fn(FolderEvent $event): string => $event->detail, $group->events), static fn(string $tag): bool => $tag !== ''));
        sort($tags, SORT_NATURAL | SORT_FLAG_CASE);

        return $tags;
    }

    /** The folder a group's files are in, or how many, and how many files of each type. */
    private static function where(FolderEventGroup $group, FolderEventScope $scope): string
    {
        $folders = [];
        $types = [];
        $seen = [];
        foreach ($group->events as $event) {
            $file = $event->file();
            if ($file === null || isset($seen[$file->id])) {
                continue;
            }
            $seen[$file->id] = true;
            $folders[self::folderOf(self::relative($file->path, $scope->path, $scope))] = true;
            $types[$file->category()] = ($types[$file->category()] ?? 0) + 1;
        }
        arsort($types);
        $counts = [];
        foreach ($types as $type => $count) {
            $counts[] = CountFormatter::withNoun($count, ...(self::NOUNS[$type] ?? ['other file', 'other files']));
        }
        $place = count($folders) === 1 ? (string) array_key_first($folders) : CountFormatter::withNoun(count($folders), 'folder', 'folders');

        return implode(' · ', array_filter([$place, ListWords::joined($counts)], static fn(string $part): bool => $part !== ''));
    }

    /** @return FileLine */
    private function line(FolderEvent $event, FolderEventScope $scope): array
    {
        $isPair = in_array($event->kind, [FolderEventKind::Moved, FolderEventKind::Renamed, FolderEventKind::Replaced, FolderEventKind::Task], true);
        $old = $event->old !== null ? self::relative($event->old->path, $scope->titlePath, $scope) : '';
        $new = $event->new !== null ? self::relative($event->new->path, $scope->titlePath, $scope) : $old;
        // A change that kept its folder shows the two names alone.
        if ($old !== '' && self::folderOf($old) === self::folderOf($new)) {
            $old = self::nameOf($old);
            $new = self::nameOf($new);
        } elseif ($event->old === null || $event->new === null) {
            $new = self::nameOf($new);
        }

        return [
            'old'    => $isPair && $event->new !== null && $old !== $new ? $old : '',
            'name'   => $new,
            'detail' => $event->kind === FolderEventKind::Tagged ? '' : $event->detail,
        ];
    }

    /** A path below a folder. A path outside it reads from the title's, then from where the two part. */
    private static function relative(string $path, string $folder, FolderEventScope $scope): string
    {
        foreach ([$folder, $scope->titlePath] as $base) {
            if (str_starts_with($path, $base . '/')) {
                return substr($path, strlen($base) + 1);
            }
        }
        // A file outside the title is named from the folder where the two paths part, such as
        // the library a title moved from.
        $own = explode('/', $scope->titlePath);
        $segments = explode('/', $path);
        $shared = 0;
        while (isset($own[$shared], $segments[$shared]) && $own[$shared] === $segments[$shared]) {
            $shared++;
        }

        return implode('/', array_slice($segments, $shared));
    }

    private static function folderOf(string $path): string
    {
        $slash = strrpos($path, '/');

        return $slash === false ? '' : substr($path, 0, $slash);
    }

    private static function nameOf(string $path): string
    {
        $slash = strrpos($path, '/');

        return $slash === false ? $path : substr($path, $slash + 1);
    }

    /**
     * @param array{date: string, time: string}|null $first
     * @param array{date: string, time: string}|null $last
     */
    private static function span(?array $first, ?array $last): string
    {
        if ($first === null || $last === null) {
            return $last['time'] ?? '';
        }
        if ($first['date'] !== $last['date']) {
            return $first['date'] . ' ' . $first['time'] . ' – ' . $last['time'];
        }

        return $first['time'] === $last['time'] ? $last['time'] : $first['time'] . ' – ' . $last['time'];
    }
}
