<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Core\Utils\Cast;

/**
 * What a restore did, counted by account. Each mark is one of the kinds, and `unseen` holds the
 * marks a canceled run wrote and did not see the server show yet, see
 * {@see WatchRestoreLine::NOT_SEEN_YET}. `written` counts apart from the kinds the marks the server
 * was given and answered, whatever became of them after.
 *
 * @phpstan-type Counts array{name: string, same: int, changed: int, played_since: int, already_more: int, outside: int, not_found: int, failed: int, unseen: int, written: int}
 */
final class WatchRestoreReport
{
    private const array KINDS = ['same', 'changed', 'played_since', 'already_more', 'outside', 'not_found', 'failed', 'unseen', 'written'];

    /** @var array<array-key, Counts> by account id */
    private array $counts = [];

    /** @var list<UnreadWatchAccount> */
    private array $unread = [];

    public function begin(string $accountId, string $name): void
    {
        $this->counts[$accountId] ??= ['name' => $name, 'same' => 0, 'changed' => 0, 'played_since' => 0, 'already_more' => 0, 'outside' => 0, 'not_found' => 0, 'failed' => 0, 'unseen' => 0, 'written' => 0];
    }

    public function add(WatchRestoreLine $line): void
    {
        $this->begin($line->accountId, $line->account);
        $counts = $this->counts[$line->accountId];
        $counts[match (true) {
            $line->action === null                              => 'not_found',
            $line->problem === WatchRestoreLine::NOT_SEEN_YET   => 'unseen',
            $line->problem !== ''                               => 'failed',
            $line->action === WatchRestoreAction::Same          => 'same',
            $line->action === WatchRestoreAction::PlayedSince   => 'played_since',
            $line->action === WatchRestoreAction::AlreadyMore   => 'already_more',
            $line->action === WatchRestoreAction::OutsideTheSave => 'outside',
            $line->action === WatchRestoreAction::Change        => 'changed',
        }]++;
        $counts['written'] += $line->written ? 1 : 0;
        $this->counts[$line->accountId] = $counts;
    }

    public function addUnread(UnreadWatchAccount $account): void
    {
        $this->unread[] = $account;
    }

    /** What this restore and another one did together. */
    public function plus(self $other): self
    {
        $both = new self();
        foreach ([$this, $other] as $report) {
            foreach ($report->counts as $id => $counts) {
                $both->begin((string) $id, $counts['name']);
                foreach (self::KINDS as $kind) {
                    $both->counts[$id][$kind] += $counts[$kind];
                }
            }
            foreach ($report->unread as $account) {
                if (!in_array($account, $both->unread, false)) {
                    $both->unread[] = $account;
                }
            }
        }

        return $both;
    }

    /** @return array<array-key, Counts> by account id */
    public function counts(): array
    {
        return $this->counts;
    }

    /** @return list<UnreadWatchAccount> */
    public function unread(): array
    {
        return $this->unread;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'accounts' => array_map(static fn(string|int $id, array $counts): array => ['id' => (string) $id] + $counts, array_keys($this->counts), $this->counts),
            'unread'   => array_map(static fn(UnreadWatchAccount $account): array => ['name' => $account->name, 'reason' => $account->reason, 'id' => $account->id], $this->unread),
        ];
    }

    /** @param array<array-key, mixed> $row */
    public static function fromArray(array $row): self
    {
        $report = new self();
        foreach (Cast::toList($row['accounts'] ?? null) as $account) {
            $account = Cast::toStringKeyedArray($account);
            $counts = ['name' => Cast::toString($account['name'] ?? '')];
            foreach (self::KINDS as $what) {
                $counts[$what] = Cast::toInt($account[$what] ?? 0);
            }
            $report->counts[Cast::toString($account['id'] ?? '')] = $counts;
        }
        foreach (Cast::toList($row['unread'] ?? null) as $account) {
            $account = Cast::toStringKeyedArray($account);
            $report->addUnread(new UnreadWatchAccount(Cast::toString($account['name'] ?? ''), Cast::toString($account['reason'] ?? ''), Cast::toString($account['id'] ?? ''), true));
        }

        return $report;
    }

    /** @param 'same'|'changed'|'played_since'|'already_more'|'outside'|'not_found'|'failed'|'unseen'|'written' $what */
    public function total(string $what): int
    {
        return array_sum(array_column($this->counts, $what));
    }
}
