<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\AppSettingsRepository;
use App\Config\Deployment\ListenScopeNotice;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;

/**
 * Writes the Events row for an upgrade that moved this Desktop install to this computer
 * alone, once per move.
 *
 * Every worker calls it at boot. The time of the move is claimed with a compare-and-set on
 * `security.listen_move_recorded`, so only one worker records it, as
 * `WebRuntimeBootstrapper` does for a version change.
 */
final readonly class ListenScopeMoveEvent
{
    public const string RECORDED_KEY = 'security.listen_move_recorded';

    public function __construct(
        private ListenScopeNotice $notice,
        private AppSettingsRepository $appSettings,
        private EventRecorder $eventRecorder,
        private ResultHandler $resultHandler,
    ) {}

    public function recordOnce(): void
    {
        $movedAt = $this->notice->movedAt();
        if ($movedAt === '') {
            return;
        }

        $stored = $this->appSettings->getByKey(self::RECORDED_KEY)->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return;
        }
        $recorded = Cast::toString($stored->getValue()['value'] ?? '');
        if ($recorded === $movedAt) {
            return;
        }

        $claimed = $this->appSettings->compareAndSetString(self::RECORDED_KEY, $recorded, $movedAt)
            ->log($this->resultHandler, __METHOD__);
        if ($claimed->isFailure() || !$claimed->getValue()) {
            return;
        }

        $this->eventRecorder->record(
            EventType::SettingsChanged,
            'Other devices no longer reach Tabularr, because a device on the network could use it without signing in. '
            . 'To use Tabularr from another device again, set a password and set Authentication Required to Enabled on the '
            . SettingsPath::Security->value . ' page. Then set Reachable From to Any Device on the Network and restart Tabularr.',
        );
    }
}
