<?php

declare(strict_types=1);

namespace App\Nfo\OtherWriters\Health;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Nfo\OtherWriters\NfoConnectionWriting;
use App\Nfo\OtherWriters\NfoOtherWriterStatus;
use App\Nfo\OtherWriters\NfoOtherWriterText;
use Override;

/**
 * Reports the media managers and media servers that write NFO files where Tabularr writes them too.
 *
 * It reads what {@see NfoOtherWriterStatus} kept of the last answer and asks no service. The issue is
 * dismissable, and its fingerprint is the set of connections, so a new one brings it back.
 */
final readonly class NfoOtherWriterHealthCheck implements HealthCheck
{
    /** Stable id for the list row, so the UI and the dismiss POST can target it. */
    public const string KEY = 'nfo.written_twice';

    public function __construct(private NfoOtherWriterStatus $status) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $writing = $this->status->knownIfRead();
        if ($writing === null) {
            return [HealthIssue::notChecked(self::KEY, 'Could not check which services write NFO files', 'its record of the services that write NFO files', 'another service writes NFO files where Tabularr does')];
        }
        if ($writing === []) {
            return [];
        }
        $keys = array_map(static fn(NfoConnectionWriting $one): string => $one->connection->id, $writing);
        sort($keys);

        return [
            new HealthIssue(
                key        : self::KEY,
                severity   : HealthSeverity::Warning,
                title      : count($writing) === 1 ? NfoOtherWriterText::name($writing[0]) . ' writes NFO files too' : count($writing) . ' services write NFO files too',
                message    : implode(' ', array_map(NfoOtherWriterText::sentence(...), $writing)),
                actionUrl  : '/settings/connections',
                actionLabel: 'Open Connections',
                dismissable: true,
                fingerprint: implode(',', $keys),
            ),
        ];
    }
}
