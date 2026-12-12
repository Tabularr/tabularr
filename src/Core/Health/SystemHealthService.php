<?php

declare(strict_types=1);

namespace App\Core\Health;

use App\Core\Notices\NoticeKind;
use App\Core\Notices\NoticeRepository;
use App\Core\Utils\ResultHandler;

/**
 * What is wrong with this installation, as one ordered list.
 *
 * A startup-time fault such as a missing binary, a stuck migration or a boot that died
 * before the logger existed arrives here as a {@see HealthIssue} and is shown in the topbar
 * and on Settings, Status. Nothing here stops the app from running. That decision belongs to
 * the individual feature, where a task refuses or a stream errors, or to the kernel gate for
 * a half-migrated schema.
 *
 * The aggregated list is not cached, and {@see issues()} is not memoized on this singleton.
 * The two inputs age differently. A tool verdict changes only through a config.json write,
 * and {@see \App\Core\Process\ToolAvailability} already caches the expensive PATH probe
 * under the namespace such a write bumps. A boot error is appended by any process at any
 * time, and a scheduler that dies at 3am bumps no cache namespace, so a warm worker's cached
 * all-clear would hide the fault this exists to surface until an unrelated settings save.
 * FrankenPHP keeps this object across requests, which is what makes a memo last that long.
 * Without the aggregate cache a render costs six array lookups against ToolAvailability's
 * cache plus one `is_file()`.
 */
final class SystemHealthService
{
    /**
     * @param list<HealthCheck> $checks
     */
    public function __construct(
        private readonly array            $checks,
        private readonly NoticeRepository $notices,
        private readonly ResultHandler    $resultHandler,
    ) {}

    /**
     * Every visible current issue, worst first and then alphabetically by title, so the
     * order is stable between renders and a list that reshuffles does not read as a change.
     *
     * A dismissable issue whose fingerprint matches the stored ledger is omitted, and a
     * sticky issue ignores the ledger.
     *
     * @return list<HealthIssue>
     */
    public function issues(): array
    {
        return $this->report()->issues;
    }

    /**
     * The visible issues with the count of the dismissed ones they leave out, which Settings,
     * Status needs to say that no problem was detected only when nothing is hidden.
     */
    public function report(): HealthReport
    {
        $stored = $this->fingerprintMap();
        $visible = [];
        $dismissed = 0;
        foreach ($this->collect() as $issue) {
            if ($this->isDismissed($issue, $stored)) {
                $dismissed++;
                continue;
            }
            $visible[] = $issue;
        }

        return new HealthReport($visible, $dismissed);
    }

    /**
     * The live issue for $key, ignoring the dismissal ledger.
     *
     * The dismiss POST calls it to learn the current fingerprint, because the client sends
     * only the key and never a fingerprint of its own.
     */
    public function issue(string $key): ?HealthIssue
    {
        foreach ($this->collect() as $issue) {
            if ($issue->key === $key) {
                return $issue;
            }
        }

        return null;
    }

    /**
     * Every current issue from every check, sorted and unfiltered.
     *
     * @return list<HealthIssue>
     */
    private function collect(): array
    {
        $issues = [];
        foreach ($this->checks as $check) {
            foreach ($check->issues() as $issue) {
                $issues[] = $issue;
            }
        }

        usort($issues, static function (HealthIssue $a, HealthIssue $b): int {
            return $b->severity->rank() <=> $a->severity->rank()
                ?: strcasecmp($a->title, $b->title);
        });

        return $issues;
    }

    /**
     * @return array<string, string>
     */
    private function fingerprintMap(): array
    {
        $result = $this->notices->all(NoticeKind::Health)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return [];
        }

        $map = [];
        foreach ($result->getValue() as $key => $notice) {
            $map[$key] = $notice->fingerprint;
        }

        return $map;
    }

    /**
     * @param array<string, string> $stored
     */
    private function isDismissed(HealthIssue $issue, array $stored): bool
    {
        return $issue->dismissable
            && $issue->fingerprint !== ''
            && ($stored[$issue->key] ?? null) === $issue->fingerprint;
    }
}
