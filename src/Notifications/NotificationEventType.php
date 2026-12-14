<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionNeed;

/**
 * The catalog of events the app sends to its notification targets.
 *
 * The value is the envelope's `type` and the key of the event's entry under `webhooks` in
 * `api/openapi.yaml`, which `NotificationCatalogMatchesTheSpecTest` holds to these cases.
 * Adding a case adds an option and breaks no receiver, because a receiver ignores a type it
 * does not know.
 */
enum NotificationEventType: string
{
    case TaskFinished = 'task.finished';
    case TaskFailed = 'task.failed';
    case FileChanged = 'file.changed';
    case TitleAdded = 'title.added';
    case ScanFinished = 'scan.finished';
    case HealthAlert = 'health.alert';
    case EpisodeMismatch = 'episode.mismatch';
    case UpdateAvailable = 'update.available';
    case Test = 'test';

    /** The option a target's event list shows, or null for `test`, which no target subscribes to. */
    public function optionName(): ?string
    {
        return match ($this) {
            self::TaskFinished => 'Task Finished',
            self::TaskFailed => 'Task Failed',
            self::FileChanged => 'File Changed by Task',
            self::TitleAdded => 'Title Added',
            self::ScanFinished => 'Scan Finished',
            self::HealthAlert => 'Health Alert',
            self::EpisodeMismatch => 'Media Server Shows the Wrong Episode',
            self::UpdateAvailable => 'Update Available',
            self::Test => null,
        };
    }

    /**
     * What the event cannot happen without, which {@see ProviderAvailability::meets()} answers, or null for an
     * event any install sends. While it is not met, a target's event list says so on the event's
     * row and does not offer it, because it would never come.
     */
    public function connectionNeed(): ?ConnectionNeed
    {
        return $this === self::EpisodeMismatch ? ConnectionNeed::server() : null;
    }

    /**
     * The types a target can subscribe to, in the order its event list shows them.
     *
     * @return list<self>
     */
    public static function subscribable(): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn(self $type): bool => $type->optionName() !== null,
        ));
    }
}
