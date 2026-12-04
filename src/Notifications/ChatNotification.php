<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Core\AppAddress;
use App\Core\TitlePage;
use App\Core\Utils\Json;
use App\ImageCache\CoverImage;

/**
 * What a chat or push target shows for one delivery: a title, the envelope's sentence, a
 * tone, a link into the app, the event's facts and public links, its moment, the sender and
 * the poster of the title the event names.
 *
 * It is read from the stored envelope at send time, so every chat type shows the same words.
 * The title is the event's option name, a colon and the subject {@see ChatNotificationFacts}
 * reads, so two events of one run read apart. The link opens the title of an added title, and
 * of a change to one file with that file selected. It opens the job for a task, a run's file
 * changes or a scan, Metadata Matches for a wrong episode, and Settings → Status for a health
 * alert or an update. It is null while
 * {@see AppAddress} holds no address. The target's {@see ChatMessageChoices} write the
 * sentence from its template and leave out the facts it turned off.
 */
final readonly class ChatNotification
{
    /** The title of the Send Test delivery, whose type has no option name. */
    public const string TEST_TITLE = 'Test Notification';

    /**
     * @param list<ChatFact> $facts
     * @param list<ChatLink> $links The public pages beside the app link.
     * @param string $occurredAt The event's moment in RFC 3339, or "" when the envelope has none.
     * @param string $footer The app's name and version that sent the event.
     * @param ?CoverImage $poster The poster of a `title.added` or `file.changed` title, as its source holds it.
     */
    public function __construct(
        public string $title,
        public string $message,
        public NotificationTone $tone,
        public ?string $link,
        public array $facts = [],
        public array $links = [],
        public string $occurredAt = '',
        public string $footer = '',
        public ?CoverImage $poster = null,
    ) {}

    /**
     * Reads an envelope body, or null for one that is not a JSON object with a type. The
     * poster is asked of `$posters` only for an event that names a title, while `$outOfTime`
     * answers false, and `$choices` are the target's message choices, the defaults when null.
     *
     * @param (\Closure(): bool)|null $outOfTime
     */
    public static function fromEnvelope(string $body, AppAddress $address, ?NotificationPosters $posters = null, ?ChatMessageChoices $choices = null, ?\Closure $outOfTime = null): ?self
    {
        $choices ??= ChatMessageChoices::none();
        $envelope = Json::decodeObjectOrEmpty($body);
        $kind = is_string($envelope['type'] ?? null) ? $envelope['type'] : '';
        if ($kind === '') {
            return null;
        }
        $type = NotificationEventType::tryFrom($kind);
        $data = is_array($envelope['data'] ?? null) ? $envelope['data'] : [];
        $name = match (true) {
            $type === NotificationEventType::Test => self::TEST_TITLE,
            $type === NotificationEventType::FileChanged && ChatNotificationFacts::isSummary($data) => ChatNotificationFacts::SUMMARY_TITLE,
            $type !== null => (string) $type->optionName(),
            default => $kind,
        };
        $message = is_string($envelope['message'] ?? null) ? trim($envelope['message']) : '';
        $sentence = $choices->sentence($type, ChatNotificationFacts::values($type, $data, $message));
        $subject = ChatNotificationFacts::subject($type, $data);
        $app = is_array($envelope['app'] ?? null) ? $envelope['app'] : [];
        $footer = trim((is_string($app['name'] ?? null) ? $app['name'] : '') . ' ' . (is_string($app['version'] ?? null) ? $app['version'] : ''));

        return new self(
            $subject === '' ? $name : $name . ': ' . $subject,
            $sentence !== '' ? $sentence : $name . '.',
            self::tone($type, $data),
            $address->link(self::path($type, $data)),
            ChatNotificationFacts::facts($type, $data, $message, $choices->hiddenFacts($type)),
            ChatNotificationFacts::links($type, $data),
            is_string($envelope['occurredAt'] ?? null) ? $envelope['occurredAt'] : '',
            $footer,
            $posters === null ? null : self::poster($type, $data, $posters, $outOfTime),
        );
    }

    /**
     * @param array<mixed> $data
     * @param (\Closure(): bool)|null $outOfTime
     */
    private static function poster(?NotificationEventType $type, array $data, NotificationPosters $posters, ?\Closure $outOfTime): ?CoverImage
    {
        if ($type !== NotificationEventType::TitleAdded && $type !== NotificationEventType::FileChanged) {
            return null;
        }
        $title = is_array($data['title'] ?? null) ? $data['title'] : [];
        $id = $title['id'] ?? null;

        return is_int($id) && $id > 0 ? $posters->poster($id, $outOfTime) : null;
    }

    /**
     * The Media Table opened on the title the event names, with the first file it lists
     * selected, or null when it names no title.
     *
     * @param array<mixed> $data
     */
    private static function titlePath(array $data): ?string
    {
        $title = is_array($data['title'] ?? null) ? $data['title'] : [];
        $id = $title['id'] ?? null;
        if (!is_int($id) || $id < 1) {
            return null;
        }
        $files = is_array($data['files'] ?? null) ? $data['files'] : [];
        $first = is_array($files[0] ?? null) ? $files[0] : [];
        $fileId = $first['id'] ?? null;

        return TitlePage::path($id, is_string($title['name'] ?? null) ? $title['name'] : '', [
            'select_file' => is_int($fileId) && $fileId > 0 ? $fileId : null,
        ]);
    }

    /** @param array<mixed> $data */
    private static function tone(?NotificationEventType $type, array $data): NotificationTone
    {
        $issue = is_array($data['issue'] ?? null) ? $data['issue'] : [];

        return match ($type) {
            NotificationEventType::TaskFailed => NotificationTone::Failure,
            NotificationEventType::EpisodeMismatch => NotificationTone::Warning,
            NotificationEventType::HealthAlert => ($issue['severity'] ?? null) === 'error' ? NotificationTone::Failure : NotificationTone::Warning,
            NotificationEventType::TaskFinished, NotificationEventType::ScanFinished => NotificationTone::Success,
            default => NotificationTone::Info,
        };
    }

    /**
     * The page the link opens, which starts with a slash.
     *
     * @param array<mixed> $data
     */
    private static function path(?NotificationEventType $type, array $data): string
    {
        $job = is_array($data['job'] ?? null) ? $data['job'] : [];
        $jobId = $job['id'] ?? $data['jobId'] ?? null;
        $jobPath = is_int($jobId) && $jobId > 0 ? '/tasks?job=' . $jobId : '/';

        return match ($type) {
            NotificationEventType::TitleAdded => self::titlePath($data) ?? '/',
            NotificationEventType::FileChanged => ChatNotificationFacts::isSummary($data) ? $jobPath : self::titlePath($data) ?? $jobPath,
            NotificationEventType::TaskFinished,
            NotificationEventType::TaskFailed,
            NotificationEventType::ScanFinished => $jobPath,
            NotificationEventType::HealthAlert,
            NotificationEventType::UpdateAvailable => '/settings/status',
            NotificationEventType::EpisodeMismatch => '/metadata-matches?view=wrong',
            NotificationEventType::Test => '/settings/notifications',
            default => '/',
        };
    }
}
