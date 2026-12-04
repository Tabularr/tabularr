<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\Deployment\RetiredClaimCodeNotice;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Utils\SettingsPath;

/**
 * Writes the Events row for a claim code that `bin/provision.php` removed because nobody had
 * entered it while the claim code was off.
 *
 * Every worker calls it at boot. Taking the notice deletes it, and only one worker's delete
 * succeeds, so only that worker writes the row.
 */
final readonly class RetiredClaimCodeEvent
{
    public function __construct(
        private RetiredClaimCodeNotice $notice,
        private EventRecorder $eventRecorder,
    ) {}

    public function recordOnce(): void
    {
        if ($this->notice->take() === '') {
            return;
        }

        $this->eventRecorder->record(
            EventType::SettingsChanged,
            'Tabularr removed the claim code that nobody had entered, because a new install no longer asks for a claim code unless it is turned on. '
            . 'Set up sign-in on the Security step of Setup, or on the ' . SettingsPath::Security->value . ' page.',
        );
    }
}
