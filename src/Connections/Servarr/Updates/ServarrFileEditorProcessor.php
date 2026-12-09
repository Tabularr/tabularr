<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

use App\Connections\Registry\ConnectionFailure;
use App\Config\Cli\RunOptions;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;

class ServarrFileEditorProcessor
{
    public function __construct(
        private readonly RunOptions      $runOptions,
        private readonly LoggerInterface $logger,
        private readonly HttpClient      $httpClient,
    ) {}

    /**
     * @param array<int, array{id: int, fields: array<string, mixed>}> $changes
     * @return array<int, array{fileIds: array<int>, fields: array<string, mixed>, success: bool}>
     */
    public function updateFiles(ServarrContext $context, array $changes, bool $respectDryRun = true): array
    {
        $this->logger->debug('updateFiles: changeCount=' . count($changes), LogCategory::forClass(self::class));

        $groupedChanges = $this->groupChangesByFields($changes);
        $results = [];

        foreach ($groupedChanges as $group) {
            $fileIds = $group['fileIds'];
            $fields = $group['fields'];
            $fileCount = count($fileIds);
            $fileType = $context->getFileLabel();
            $fieldNames = implode(', ', array_keys($fields));

            if ($respectDryRun && $this->runOptions->isDryRun()) {
                $this->logger->info(sprintf(
                    'Dry-run: would update %s via ARR editor (%s).',
                    CountFormatter::withNoun($fileCount, $fileType . ' file', $fileType . ' files'),
                    $fieldNames === '' ? 'no fields' : $fieldNames,
                ));
                $this->logger->debug('  File IDs: ' . implode(', ', $fileIds));
                $this->logger->debug('  Payload: ' . Json::encodeDisplayValue($fields));
                $results[] = [
                    'fileIds' => $fileIds,
                    'fields'  => $fields,
                    'success' => true,
                ];
                continue;
            }

            $payload = $fields;
            $payload[$context->getFileEditorIdField()] = $fileIds;
            $url = $context->getApiPrefix() . $context->getFileEditorEndpoint();
            $response = $this->httpClient->put($url, ['X-Api-Key: ' . $context->getApiKey()], $payload, ['log_failure' => false]);

            if (!$response['ok']) {
                // The line redacts the address and the key, as ConnectionFailure::lineFor() does.
                $line = ConnectionFailure::lineFor($response, $context->getConnectionName(), 'PUT', $url, ['X-Api-Key: ' . $context->getApiKey()]);
                $this->logger->error($line, LogCategory::forClass(self::class));
                $results[] = [
                    'fileIds' => $fileIds,
                    'fields'  => $fields,
                    'success' => false,
                ];
                continue;
            }

            $this->logger->info(sprintf(
                'Updated %s via ARR editor (%s).',
                CountFormatter::withNoun($fileCount, $fileType . ' file', $fileType . ' files'),
                $fieldNames === '' ? 'no fields' : $fieldNames,
            ));

            $results[] = [
                'fileIds' => $fileIds,
                'fields'  => $fields,
                'success' => true,
            ];
        }

        return $results;
    }

    /**
     * @param array<int, array{id: int, fields: array<string, mixed>}> $changes
     * @return array<int, array{fileIds: array<int>, fields: array<string, mixed>}>
     */
    private function groupChangesByFields(array $changes): array
    {
        $grouped = [];

        foreach ($changes as $change) {
            if (!isset($change['id'], $change['fields']) || !is_array($change['fields'])) {
                continue;
            }

            $normalizedFields = $this->normalizeFieldsForGrouping($change['fields']);
            $groupKey = Json::encodeValue($normalizedFields);
            if ($groupKey === null) {
                $groupKey = serialize($normalizedFields);
            }

            if (!isset($grouped[$groupKey])) {
                $grouped[$groupKey] = [
                    'fileIds' => [],
                    'fields'  => $normalizedFields,
                ];
            }

            $grouped[$groupKey]['fileIds'][] = (int) $change['id'];
        }

        foreach ($grouped as &$group) {
            $group['fileIds'] = array_values(array_unique($group['fileIds']));
            sort($group['fileIds']);
        }
        unset($group);

        return array_values($grouped);
    }

    /**
     * @param array<mixed, mixed> $fields
     * @return array<string, mixed>
     */
    private function normalizeFieldsForGrouping(array $fields): array
    {
        ksort($fields);

        foreach ($fields as $key => $value) {
            if (!is_array($value)) {
                continue;
            }

            if ($this->isList($value)) {
                if ($key === 'languages') {
                    usort($value, static function (mixed $left, mixed $right): int {
                        /** @var array<string, mixed> $left */
                        /** @var array<string, mixed> $right */
                        return (Cast::toInt($left['id'] ?? 0) <=> Cast::toInt($right['id'] ?? 0));
                    });
                }

                $fields[$key] = array_map(function ($item) {
                    if (!is_array($item)) {
                        return $item;
                    }

                    ksort($item);
                    return $item;
                }, $value);
                continue;
            }

            $fields[$key] = $this->normalizeFieldsForGrouping($value);
        }

        /** @var array<string, mixed> $fields */
        return $fields;
    }

    /**
     * @param array<mixed> $value
     */
    private function isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }

}
