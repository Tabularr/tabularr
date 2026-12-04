<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Notices\Notice;
use App\Core\Notices\NoticeKind;
use App\Core\Notices\NoticeRepository;
use App\Core\Utils\DbClock;

/**
 * In-memory {@see NoticeRepository} double. It does not touch SQLite.
 *
 * The parent constructor is skipped, because this double never uses the connection-bound
 * runner. Every public method is overridden, and rows are kept per kind so a key of one kind
 * never answers for another.
 */
final class InMemoryNoticeRepository extends NoticeRepository
{
    /** @var array<string, array<string, Notice>> rows keyed on kind, then on key */
    private array $rows = [];

    public function __construct() {}

    /**
     * Stores a dismissal, stamped now unless the caller says when.
     *
     * A test that exercises an expiry window passes the stamp, because the window is read
     * from it and a test cannot wait seven days.
     */
    public function seed(NoticeKind $kind, string $key, string $fingerprint, ?string $dismissedAt = null): void
    {
        $existing = $this->rows[$kind->value][$key] ?? null;
        $this->rows[$kind->value][$key] = new Notice(
            kind: $kind,
            key: $key,
            fingerprint: $fingerprint,
            payloadJson: $existing?->payloadJson,
            raisedAt: $existing?->raisedAt,
            dismissedAt: $dismissedAt ?? DbClock::now(),
        );
    }

    /**
     * Every stored (key => fingerprint) pair of `$kind`, for assertions.
     *
     * @return array<string, string>
     */
    public function fingerprints(NoticeKind $kind): array
    {
        return array_map(
            static fn(Notice $notice): string => $notice->fingerprint,
            $this->rows[$kind->value] ?? [],
        );
    }

    /** @return Result<array<string, Notice>> */
    #[\Override]
    public function all(NoticeKind $kind): Result
    {
        return Result::successWithArray(
            $this->rows[$kind->value] ?? [],
            'In-memory notices loaded.',
            LogLevel::Debug,
        )->withCategory('InMemoryNoticeRepository');
    }

    /** @return Result<int> */
    #[\Override]
    public function dismiss(NoticeKind $kind, string $key, string $fingerprint = ''): Result
    {
        $this->seed($kind, $key, $fingerprint);

        return Result::successWithInt(1, 'In-memory notice dismissed.', LogLevel::Debug)
            ->withCategory('InMemoryNoticeRepository');
    }

    /** @return Result<int> */
    #[\Override]
    public function raise(NoticeKind $kind, string $key, ?string $payloadJson = null): Result
    {
        if (isset($this->rows[$kind->value][$key])) {
            return Result::successWithInt(0, 'In-memory notice already raised.', LogLevel::Debug)
                ->withCategory('InMemoryNoticeRepository');
        }

        $this->rows[$kind->value][$key] = new Notice(
            kind: $kind,
            key: $key,
            fingerprint: '',
            payloadJson: $payloadJson,
            raisedAt: DbClock::now(),
            dismissedAt: null,
        );

        return Result::successWithInt(1, 'In-memory notice raised.', LogLevel::Debug)
            ->withCategory('InMemoryNoticeRepository');
    }

    /** @return Result<int> */
    #[\Override]
    public function updatePayload(NoticeKind $kind, string $key, ?string $payloadJson): Result
    {
        $existing = $this->rows[$kind->value][$key] ?? null;
        if ($existing === null) {
            return Result::successWithInt(0, 'In-memory notice absent.', LogLevel::Debug)
                ->withCategory('InMemoryNoticeRepository');
        }

        $this->rows[$kind->value][$key] = new Notice(
            kind: $kind,
            key: $key,
            fingerprint: $existing->fingerprint,
            payloadJson: $payloadJson,
            raisedAt: $existing->raisedAt,
            dismissedAt: $existing->dismissedAt,
        );

        return Result::successWithInt(1, 'In-memory notice payload updated.', LogLevel::Debug)
            ->withCategory('InMemoryNoticeRepository');
    }

    /** @return Result<int> */
    #[\Override]
    public function resolve(NoticeKind $kind, string $key): Result
    {
        $removed = isset($this->rows[$kind->value][$key]) ? 1 : 0;
        unset($this->rows[$kind->value][$key]);

        return Result::successWithInt($removed, 'In-memory notice resolved.', LogLevel::Debug)
            ->withCategory('InMemoryNoticeRepository');
    }

    /** @return Result<int> */
    #[\Override]
    public function reset(NoticeKind $kind): Result
    {
        $removed = count($this->rows[$kind->value] ?? []);
        unset($this->rows[$kind->value]);

        return Result::successWithInt($removed, 'In-memory notices reset.', LogLevel::Debug)
            ->withCategory('InMemoryNoticeRepository');
    }
}
