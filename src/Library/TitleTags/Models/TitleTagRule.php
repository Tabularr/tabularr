<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;

/**
 * One persisted Auto Tagging rule and its output tag ids. Its description is the one a tag set
 * brought, which an edit keeps and Export Tag Set writes back. Its file extensions name the files
 * it looks at, as {@see \App\Library\TitleTags\TitleTagFileScope} reads them, and a rule saved
 * before it had them looks at every file.
 */
final readonly class TitleTagRule
{
    /**
     * @param list<array<string, mixed>> $conditions
     * @param list<int> $tagIds
     */
    public function __construct(
        public int $id,
        public string $name,
        public bool $enabled,
        public string $assignmentMode,
        public string $fileMatchMode,
        public array $conditions,
        public array $tagIds,
        public ?string $lastRunStatus,
        public ?string $lastRunMessage,
        public int $lastMatchCount,
        public int $lastUnknownCount,
        public int $lastAddedCount,
        public int $lastRemovedCount,
        public ?string $lastReconciledAt,
        public string $createdAt,
        public string $updatedAt,
        public string $description = '',
        public string $fileExtensions = '',
    ) {}

    /**
     * Decodes one `tag_definitions` row of `kind = 'rule'`. The rule's own knobs live in
     * `config_json` and its last-run counters in `stats_json`, and the public property
     * surface hides that from views and matchers.
     *
     * @param array<string, mixed> $row
     * @param list<int> $tagIds
     * @return Result<self>
     */
    public static function fromRow(array $row, array $tagIds = []): Result
    {
        $problems = [];
        $configJson = RowCast::string($row['config_json'] ?? null);
        $config = trim($configJson) === '' ? [] : Json::decodeValue($configJson, $jsonError);
        if (!is_array($config)) {
            $problems[] = StoredJsonProblem::row('tag_definitions', 'config_json', RowCast::int($row['id'] ?? null), $jsonError ?? 'Expected an array or object.', 'no rule configuration');
            $config = [];
        }
        $statsJson = RowCast::string($row['stats_json'] ?? null);
        $stats = trim($statsJson) === '' ? [] : Json::decodeValue($statsJson, $jsonError);
        if (!is_array($stats)) {
            $problems[] = StoredJsonProblem::row('tag_definitions', 'stats_json', RowCast::int($row['id'] ?? null), $jsonError ?? 'Expected an array or object.', 'no rule statistics');
            $stats = [];
        }

        $normalizedConditions = [];
        $conditions = $config['conditions'] ?? null;
        if (is_array($conditions)) {
            foreach ($conditions as $condition) {
                if (is_array($condition)) {
                    $normalizedConditions[] = Cast::toStringKeyedArray($condition);
                }
            }
        }

        $model = new self(
            id: RowCast::int($row['id'] ?? null),
            name: RowCast::string($row['name'] ?? null),
            enabled: RowCast::bool($row['enabled'] ?? null),
            assignmentMode: RowCast::string($config['assignment_mode'] ?? null),
            fileMatchMode: RowCast::string($config['file_match_mode'] ?? null),
            conditions: $normalizedConditions,
            tagIds: $tagIds,
            lastRunStatus: RowCast::nullableString($stats['status'] ?? null),
            lastRunMessage: RowCast::nullableString($stats['message'] ?? null),
            lastMatchCount: RowCast::int($stats['matches'] ?? null),
            lastUnknownCount: RowCast::int($stats['unknown'] ?? null),
            lastAddedCount: RowCast::int($stats['added'] ?? null),
            lastRemovedCount: RowCast::int($stats['removed'] ?? null),
            lastReconciledAt: RowCast::nullableString($stats['reconciled_at'] ?? null),
            createdAt: RowCast::string($row['created_at'] ?? null),
            updatedAt: RowCast::string($row['updated_at'] ?? null),
            description: RowCast::string($config['description'] ?? null),
            fileExtensions: RowCast::string($config['file_extensions'] ?? null),
        );
        return Result::successWithObject($model, implode(' ', $problems), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

}
