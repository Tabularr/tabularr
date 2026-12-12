<?php

declare(strict_types=1);

namespace App\Tasks\Triggers;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\ResultHandler;
use Override;

/**
 * One warning for the enabled triggers whose calls are refused, until each accepts one.
 *
 * {@see TriggerReceiptRepository} decides which refused calls count, so this reads one small
 * query and words it. The fingerprint is the newest time a trigger reached the warning, so a
 * dismissal holds until another one does. A read that fails answers the muted row that says
 * the triggers could not be checked, as {@see HealthCheck} requires. docs/HEALTH.md "Refused triggers" holds the rule.
 */
final readonly class RefusedTriggerHealthCheck implements HealthCheck
{
    public const string KEY = 'triggers.refused';

    /** The query parameter that opens one trigger on Settings → Triggers. */
    public const string OPEN_PARAMETER = 'edit_trigger';

    private const string PAGE_URL = '/settings/triggers';

    public function __construct(
        private TriggerReceiptRepository $receipts,
        private DateFormatterFactory     $dateFormatterFactory,
        private ResultHandler            $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $read = $this->receipts->refusedTriggers()->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check the triggers', 'the record of the calls the triggers refused', 'a trigger refuses the calls of its own app')];
        }
        $refused = $read->getValue();
        $triggers = $refused['triggers'];
        if ($triggers === []) {
            return [];
        }

        $one = count($triggers) === 1;

        return [new HealthIssue(
            key        : self::KEY,
            severity   : HealthSeverity::Warning,
            title      : $one
                ? 'Calls to the trigger ' . $triggers[0]->name . ' are refused'
                : 'Calls to ' . CountFormatter::format(count($triggers)) . ' triggers are refused',
            message    : $this->message($triggers),
            actionUrl  : $one ? self::PAGE_URL . '?' . self::OPEN_PARAMETER . '=' . $triggers[0]->id : self::PAGE_URL,
            actionLabel: $one ? 'Edit Trigger' : 'Open Triggers',
            dismissable: true,
            fingerprint: $refused['warnedAt'],
        )];
    }

    /** @param non-empty-list<RefusedTrigger> $triggers */
    private function message(array $triggers): string
    {
        $dates = $this->dateFormatterFactory->create();
        $sentences = [];
        $tokens = [];
        $methods = [];
        foreach ($triggers as $trigger) {
            $sentences[] = sprintf(
                '%s has refused its calls since %s, because %s.',
                $trigger->name,
                $dates->absolute($trigger->since),
                $trigger->cause->because(),
            );
            if ($trigger->cause === TriggerRefusalCause::WrongMethod) {
                $methods[] = sprintf('Set %s to call it with %s.', self::callerSettings($trigger), Trigger::methodOf($trigger->source));
            } else {
                $tokens[] = $trigger;
            }
        }
        if (count($tokens) === 1) {
            $sentences[] = sprintf(
                'Edit %s, create an API token on its access step, and put the new token into %s.',
                count($triggers) === 1 ? 'the trigger' : $tokens[0]->name,
                self::callerSettings($tokens[0]),
            );
        } elseif ($tokens !== []) {
            $sentences[] = "Edit each of them, create an API token on its access step, and put the new token into its app's webhook.";
        }

        return implode(' ', [...$sentences, ...array_unique($methods)]);
    }

    /** Where the calling app keeps what it sends. */
    private static function callerSettings(RefusedTrigger $trigger): string
    {
        return $trigger->source === Trigger::SOURCE_SCRIPT
            ? 'the calling app or script'
            : ConnectionTypeCatalog::label($trigger->source) . "'s webhook";
    }
}
