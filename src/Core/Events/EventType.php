<?php

declare(strict_types=1);

namespace App\Core\Events;

use App\Core\Models\LogLevel;

/**
 * The whole event vocabulary.
 *
 * An event is something a user would want to read in a history page, so the list is curated.
 * {@see EventRecorder} may emit any case except the two health ones, which only the Logger's
 * warning floor produces.
 *
 * Adding a case is an owner decision rather than a developer one.
 */
enum EventType: string
{
    case TaskStarted = 'task.started';
    case TaskFinished = 'task.finished';
    case TaskFailed = 'task.failed';
    case TaskCanceled = 'task.canceled';

    case WebhookReceived = 'webhook.received';
    case WebhookRejected = 'webhook.rejected';
    case ConnectionLost = 'connection.lost';
    case ConnectionRestored = 'connection.restored';
    case ConnectionVersionChanged = 'connection.version_changed';

    case AppStarted = 'app.started';
    case AppUpdated = 'app.updated';
    case DatabaseUpgraded = 'database.upgraded';

    case SettingsChanged = 'settings.changed';
    case LibraryChanged = 'library.changed';
    case ConnectionChanged = 'connection.changed';
    case ScheduleChanged = 'schedule.changed';
    case BackupCreated = 'backup.created';
    case BackupRestored = 'backup.restored';

    case LoginSucceeded = 'login.succeeded';
    case LoginFailed = 'login.failed';
    case LoginLockout = 'login.lockout';

    case Warning = 'warning';
    case Error = 'error';

    public function domain(): EventDomain
    {
        return match ($this) {
            self::TaskStarted, self::TaskFinished, self::TaskFailed, self::TaskCanceled
                => EventDomain::Tasks,
            self::WebhookReceived, self::WebhookRejected
                => EventDomain::Triggers,
            self::ConnectionLost, self::ConnectionRestored, self::ConnectionVersionChanged
                => EventDomain::Connections,
            self::AppStarted, self::AppUpdated, self::DatabaseUpgraded
                => EventDomain::Application,
            self::SettingsChanged, self::LibraryChanged, self::ConnectionChanged,
            self::ScheduleChanged, self::BackupCreated, self::BackupRestored
                => EventDomain::Configuration,
            self::LoginSucceeded, self::LoginFailed, self::LoginLockout
                => EventDomain::Security,
            self::Warning, self::Error
                => EventDomain::Health,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::TaskStarted => 'Task started',
            self::TaskFinished => 'Task finished',
            // A run that ends Completed with errors is this kind too.
            self::TaskFailed => 'Task failed or finished with errors',
            self::TaskCanceled => 'Task canceled',
            self::WebhookReceived => 'Webhook received',
            self::WebhookRejected => 'Webhook rejected',
            self::ConnectionLost => 'Connection lost',
            self::ConnectionRestored => 'Connection restored',
            self::ConnectionVersionChanged => 'Service version changed',
            self::AppStarted => 'Tabularr started',
            self::AppUpdated => 'Tabularr updated',
            self::DatabaseUpgraded => 'Database upgraded',
            self::SettingsChanged => 'Settings changed',
            self::LibraryChanged => 'Library changed',
            self::ConnectionChanged => 'Connection changed',
            self::ScheduleChanged => 'Schedule changed',
            self::BackupCreated => 'Backup created',
            self::BackupRestored => 'Backup restored',
            self::LoginSucceeded => 'Signed in',
            self::LoginFailed => 'Failed sign-in',
            self::LoginLockout => 'Sign-in locked',
            self::Warning => 'Warning',
            self::Error => 'Error',
        };
    }

    /** The stored `level`, which the Events page filters on and shows in its Level column. */
    public function level(): LogLevel
    {
        return match ($this) {
            self::Error => LogLevel::Error,
            self::Warning, self::TaskFailed, self::WebhookRejected, self::ConnectionLost,
            self::LoginFailed, self::LoginLockout => LogLevel::Warning,
            default => LogLevel::Info,
        };
    }

    /**
     * Whether a repeat of this event bumps a counter instead of adding a row.
     *
     * It is true for the conditions that flap, such as a failing subsystem logging the same
     * warning every few seconds, or a script retrying the same bad password.
     */
    public function coalesces(): bool
    {
        return match ($this) {
            // LoginLockout is recorded on every attempt the rate limiter refuses rather
            // than on the transition into the lockout, so a script hammering through a
            // lockout is the flapping condition this collapses.
            //
            // AppStarted joins them for another reason. Every FrankenPHP worker boots
            // separately, so one restart of the application produces one per worker, and
            // they are the same start.
            self::Warning, self::Error, self::WebhookRejected, self::LoginFailed,
            self::LoginLockout, self::AppStarted => true,
            default => false,
        };
    }
}
