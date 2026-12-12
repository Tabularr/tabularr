<?php

declare(strict_types=1);

namespace App\Notifications\Script;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Notifications\NotificationTarget;
use App\Notifications\NotificationTargetRepository;

/**
 * One warning while a Script target stays switched off because its file changed.
 *
 * The sender switches such a target off and keeps its fingerprint, which
 * {@see NotificationTarget::isOffForChangedScript()} reads, so this check hashes no file on a
 * page render. Switching the target on again clears the warning. A read that fails answers no
 * issue, as {@see HealthCheck} requires.
 */
final class ScriptChangedHealthCheck implements HealthCheck
{
    public const string KEY = 'notifications.script_changed';

    public function __construct(
        private readonly NotificationTargetRepository $targets,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $all = $this->targets->all()->log($this->resultHandler, __METHOD__);
        if ($all->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check the notification scripts', 'the notification targets', 'a script was turned off because it changed')];
        }
        $changed = array_values(array_filter($all->getValue(), static fn(NotificationTarget $target): bool => $target->isOffForChangedScript()));
        if ($changed === []) {
            return [];
        }

        $first = $changed[0];
        $title = count($changed) === 1
            ? ScriptTargetSender::changedSentence($first)
            : CountFormatter::format(count($changed)) . ' targets were switched off because their scripts changed.';
        $message = count($changed) === 1
            ? 'Switch it on again to run the new version.'
            : implode(' ', array_map(ScriptTargetSender::changedSentence(...), $changed)) . ' Switch a target on again to run its new version.';

        return [new HealthIssue(
            key        : self::KEY,
            severity   : HealthSeverity::Warning,
            title      : $title,
            message    : $message,
            actionUrl  : '/settings/notifications',
            actionLabel: 'Open Notifications',
        )];
    }
}
