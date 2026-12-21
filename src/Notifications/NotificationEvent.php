<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Core\AppVersion;
use App\Core\Health\HealthIssue;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * One raised event, as the outbox holds it until a flush renders and writes it.
 *
 * It carries the subject's ids rather than its resources, because the payload is rendered at
 * flush, after the work it reports has committed. Each named constructor fixes one type's
 * subject and writes its sentence, so a type and its subject cannot disagree and no event
 * leaves without a sentence. The id is a ULID, the same for every target the event reaches.
 */
final readonly class NotificationEvent
{
    private const string ULID_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /** The sentence for a person, plain, because every target reads it as plain text. */
    public string $message;

    /**
     * @param array<string, mixed> $subject The ids and values the type's payload is rendered from.
     * @param int|null $targetId The one target a `test` event goes to, or null for every subscriber.
     */
    private function __construct(
        public string $id,
        public NotificationEventType $type,
        public string $occurredAt,
        string $message,
        public array $subject,
        public ?int $targetId,
    ) {
        // A name the Events page marks in the sentence is sent as its words alone.
        $this->message = NameMark::plain($message);
    }

    /**
     * A job that ended `completed`, with the sentence the Events page records for it, or the
     * Events page's own fallback when that is blank. The task key, who started it and whether
     * it changed something are what its subscriptions' conditions read, and `$changed` is
     * null when the run's end has not said yet.
     */
    public static function taskFinished(int $jobId, string $taskName, string $sentence = '', string $taskKey = '', bool $startedByPerson = false, ?bool $changed = null): self
    {
        return self::raised(NotificationEventType::TaskFinished, self::sentenceOr($sentence, "'%s' finished.", $taskName), self::taskSubject($jobId, $taskKey, $startedByPerson, $changed));
    }

    /** A job that ended `failed` or `completed_with_errors`, with its Events page sentence. */
    public static function taskFailed(int $jobId, string $taskName, string $sentence = '', string $taskKey = '', bool $startedByPerson = false, ?bool $changed = null): self
    {
        return self::raised(NotificationEventType::TaskFailed, self::sentenceOr($sentence, "'%s' failed.", $taskName), self::taskSubject($jobId, $taskKey, $startedByPerson, $changed));
    }

    /**
     * One durable change a task persisted. The sentence names the file as it is after the run, or
     * the file a split ended, and a rename names the file before it too.
     *
     * @param string $change The change's `MediaMutationKind` value.
     * @param string $fileName The name of the file after the change, or of the file a trash, a removal, or a split ended.
     * @param list<int> $fileIds The versions the change produced, empty for a trash.
     * @param int|null $libraryId The library the file sits in, or null outside every library.
     * @param string $previousName The name before a rename, or "" when the change kept it.
     */
    public static function fileChanged(string $change, int $jobId, string $taskKey, string $taskName, string $fileName, ?int $previousFileId, array $fileIds, ?int $libraryId = null, string $previousName = ''): self
    {
        $sentence = match (true) {
            $change === 'renamed' && $previousName !== '' && $previousName !== $fileName => sprintf("'%s' renamed %s to %s.", $taskName, $previousName, $fileName),
            default => sprintf(match ($change) {
                'content_replaced' => "'%s' rewrote %s.",
                'renamed' => "'%s' renamed %s.",
                'moved' => "'%s' moved %s.",
                'trashed' => "'%s' moved %s to the trash.",
                'sidecar_added', 'independent_added' => "'%s' added %s.",
                'split_into_independent' => "'%s' split %s.",
                'aux_consumed' => "'%s' removed %s.",
                default => "'%s' changed %s.",
            }, $taskName, $fileName),
        };

        return self::raised(NotificationEventType::FileChanged, $sentence, [
            'change'         => $change,
            'jobId'          => $jobId,
            'taskKey'        => $taskKey,
            'taskName'       => $taskName,
            'fileName'       => $fileName,
            'previousFileId' => $previousFileId,
            'fileIds'        => $fileIds,
            'libraryId'      => $libraryId,
        ]);
    }

    /**
     * One run's file changes as a single message for a chat or push target, naming the first
     * files and counting the rest. Its subject is the data it sends, because every value is
     * held already and nothing renders it. A run whose files all belong to one title names
     * it, so the message carries that title's poster.
     *
     * @param list<string> $fileNames The first files the run changed, in order.
     * @param array<string, int> $changes The count of each change kind.
     * @param int|null $titleId The one title of every file, or null when they cover several.
     */
    public static function fileChangeSummary(int $jobId, string $taskKey, string $taskName, int $files, array $fileNames, array $changes, ?int $titleId = null): self
    {
        return self::raised(NotificationEventType::FileChanged, sprintf(
            "'%s' changed %s: %s.",
            $taskName,
            CountFormatter::withNoun($files, 'file', 'files'),
            ListWords::namedAndMore($fileNames, $files),
        ), [
            'jobId'    => $jobId,
            'taskKey'  => $taskKey,
            'taskName' => $taskName,
            'summary'  => ['files' => $files, 'fileNames' => $fileNames, 'changes' => $changes],
            ...($titleId !== null ? ['title' => ['id' => $titleId]] : []),
        ]);
    }

    /** A title a scan added and committed, in the library its subscriptions' conditions read. */
    public static function titleAdded(int $titleId, string $titleName, string $libraryName, ?int $libraryId = null): self
    {
        $sentence = trim($libraryName) === ''
            ? sprintf('Added %s.', $titleName)
            : sprintf('Added %s to %s.', $titleName, $libraryName);

        return self::raised(NotificationEventType::TitleAdded, $sentence, ['titleId' => $titleId, 'libraryId' => $libraryId]);
    }

    /**
     * A scan task that ended, with the sentence the Events page records for its job.
     *
     * @param list<int> $libraryIds
     */
    public static function scanFinished(int $jobId, string $taskName, array $libraryIds, NotificationScanCounts $counts, string $sentence = ''): self
    {
        return self::raised(NotificationEventType::ScanFinished, self::sentenceOr($sentence, "'%s' finished.", $taskName), [
            'jobId'      => $jobId,
            'libraryIds' => $libraryIds,
            'counts'     => $counts,
        ]);
    }

    /** A health issue that appeared, or a dismissable one with a new fingerprint. */
    public static function healthAlert(HealthIssue $issue): self
    {
        return self::raised(
            NotificationEventType::HealthAlert,
            sprintf(NameMark::of(SettingsPath::Status->value) . ' lists an issue: %s.', rtrim($issue->title, '.')),
            ['issue' => $issue],
        );
    }

    /**
     * The files one media server shows as another episode or with no match, found since the last
     * event for it. It names the first files and counts the rest. The id is given, so the same
     * event raised again after its process ended is written once.
     *
     * @param list<string> $firstFiles The first files, as "Series S01E02".
     */
    public static function episodeMismatch(string $eventId, string $mediaServer, int $another, int $unmatched, int $series, array $firstFiles): self
    {
        $parts = [];
        if ($another > 0) {
            $parts[] = 'the wrong episode for ' . CountFormatter::withNoun($another, 'file', 'files');
        }
        if ($unmatched > 0) {
            $parts[] = 'no episode for ' . CountFormatter::withNoun($unmatched, 'file', 'files');
        }

        return self::raised(
            NotificationEventType::EpisodeMismatch,
            sprintf('%s shows %s: %s.', $mediaServer, implode(' and ', $parts), ListWords::namedAndMore($firstFiles, $another + $unmatched)),
            [
                'mediaServer'    => $mediaServer,
                'anotherEpisode' => $another,
                'notMatched'     => $unmatched,
                'series'         => $series,
                'firstFiles'     => $firstFiles,
            ],
            id: $eventId,
        );
    }

    /** A check that recorded a newer version than the last one announced. */
    public static function updateAvailable(string $currentVersion, string $latestVersion, string $channel, ?string $notesUrl): self
    {
        return self::raised(
            NotificationEventType::UpdateAvailable,
            sprintf('%s %s is available. This install runs %s.', AppVersion::NAME, $latestVersion, $currentVersion),
            [
                'currentVersion' => $currentVersion,
                'latestVersion'  => $latestVersion,
                'channel'        => $channel,
                'notesUrl'       => $notesUrl,
            ],
        );
    }

    /** The Test button's event, which goes to its one target whatever the target subscribes to. */
    public static function test(int $targetId, string $targetName): self
    {
        return self::raised(
            NotificationEventType::Test,
            sprintf('This is a test notification from %s for %s.', AppVersion::NAME, $targetName),
            ['targetId' => $targetId, 'targetName' => $targetName],
            $targetId,
        );
    }

    /** The same event with another sentence, keeping its id, time and subject. */
    public function withMessage(string $message): self
    {
        return new self($this->id, $this->type, $this->occurredAt, $message, $this->subject, $this->targetId);
    }

    /** The same event, now knowing whether its run changed something. */
    public function withChanged(bool $changed): self
    {
        return new self($this->id, $this->type, $this->occurredAt, $this->message, [...$this->subject, 'changed' => $changed], $this->targetId);
    }

    /** Whether this is a run's file changes sent as one message, which carries its data as its subject. */
    public function isSummary(): bool
    {
        return $this->type === NotificationEventType::FileChanged && is_array($this->subject['summary'] ?? null);
    }

    /** Whether this event reports how the job ended, which a task's end and a scan's end do. */
    public function reportsTheEndOf(int $jobId): bool
    {
        return in_array($this->type, [NotificationEventType::TaskFinished, NotificationEventType::TaskFailed, NotificationEventType::ScanFinished], true)
            && ($this->subject['jobId'] ?? null) === $jobId;
    }

    /**
     * A task end's subject: the job, and the task key, starter and change the conditions read.
     *
     * @return array<string, mixed>
     */
    private static function taskSubject(int $jobId, string $taskKey, bool $startedByPerson, ?bool $changed): array
    {
        return [
            'jobId'     => $jobId,
            'taskKey'   => $taskKey,
            'startedBy' => $startedByPerson ? NotificationConditions::STARTED_BY_PERSON : NotificationConditions::STARTED_BY_APP,
            'changed'   => $changed,
        ];
    }

    /** The Events page's sentence, or the fallback it writes for a task when that is blank. */
    private static function sentenceOr(string $sentence, string $fallback, string $taskName): string
    {
        $sentence = trim($sentence);

        return $sentence !== '' ? $sentence : sprintf($fallback, $taskName);
    }

    /** The id of an event that is raised later. */
    public static function newId(): string
    {
        return self::mintId((int) floor(microtime(true) * 1000));
    }

    /** @param array<string, mixed> $subject */
    private static function raised(NotificationEventType $type, string $message, array $subject, ?int $targetId = null, ?string $id = null): self
    {
        $now = microtime(true);

        return new self(
            $id ?? self::mintId((int) floor($now * 1000)),
            $type,
            gmdate('Y-m-d\TH:i:s\Z', (int) floor($now)),
            $message,
            $subject,
            $targetId,
        );
    }

    /** A ULID: 48 bits of Unix milliseconds and 80 random bits, in Crockford's base 32. */
    private static function mintId(int $milliseconds): string
    {
        $time = '';
        for ($i = 0; $i < 10; $i++) {
            $time = self::ULID_ALPHABET[$milliseconds % 32] . $time;
            $milliseconds = intdiv($milliseconds, 32);
        }

        $bits = '';
        foreach (str_split(random_bytes(10)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $random = '';
        foreach (str_split($bits, 5) as $chunk) {
            $random .= self::ULID_ALPHABET[(int) bindec($chunk)];
        }

        return $time . $random;
    }
}
