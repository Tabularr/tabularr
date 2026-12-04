<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\MediaTable\Fields\TaskResultFields;
use App\Tasks\Results\TaskResultState;

/**
 * The SQL that reads one run's recorded values on each `mf` row, which sorts and filters
 * a results view by them.
 *
 * Each value is a scalar subquery that seeks the run's row for the file through a partial
 * index, which the literal `media_file_id > 0` lets it use: idx_job_files_job_media for a
 * recorded value and idx_job_listed_files_media for the Result field. A file outside the run
 * reads NULL, and the Result field reads Not checked. The values are read where
 * {@see \App\Tasks\Results\TaskResultRepository::getResultsForJob()} reads them for the
 * cells, a file's own `data_json` or its group's.
 *
 * The job id is an int and every field passed {@see TaskResultFields::isField()}, so these
 * expressions contain no request text.
 */
final readonly class TaskResultColumnSql
{
    /**
     * @param array<string, array{scope: string, type: string}> $fields keyed by field
     */
    private function __construct(
        public int $jobId,
        private array $fields,
    ) {}

    /**
     * The run's recorded columns, and the Result column when the run is a finder's.
     *
     * @param array<int, array{key: string, label: string, type: string, scope: string}> $columns
     */
    public static function forRun(int $jobId, array $columns, bool $hasResultColumn): self
    {
        $fields = [];
        if ($hasResultColumn) {
            $fields[TaskResultFields::RESULT_FIELD] = ['scope' => TaskResultFields::RESULT_SCOPE, 'type' => 'text'];
        }
        foreach ($columns as $column) {
            $field = $column['key'];
            if (TaskResultFields::isField($field) && !isset($fields[$field])) {
                $fields[$field] = ['scope' => $column['scope'], 'type' => $column['type']];
            }
        }

        return new self($jobId, $fields);
    }

    public function has(string $field): bool
    {
        return isset($this->fields[$field]);
    }

    /** How the field compares and sorts, or null for a field the run did not record. */
    public function kind(string $field): ?string
    {
        $meta = $this->fields[$field] ?? null;

        return $meta === null ? null : TaskResultFields::kind($meta['type'], $meta['scope']);
    }

    /**
     * The field's value on the `mf` row: a REAL for a number, case-blind TEXT for text, and
     * the {@see TaskResultState} value for the Result field. An empty recorded value reads
     * NULL, as its cell reads a dash.
     */
    public function valueExpression(string $field): ?string
    {
        $meta = $this->fields[$field] ?? null;
        if ($meta === null) {
            return null;
        }

        return match (TaskResultFields::kind($meta['type'], $meta['scope'])) {
            TaskResultFields::KIND_RESULT => $this->stateExpression(),
            TaskResultFields::KIND_NUMBER => 'CAST(NULLIF(' . $this->recordedValue($field, $meta['scope']) . ", '') AS REAL)",
            default => 'CAST(NULLIF(' . $this->recordedValue($field, $meta['scope']) . ", '') AS TEXT) COLLATE NOCASE",
        };
    }

    /**
     * The ORDER BY term for a field, without its direction. The Result field orders by
     * {@see TaskResultState::sortRank()}, so ascending reads matches first.
     */
    public function sortExpression(string $field, string $textCollation): ?string
    {
        $meta = $this->fields[$field] ?? null;
        if ($meta === null) {
            return null;
        }

        return match (TaskResultFields::kind($meta['type'], $meta['scope'])) {
            TaskResultFields::KIND_RESULT => $this->stateRankExpression(),
            TaskResultFields::KIND_NUMBER => 'CAST(NULLIF(' . $this->recordedValue($field, $meta['scope']) . ", '') AS REAL)",
            default => 'CAST(NULLIF(' . $this->recordedValue($field, $meta['scope']) . ", '') AS TEXT) COLLATE " . $textCollation,
        };
    }

    /**
     * One filter rule on a recorded value, compiled as the catalog compiles a column of the
     * same type. It is null for a field the run did not record, or an operator its kind does
     * not offer.
     *
     * @param string[] $values
     */
    public function buildRuleCondition(string $field, string $operator, array $values, SqlPlaceholderAllocator $alloc): ?SqlFragment
    {
        $meta = $this->ruleField($field);
        $expression = $this->valueExpression($field);
        if ($meta === null || $expression === null || !in_array($operator, $meta['operators'], true)) {
            return null;
        }

        return FilterValueConditions::buildColumnCondition('(' . $expression . ')', $operator, $values, $meta, $alloc);
    }

    /**
     * The field as a rule reads it, or null for a field the run did not record.
     *
     * @return array{type: string, value_type: string, operators: list<string>}|null
     */
    public function ruleField(string $field): ?array
    {
        $meta = $this->fields[$field] ?? null;
        if ($meta === null) {
            return null;
        }

        return [
            'type'       => TaskResultFields::filterType($meta['type'], $meta['scope']),
            'value_type' => 'free',
            'operators'  => TaskResultFields::operators(TaskResultFields::kind($meta['type'], $meta['scope'])),
        ];
    }

    /** The recorded JSON value, from the file's own values or its group's. */
    private function recordedValue(string $field, string $scope): string
    {
        $path = "'$.\"{$field}\"'";
        if ($scope === 'group') {
            return "(SELECT CASE WHEN json_valid(trg.data_json) THEN json_extract(trg.data_json, {$path}) END
                FROM \"runtime\".\"job_files\" trf
                JOIN \"runtime\".\"job_data_groups\" trg ON trg.id = trf.data_group_id
                WHERE " . $this->ownRow() . ')';
        }

        return "(SELECT CASE WHEN json_valid(trf.data_json) THEN json_extract(trf.data_json, {$path}) END
            FROM \"runtime\".\"job_files\" trf
            WHERE " . $this->ownRow() . ')';
    }

    private function stateExpression(): string
    {
        return 'COALESCE((SELECT ' . TaskResultState::storedSql('trl', 'trf') . "
            FROM \"runtime\".\"job_listed_files\" trl
            LEFT JOIN \"runtime\".\"job_files\" trf ON trf.id = trl.job_file_id
            WHERE trl.job_id = {$this->jobId} AND trl.media_file_id = mf.id AND trl.media_file_id > 0), '"
            . TaskResultState::NotChecked->value . "')";
    }

    private function stateRankExpression(): string
    {
        $arms = '';
        foreach (TaskResultState::cases() as $state) {
            $arms .= " WHEN '{$state->value}' THEN {$state->sortRank()}";
        }

        return 'CASE ' . $this->stateExpression() . $arms . ' END';
    }

    private function ownRow(): string
    {
        return "trf.job_id = {$this->jobId} AND trf.media_file_id = mf.id AND trf.media_file_id > 0";
    }
}
