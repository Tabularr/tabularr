<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Notifications\NotificationDeliveryState;
use App\Tasks\Triggers\TriggerOutcome;

/**
 * The state a state dot names, which sets its color.
 *
 * `Live` is green with a halo, for something enabled, running or up to date. `Accent` marks
 * news or a change, `AccentHighlight` marks unsaved edits, `Info` waits on a person, `Muted` is
 * off, `Warning` failed and `Data` reads `--state-dot-color` from an ancestor.
 */
enum StateDotTone: string
{
    case Live = 'live';
    case Accent = 'accent';
    case AccentHighlight = 'accent-highlight';
    case Info = 'info';
    case Muted = 'muted';
    case Warning = 'warning';
    case Data = 'data';

    /** The tone's modifier class, written out whole so the class guard can read it. */
    public function modifier(): string
    {
        return match ($this) {
            self::Live => '',
            self::Accent => 'state-dot--accent',
            self::AccentHighlight => 'state-dot--accent-highlight',
            self::Info => 'state-dot--info',
            self::Muted => 'state-dot--muted',
            self::Warning => 'state-dot--warning',
            self::Data => 'state-dot--data',
        };
    }

    /** The dot of a trigger receipt: live for work queued or a test, warning for a refusal. */
    public static function forTriggerOutcome(TriggerOutcome $outcome): self
    {
        return match ($outcome) {
            TriggerOutcome::Queued, TriggerOutcome::Test => self::Live,
            TriggerOutcome::Skipped, TriggerOutcome::Ignored => self::Muted,
            TriggerOutcome::Rejected => self::Warning,
        };
    }

    /** The dot of a notification delivery: live once delivered, info while it waits, warning once failed. */
    public static function forNotificationDelivery(NotificationDeliveryState $state): self
    {
        return match ($state) {
            NotificationDeliveryState::Delivered => self::Live,
            NotificationDeliveryState::Pending => self::Info,
            NotificationDeliveryState::Claimed => self::Accent,
            NotificationDeliveryState::Failed => self::Warning,
        };
    }

    /** The dot of a title tag sync state: `automatic`, `review`, `off` or `error`. */
    public static function forTagSync(string $state): self
    {
        return match ($state) {
            'automatic' => self::Live,
            'review' => self::Info,
            'error' => self::Warning,
            default => self::Muted,
        };
    }
}
