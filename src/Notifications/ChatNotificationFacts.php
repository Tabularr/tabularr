<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\AppVersion;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\ListWords;
use App\Core\Utils\RunSentence;
use App\Core\Utils\TitleYear;

/**
 * Reads the subject, the facts, the template values and the extra links of one event's chat
 * message from the envelope's `data`.
 *
 * Every value is plain text, and each sender escapes and cuts it for its service. A fact the
 * envelope cannot fill is left out, so an envelope written before a field existed still sends.
 * A fact's name is what a template writes and what a target's choices hide, and
 * {@see FACTS} holds the label a message shows for it.
 */
final class ChatNotificationFacts
{
    /** The Started By name of each run origin that is not a connection type, as a job's v1 `origin` spells it. */
    public const array STARTED_BY = [
        'manual'           => 'You',
        'search_bar'       => 'You',
        'schedule_manual'  => 'You',
        'scan_all'         => 'You',
        'read_detailed_retry' => 'You',
        'cli'              => 'Command Line',
        'watch'            => 'File Watcher',
        'recent_changes'   => 'Get Recent Changes from Managers and Servers',
        'schedule'         => 'Schedule',
        'schedule_catchup' => 'Schedule',
        'external'         => 'API',
        'script'           => 'Trigger',
        'auto'             => AppVersion::NAME,
        'auto_missing'     => AppVersion::NAME,
    ];

    /**
     * The facts each event can show, in the order a message shows them, by the name a
     * template writes with the label a message shows.
     */
    public const array FACTS = [
        'task.finished'    => ['started_by' => 'Started By', 'duration' => 'Duration', 'files' => 'Files', 'target' => 'Target', 'error' => 'Error'],
        'task.failed'      => ['started_by' => 'Started By', 'duration' => 'Duration', 'files' => 'Files', 'target' => 'Target', 'error' => 'Error'],
        'file.changed'     => ['task' => 'Task', 'change' => 'Change', 'size' => 'Size', 'library' => 'Library'],
        'title.added'      => ['kind' => 'Kind', 'runtime' => 'Runtime', 'rated' => 'Rated', 'genres' => 'Genres', 'ratings' => 'Ratings', 'library' => 'Library'],
        'scan.finished'    => ['started_by' => 'Started By', 'duration' => 'Duration', 'files' => 'Files', 'titles_added' => 'Titles Added', 'library' => 'Library', 'folder' => 'Folder'],
        'health.alert'     => ['severity' => 'Severity', 'details' => 'Details'],
        'episode.mismatch' => ['media_server' => 'Media Server', 'series' => 'Series', 'another' => 'Shows Another Episode', 'not_matched' => 'Not Matched'],
        'update.available' => ['latest' => 'Latest', 'running' => 'Running', 'channel' => 'Channel'],
    ];

    /**
     * The names a template can write for each event beside its facts, which no fact shows. A
     * file change counts and names its files, one for a single change and the run's for a
     * summary.
     */
    public const array TEMPLATE_NAMES = [
        'file.changed' => ['file_count', 'file_names'],
    ];

    /** The title of a run's file changes sent as one message, in place of the option name. */
    public const string SUMMARY_TITLE = 'Files Changed by Task';

    /** How a run's summary counts each change, as in "1,997 renamed, 3 moved". */
    public const array SUMMARY_CHANGES = [
        'content_replaced'       => 'rewritten',
        'renamed'                => 'renamed',
        'moved'                  => 'moved',
        'trashed'                => 'moved to the trash',
        'sidecar_added'          => 'added beside',
        'independent_added'      => 'added',
        'split_into_independent' => 'split',
        'aux_consumed'           => 'removed',
    ];

    /** The Change name of each `file.changed` change. */
    public const array CHANGES = [
        'content_replaced'       => 'Rewritten',
        'renamed'                => 'Renamed',
        'moved'                  => 'Moved',
        'trashed'                => 'Moved to Trash',
        'sidecar_added'          => 'File Added Beside',
        'independent_added'      => 'Added',
        'split_into_independent' => 'Split',
        'aux_consumed'           => 'Removed',
    ];

    /**
     * What the title names after the option name, or "" when the event names nothing.
     *
     * @param array<mixed> $data
     */
    public static function subject(?NotificationEventType $type, array $data): string
    {
        return match ($type) {
            NotificationEventType::TaskFinished,
            NotificationEventType::TaskFailed,
            NotificationEventType::ScanFinished => self::taskName(self::object($data, 'job')),
            NotificationEventType::FileChanged => self::isSummary($data) ? trim(Cast::toString($data['taskName'] ?? '')) : self::fileSubject($data),
            NotificationEventType::TitleAdded => self::titleName(self::object($data, 'title')),
            NotificationEventType::HealthAlert => trim(Cast::toString(self::object($data, 'issue')['title'] ?? '')),
            NotificationEventType::EpisodeMismatch => trim(Cast::toString($data['mediaServer'] ?? '')),
            NotificationEventType::UpdateAvailable => trim(Cast::toString($data['latestVersion'] ?? '')),
            NotificationEventType::Test => trim(Cast::toString(self::object($data, 'target')['name'] ?? '')),
            default => '',
        };
    }

    /**
     * The event's facts in the order a message shows them, leaving out an empty one, one that
     * repeats the subject, and one `$hidden` names.
     *
     * @param array<mixed> $data
     * @param list<string> $hidden The names of the facts the target turned off.
     * @return list<ChatFact>
     */
    public static function facts(?NotificationEventType $type, array $data, string $message, array $hidden = []): array
    {
        $labels = $type !== null ? self::FACTS[$type->value] ?? [] : [];
        $subject = self::subject($type, $data);

        $kept = [];
        foreach (self::factValues($type, $data, $message) as $name => $value) {
            $value = trim($value);
            if ($value !== '' && $value !== $subject && isset($labels[$name]) && !in_array($name, $hidden, true)) {
                $kept[] = new ChatFact($labels[$name], $value);
            }
        }

        return $kept;
    }

    /**
     * Every value a template can name: the sentence as `message`, the title's subject as
     * `subject`, each fact by its name and each of {@see TEMPLATE_NAMES}, '' where the event
     * leaves it empty.
     *
     * @param array<mixed> $data
     * @return array<string, string>
     */
    public static function values(?NotificationEventType $type, array $data, string $message): array
    {
        $values = ['message' => trim($message), 'subject' => self::subject($type, $data)];
        foreach (self::factValues($type, $data, $message) as $name => $value) {
            $values[$name] = trim($value);
        }
        if ($type === NotificationEventType::FileChanged) {
            $values = [...$values, ...self::fileNames($data)];
        }

        return $values;
    }

    /**
     * A file change's `file_count` and `file_names`: one and the file's name for a single
     * change, and the run's count and first names for a summary.
     *
     * @param array<mixed> $data
     * @return array{file_count: string, file_names: string}
     */
    private static function fileNames(array $data): array
    {
        if (!self::isSummary($data)) {
            $name = trim(Cast::toString($data['fileName'] ?? ''));

            return ['file_count' => $name === '' ? '' : '1', 'file_names' => $name];
        }
        $summary = self::object($data, 'summary');
        $files = Cast::toInt($summary['files'] ?? 0);

        return [
            'file_count' => $files > 0 ? CountFormatter::format($files) : '',
            'file_names' => ListWords::namedAndMore(Cast::toStringList($summary['fileNames'] ?? null), $files),
        ];
    }

    /**
     * Whether the data is a run's file changes sent as one message, which only a chat or push
     * target receives.
     *
     * @param array<mixed> $data
     */
    public static function isSummary(array $data): bool
    {
        return is_array($data['summary'] ?? null);
    }

    /**
     * Each fact the event carries, by its name.
     *
     * @param array<mixed> $data
     * @return array<string, string>
     */
    private static function factValues(?NotificationEventType $type, array $data, string $message): array
    {
        return match ($type) {
            NotificationEventType::TaskFinished, NotificationEventType::TaskFailed => self::taskFacts($data, $message),
            NotificationEventType::ScanFinished => self::scanFacts($data),
            NotificationEventType::FileChanged => self::isSummary($data) ? self::summaryFacts($data) : self::fileFacts($data),
            NotificationEventType::TitleAdded => self::titleFacts($data),
            NotificationEventType::HealthAlert => [
                'severity' => ucfirst(Cast::toString(self::object($data, 'issue')['severity'] ?? '')),
                'details'  => Cast::toString(self::object($data, 'issue')['message'] ?? ''),
            ],
            NotificationEventType::EpisodeMismatch => [
                'media_server' => Cast::toString($data['mediaServer'] ?? ''),
                'series'       => CountFormatter::format(Cast::toInt($data['series'] ?? 0)),
                'another'      => Cast::toInt($data['anotherEpisode'] ?? 0) > 0 ? CountFormatter::format(Cast::toInt($data['anotherEpisode'])) : '',
                'not_matched'  => Cast::toInt($data['notMatched'] ?? 0) > 0 ? CountFormatter::format(Cast::toInt($data['notMatched'])) : '',
            ],
            NotificationEventType::UpdateAvailable => [
                'latest'  => Cast::toString($data['latestVersion'] ?? ''),
                'running' => Cast::toString($data['currentVersion'] ?? ''),
                'channel' => ucfirst(Cast::toString($data['channel'] ?? '')),
            ],
            default => [],
        };
    }

    /**
     * The public pages a message links beside the app: a title's IMDb and TMDB pages, and an
     * update's release notes.
     *
     * @param array<mixed> $data
     * @return list<ChatLink>
     */
    public static function links(?NotificationEventType $type, array $data): array
    {
        $links = [];
        if ($type === NotificationEventType::TitleAdded) {
            $title = self::object($data, 'title');
            $imdbId = Cast::toString($title['imdbId'] ?? '');
            if (preg_match('/^tt\d+$/', $imdbId) === 1) {
                $links[] = new ChatLink('IMDb', 'https://www.imdb.com/title/' . $imdbId . '/');
            }
            $tmdbId = Cast::toPositiveIntOrNull($title['tmdbId'] ?? null);
            if ($tmdbId !== null) {
                $links[] = new ChatLink('TMDB', 'https://www.themoviedb.org/' . (self::kind($title) === MediaKind::Series ? 'tv' : 'movie') . '/' . $tmdbId);
            }
        }
        $notes = Cast::toString($data['notesUrl'] ?? '');
        if ($type === NotificationEventType::UpdateAvailable && preg_match('#^https?://\S+$#i', $notes) === 1) {
            $links[] = new ChatLink('Release Notes', $notes);
        }

        return $links;
    }

    /**
     * @param array<mixed> $data
     * @return array<string, string>
     */
    private static function taskFacts(array $data, string $message): array
    {
        $job = self::object($data, 'job');
        $counts = self::object($job, 'counts');
        $total = Cast::toInt($counts['total'] ?? 0);
        $files = '';
        if ($total > 0) {
            $parts = [($job['dryRun'] ?? false) === true
                ? CountFormatter::format(Cast::toInt($counts['wouldChange'] ?? 0)) . ' would change of ' . CountFormatter::format($total)
                : CountFormatter::format(Cast::toInt($counts['changed'] ?? 0)) . ' changed of ' . CountFormatter::format($total)];
            foreach (['failed' => 'failed', 'skipped' => 'skipped'] as $key => $word) {
                $count = Cast::toInt($counts[$key] ?? 0);
                if ($count > 0) {
                    $parts[] = CountFormatter::format($count) . ' ' . $word;
                }
            }
            $files = implode(', ', $parts);
        }
        $paths = Cast::toStringList($data['targetPathsAfterRun'] ?? null);
        $targets = Cast::toStringList($job['targetPaths'] ?? null);
        $error = trim(Cast::toString($job['errorMessage'] ?? ''));

        return [
            'started_by' => self::startedBy($job),
            'duration'   => self::duration($job),
            'files'      => $files,
            'target'     => self::firstTarget($paths !== [] ? $paths : $targets, $targets, self::object($data, 'stagedCopyVideos')),
            'error'      => $error !== trim($message) ? RunSentence::shown($error) : '',
        ];
    }

    /**
     * @param array<mixed> $data
     * @return array<string, string>
     */
    private static function scanFacts(array $data): array
    {
        $job = self::object($data, 'job');
        $counts = self::object($data, 'counts');
        $parts = [CountFormatter::format(Cast::toInt($counts['filesScanned'] ?? 0)) . ' scanned'];
        $words = ['filesAdded' => 'added', 'filesChanged' => 'changed', 'filesRenamed' => 'renamed', 'filesMoved' => 'moved', 'filesMissing' => 'missing'];
        foreach ($words as $key => $word) {
            $count = Cast::toInt($counts[$key] ?? 0);
            if ($count > 0) {
                $parts[] = CountFormatter::format($count) . ' ' . $word;
            }
        }
        $titlesAdded = Cast::toInt($counts['titlesAdded'] ?? 0);
        $libraries = [];
        foreach (Cast::toList($data['libraries'] ?? null) as $library) {
            $name = is_array($library) ? trim(Cast::toString($library['name'] ?? '')) : '';
            if ($name !== '') {
                $libraries[] = $name;
            }
        }

        return [
            'started_by'   => self::startedBy($job),
            'duration'     => self::duration($job),
            'files'        => $counts === [] ? '' : implode(', ', $parts),
            'titles_added' => $titlesAdded > 0 ? CountFormatter::format($titlesAdded) : '',
            'library'      => ListWords::firstAndMore($libraries),
            'folder'       => self::firstPath(Cast::toStringList($job['targetPaths'] ?? null)),
        ];
    }

    /**
     * @param array<mixed> $data
     * @return array<string, string>
     */
    private static function fileFacts(array $data): array
    {
        $files = Cast::toList($data['files'] ?? null);
        $first = is_array($files[0] ?? null) ? $files[0] : [];
        $size = Cast::toIntOrNull($first['sizeBytes'] ?? null);
        $change = Cast::toString($data['change'] ?? '');

        return [
            'task'    => Cast::toString($data['taskName'] ?? ''),
            'change'  => self::CHANGES[$change] ?? $change,
            'size'    => $size === null ? '' : (new ByteFormatter())->format($size),
            'library' => Cast::toString(self::object($data, 'library')['name'] ?? ''),
        ];
    }

    /**
     * A run's file changes as one message: the task, and a count of each change. A summary
     * names no size or library.
     *
     * @param array<mixed> $data
     * @return array<string, string>
     */
    private static function summaryFacts(array $data): array
    {
        $parts = [];
        foreach (self::object(self::object($data, 'summary'), 'changes') as $change => $count) {
            $count = Cast::toInt($count);
            if ($count > 0) {
                $parts[] = CountFormatter::format($count) . ' ' . (self::SUMMARY_CHANGES[$change] ?? Cast::toString($change));
            }
        }

        return [
            'task'    => Cast::toString($data['taskName'] ?? ''),
            'change'  => implode(', ', $parts),
            'size'    => '',
            'library' => '',
        ];
    }

    /**
     * @param array<mixed> $data
     * @return array<string, string>
     */
    private static function titleFacts(array $data): array
    {
        $title = self::object($data, 'title');
        $seconds = Cast::toFloatOrNull($title['durationSeconds'] ?? null);
        $ratings = self::object($title, 'ratings');
        $scores = [];
        foreach (['imdb' => 'IMDb %s', 'tmdb' => 'TMDB %s', 'rottenTomatoesCritic' => 'Rotten Tomatoes %s%%'] as $key => $format) {
            $score = Cast::toFloatOrNull($ratings[$key] ?? null);
            if ($score !== null) {
                $scores[] = sprintf($format, rtrim(rtrim(number_format($score, 1, '.', ''), '0'), '.'));
            }
        }

        return [
            'kind'    => self::kind($title)?->titleLabel() ?? '',
            'runtime' => $seconds !== null && $seconds >= 60 ? DurationFormatter::runtime($seconds) : '',
            'rated'   => Cast::toString($title['certification'] ?? ''),
            'genres'  => implode(', ', Cast::toStringList($title['genres'] ?? null)),
            'ratings' => implode(', ', $scores),
            'library' => Cast::toString(self::object($data, 'library')['name'] ?? ''),
        ];
    }

    /**
     * The title and its episodes, such as "Mushi-Shi (2005) S01E26", or the title and year.
     *
     * @param array<mixed> $data
     */
    private static function fileSubject(array $data): string
    {
        $title = self::object($data, 'title');
        $name = self::titleName($title);
        if ($name === '' || self::kind($title) !== MediaKind::Series) {
            return $name;
        }
        $codes = [];
        foreach (Cast::toList($data['entries'] ?? null) as $entry) {
            $season = is_array($entry) ? Cast::toIntOrNull($entry['volumeNumber'] ?? null) : null;
            $episode = is_array($entry) ? Cast::toIntOrNull($entry['number'] ?? null) : null;
            if ($season !== null && $episode !== null) {
                $codes[] = [$season, $episode];
            }
        }

        return trim($name . ' ' . EpisodeCode::ofFile($codes));
    }

    /** @param array<mixed> $title */
    private static function kind(array $title): ?MediaKind
    {
        return MediaKind::fromTitleKind(Cast::toStringOrNull($title['kind'] ?? null));
    }

    /** @param array<mixed> $title */
    private static function titleName(array $title): string
    {
        $name = trim(Cast::toString($title['name'] ?? ''));
        $year = Cast::toPositiveIntOrNull($title['year'] ?? null);

        return TitleYear::name($name, $year);
    }

    /** @param array<mixed> $job */
    private static function taskName(array $job): string
    {
        $name = trim(Cast::toString($job['taskName'] ?? ''));

        return $name !== '' ? $name : trim(Cast::toString($job['taskKey'] ?? ''));
    }

    /**
     * Who started the run, from the job's origin, with a caller's label that differs from it
     * in parentheses, as in "API (servarr)". The label never names the starter, so an API call
     * labeled `manual` reads "API (manual)". An envelope with no origin leaves the fact out.
     *
     * @param array<mixed> $job
     */
    private static function startedBy(array $job): string
    {
        $origin = trim(Cast::toString($job['origin'] ?? ''));
        if ($origin === '') {
            return '';
        }
        $name = self::STARTED_BY[$origin] ?? ConnectionTypeCatalog::label($origin);
        $label = trim(Cast::toString($job['triggerSource'] ?? ''));

        return $label !== '' && $label !== $origin ? $name . ' (' . $label . ')' : $name;
    }

    /** @param array<mixed> $job */
    private static function duration(array $job): string
    {
        $started = strtotime(Cast::toString($job['startedAt'] ?? ''));
        $finished = strtotime(Cast::toString($job['finishedAt'] ?? ''));
        if ($started === false || $finished === false || $finished < $started) {
            return '';
        }

        return $finished === $started ? 'Under 1 second' : DurationFormatter::words($finished - $started);
    }

    /**
     * The first of `$paths` and "and N more", as {@see firstPath()} names them, except that a target that is a copy
     * of a video that waits in Staged Files is named by its video and the page, because the copy waits under a name
     * Tabularr gave it, which a person does not know. `$targets` are the run's target paths in the order of
     * `$paths`, and `$videos` the video of each copy by its target path.
     *
     * @param list<string> $paths
     * @param list<string> $targets
     * @param array<mixed> $videos
     */
    private static function firstTarget(array $paths, array $targets, array $videos): string
    {
        $video = Cast::toString($videos[$targets[0] ?? ''] ?? '');
        if ($video === '') {
            return self::firstPath($paths);
        }

        return ListWords::namedAndMore([self::firstPath([$video]) . ' in Staged Files'], count($paths));
    }

    /**
     * The first path's last segment and a count of the rest, as in "ANIME and 20 more".
     *
     * @param list<string> $paths
     */
    private static function firstPath(array $paths): string
    {
        $names = array_map(static function (string $path): string {
            $trimmed = rtrim($path, '/\\');
            $cut = max((int) strrpos($trimmed, '/'), (int) strrpos($trimmed, '\\'));

            return $cut > 0 || str_starts_with($trimmed, '/') ? substr($trimmed, $cut + 1) : $trimmed;
        }, $paths);

        return ListWords::firstAndMore($names, 1);
    }

    /**
     * A nested object of the data, or an empty array when it is absent or not an object.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function object(array $data, string $key): array
    {
        return is_array($data[$key] ?? null) ? $data[$key] : [];
    }
}
