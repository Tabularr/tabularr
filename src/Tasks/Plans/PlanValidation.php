<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * Shared validation helpers for plan DTOs. Every check operates on untrusted JSON, from the
 * launch input or a persisted `plan_json`, so values go through {@see Cast}. Each helper
 * returns a `Result`, and a plan DTO's `fromArray()` chains them with guard clauses and
 * propagates the first failure to the launch boundary, which logs it.
 *
 * Stateless: every method is static.
 */
final class PlanValidation
{
    /**
     * Assert the plan carries the expected envelope version.
     *
     * @param array<string, mixed> $raw
     * @return Result<null>
     */
    public static function requireVersion(array $raw, int $expected = 1): Result
    {
        $version = Cast::toInt($raw['version'] ?? 0);
        if ($version !== $expected) {
            return Result::invalidArgumentFailure(
                sprintf('Unsupported plan version %d (expected %d).', $version, $expected),
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Plan version accepted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Extract the plan's `entries` as a non-empty list of raw associative arrays. It fails
     * when `entries` is absent, empty, or holds a non-object element.
     *
     * @param array<string, mixed> $raw
     * @return Result<list<array<string, mixed>>>
     */
    public static function requireEntries(array $raw): Result
    {
        $entries = $raw['entries'] ?? null;
        if (!is_array($entries) || $entries === []) {
            return Result::invalidArgumentFailure('Plan must contain at least one entry.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $normalized = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                return Result::invalidArgumentFailure('Each plan entry must be an object.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            /** @var array<string, mixed> $entry */
            $normalized[] = $entry;
        }

        return Result::successWithArray($normalized, 'Plan entries validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Validate that version is 1, then parse every entry into a {@see FileOpEntry}, which is
     * the base identity plus an optional explicit `new_path` destination. It is the base
     * validator for a move or copy plan, whose entries may carry a folder-expanded
     * destination.
     *
     * @param array<string, mixed> $raw
     * @return Result<list<FileOpEntry>>
     */
    public static function parseFileOpEntries(array $raw): Result
    {
        $versionResult = self::requireVersion($raw);
        if ($versionResult->isFailure()) {
            return Result::invalidArgumentFailure($versionResult->getMessage(), LogLevel::Notice);
        }

        $entriesResult = self::requireEntries($raw);
        if ($entriesResult->isFailure()) {
            return Result::invalidArgumentFailure($entriesResult->getMessage(), LogLevel::Notice);
        }

        $entries = [];
        foreach ($entriesResult->getValue() as $rawEntry) {
            $baseResult = self::parseBaseEntry($rawEntry);
            if ($baseResult->isFailure()) {
                return Result::invalidArgumentFailure($baseResult->getMessage(), LogLevel::Notice);
            }
            $base = $baseResult->getValue();
            $newPath = Cast::toString($rawEntry['new_path'] ?? '');
            $entries[] = new FileOpEntry($base->mediaFileId, $base->path, PathNormalizer::isBlank($newPath) ? null : $newPath, !PathNormalizer::isBlank($newPath) && Cast::toBool($rawEntry['returning'] ?? false));
        }

        return Result::successWithArray($entries, 'File-op entries parsed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Parse the `media_file_id` and `path` shared by every plan entry.
     *
     * @param array<string, mixed> $rawEntry
     * @return Result<PlanEntry>
     */
    public static function parseBaseEntry(array $rawEntry): Result
    {
        $mediaFileId = Cast::toInt($rawEntry['media_file_id'] ?? 0);
        if ($mediaFileId <= 0) {
            return Result::invalidArgumentFailure('Plan entry has an invalid media_file_id.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        // A path names a file, so it is used as given, a trailing space included.
        $path = Cast::toString($rawEntry['path'] ?? '');
        if (PathNormalizer::isBlank($path)) {
            return Result::invalidArgumentFailure('Plan entry has an empty path.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(new PlanEntry($mediaFileId, $path), 'Plan entry parsed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
