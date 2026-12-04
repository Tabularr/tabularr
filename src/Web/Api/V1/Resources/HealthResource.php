<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Core\Health\HealthIssue;

/**
 * The v1 JSON shape of the installation's health, `Health` in `api/openapi.yaml`.
 *
 * It lists the issues Settings, Status shows, worst first, and `status` names the worst problem
 * among them, or `ok` when there is none. A reminder is listed but never sets the status, because
 * it is no problem, so a new install without a password reads `ok`. An issue the user dismissed
 * there is not listed.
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
            if ($issue->severity->isProblem() && ($worst === null || $issue->severity->rank() > $worst->rank())) {
                $worst = $issue->severity;
            }
        }

        return [
            'status' => $worst === null ? 'ok' : $worst->value,
            'issues' => array_map(self::issue(...), $issues),
        ];
    }

    /**
     * The health in three numbers, `SystemSummary.health` in `api/openapi.yaml`: the status, the
     * problems, and the reminders. A reminder is counted apart from the problems, because the top
     * bar counts it apart, so a dashboard tile that shows the issues agrees with the top bar.
     *
     * @param list<HealthIssue> $issues
     * @return array{status: string, issues: int, reminders: int}
     */
    public static function summary(array $issues): array
    {
        $problems = count(array_filter($issues, static fn(HealthIssue $issue): bool => $issue->severity->isProblem()));
        $status = self::toArray($issues)['status'];

        return [
            'status'    => is_string($status) ? $status : 'ok',
            'issues'    => $problems,
            'reminders' => count($issues) - $problems,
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
            'title'    => $issue->title,
            'message'  => $issue->message,
        ];
    }
}
