<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

use App\Core\Utils\RowCast;

/**
 * One row of `runtime.metadataprovider_calibration_runs`: a calibration's options, its counts and
 * the summary its last scoring wrote.
 *
 * `$state` is `running`, `finished` or `stopped`. `$sent` counts the requests sent to the
 * provider, `$recorded` those answered from the record, and `$missing` those a rescore found no
 * record for. `$summary` is {@see CalibrationSummary::toArray()}'s array, empty until scored.
 */
final readonly class CalibrationRun
{
    public const string RUNNING = 'running';
    public const string FINISHED = 'finished';
    public const string STOPPED = 'stopped';

    /**
     * @param list<NameStyle> $styles
     * @param array<string, mixed> $summary
     */
    public function __construct(
        public int $id,
        public string $provider,
        public CalibrationLevel $level,
        public string $scope,
        public array $styles,
        public ?int $jobId,
        public string $state,
        public int $titles,
        public int $sent,
        public int $recorded,
        public int $missing,
        public string $startedAt,
        public ?string $finishedAt,
        public ?string $scoredAt,
        public array $summary,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $styles = [];
        foreach (RowCast::jsonToMap($row['styles_json'] ?? null, $problem) as $style) {
            $styles[] = RowCast::string($style);
        }

        return new self(
            RowCast::int($row['id'] ?? null),
            RowCast::string($row['provider'] ?? null),
            CalibrationLevel::tryFrom(RowCast::string($row['level'] ?? null)) ?? CalibrationLevel::Full,
            RowCast::string($row['scope'] ?? null),
            NameStyle::fromValues(...$styles),
            RowCast::nullableInt($row['job_id'] ?? null),
            RowCast::string($row['state'] ?? null),
            RowCast::int($row['titles'] ?? null),
            RowCast::int($row['sent'] ?? null),
            RowCast::int($row['recorded'] ?? null),
            RowCast::int($row['missing'] ?? null),
            RowCast::string($row['started_at'] ?? null),
            RowCast::nullableString($row['finished_at'] ?? null),
            RowCast::nullableString($row['scored_at'] ?? null),
            RowCast::jsonToMap($row['summary_json'] ?? null, $problem),
        );
    }
}
