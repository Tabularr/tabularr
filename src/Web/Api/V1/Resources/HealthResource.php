<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\NameMark;

/**
 * The v1 JSON shape of the installation's health, `Health` in `api/openapi.yaml`.
 *
 * It lists the issues Settings, Status shows, worst first, and `status` names the worst problem
 * among them. With no problem it is `not_checked` while a check could not read what it looks at,
 * because nobody knows then that all is well, and `ok` otherwise. A reminder is listed but never
 * sets the status, because it is no problem, so a new install without a password reads `ok`. An
 * issue the user dismissed there is not listed.
 */
final class HealthResource
{
    /**
     * @param list<HealthIssue> $issues
     * @return array<string, mixed>
     */
    public static function toArray(array $issues): array
    {
        $worst = null;
        foreach ($issues as $issue) {
            if (($issue->severity->isProblem() || $issue->severity === HealthSeverity::NotChecked)
                && ($worst === null || $issue->severity->rank() > $worst->rank())) {
                $worst = $issue->severity;
            }
        }

        return [
            'status' => $worst === null ? 'ok' : $worst->value,
            'issues' => array_map(self::issue(...), $issues),
        ];
    }

    /**
     * The health in four numbers, `SystemSummary.health` in `api/openapi.yaml`: the status, the
     * problems, the reminders, and the checks that could not read what they look at. The last two
     * are counted apart from the problems, because the top bar counts them apart, so a dashboard
     * tile that shows the issues agrees with the top bar.
     *
     * @param list<HealthIssue> $issues
     * @return array{status: string, issues: int, reminders: int, notChecked: int}
     */
    public static function summary(array $issues): array
    {
        $count = static fn(HealthSeverity ...$severities): int => count(array_filter(
            $issues,
            static fn(HealthIssue $issue): bool => in_array($issue->severity, $severities, true),
        ));
        $status = self::toArray($issues)['status'];

        return [
            'status'     => is_string($status) ? $status : 'ok',
            'issues'     => $count(HealthSeverity::Error, HealthSeverity::Warning),
            'reminders'  => $count(HealthSeverity::Reminder),
            'notChecked' => $count(HealthSeverity::NotChecked),
        ];
    }

    /**
     * One issue, `HealthIssue` in `api/openapi.yaml`.
     *
     * @return array{key: string, severity: string, title: string, message: string}
     */
    public static function issue(HealthIssue $issue): array
    {
        return [
            'key'      => $issue->key,
            'severity' => $issue->severity->value,
            'title'    => NameMark::plain($issue->title),
            'message'  => NameMark::plain($issue->message),
        ];
    }
}
