<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Config\SettingsRegistry;
use App\Core\Files\FileExtension;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;

/** Validates the received subtitle entries the upload task installs. */
final readonly class UploadSubtitlesPlan implements PlanInterface
{
    /** @param list<UploadSubtitleEntry> $entries */
    private function __construct(
        private array $entries,
        public bool $askConnections,
    ) {}

    /** @return Result<self> */
    #[\Override]
    public static function fromArray(array $raw): Result
    {
        $version = PlanValidation::requireVersion($raw);
        if ($version->isFailure()) {
            return $version;
        }
        $rawEntries = PlanValidation::requireEntries($raw);
        if ($rawEntries->isFailure()) {
            return $rawEntries;
        }
        if (count($rawEntries->getValue()) > SettingsRegistry::SUBTITLE_RECEIVED_MAX_FILES) {
            return self::refuse('The upload holds too many subtitles.');
        }

        $entries = [];
        $seen = [];
        foreach ($rawEntries->getValue() as $rawEntry) {
            $parsed = self::parseEntry($rawEntry);
            if ($parsed->isFailure()) {
                return $parsed;
            }
            $entry = $parsed->getValue();
            $key = PathNormalizer::onDiskKey($entry->targetPath());
            if (isset($seen[$key])) {
                return self::refuse('Two received subtitles have the same destination.');
            }
            $seen[$key] = true;
            $entries[] = $entry;
        }

        return Result::successWithObject(new self(
            $entries,
            Cast::toBool($raw['ask_connections_to_rescan'] ?? false),
        ), 'Subtitle upload plan validated.', LogLevel::Debug);
    }

    /** @return list<string> */
    #[\Override]
    public function targetPaths(): array
    {
        return array_map(static fn(UploadSubtitleEntry $entry): string => $entry->targetPath(), $this->entries);
    }

    /** @return list<UploadSubtitleEntry> */
    #[\Override]
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * @param array<string, mixed> $raw
     * @return Result<UploadSubtitleEntry>
     */
    private static function parseEntry(array $raw): Result
    {
        $receivedId = Cast::toString($raw['received_id'] ?? '');
        $sessionKey = Cast::toString($raw['session_key'] ?? '');
        $sourceName = Cast::toString($raw['source_name'] ?? '');
        $sourceSize = Cast::toIntOrNull($raw['source_size'] ?? null);
        $sourceSha256 = Cast::toString($raw['source_sha256'] ?? '');
        $videoId = Cast::toInt($raw['video_id'] ?? 0);
        $videoPath = PathNormalizer::normalize(Cast::toString($raw['video_path'] ?? ''));
        $targetName = Cast::toString($raw['target_name'] ?? '');
        $onConflict = Cast::toString($raw['on_conflict'] ?? 'skip');
        $convertToSrt = Cast::toBool($raw['convert_to_srt'] ?? false);
        if (preg_match('/^[0-9a-f]{32}$/', $receivedId) !== 1 || preg_match('/^[0-9a-f]{32}$/', $sessionKey) !== 1
            || preg_match('/^[0-9a-f]{64}$/', $sourceSha256) !== 1) {
            return self::refuse('A received subtitle has no valid staging identity.');
        }
        if (UploadPlan::fileNameProblem($sourceName, checkLength: false) !== '' || $sourceSize === null || $sourceSize < 1
            || $sourceSize > SettingsRegistry::SUBTITLE_RECEIVED_MAX_BYTES) {
            return self::refuse('A received subtitle has no valid source name or size.');
        }
        if ($videoId < 1 || !PathNormalizer::isAbsolute($videoPath)) {
            return self::refuse('A received subtitle has no valid video.');
        }
        $stem = pathinfo($videoPath, PATHINFO_FILENAME);
        $extension = strtolower(FileExtension::of($targetName));
        if (UploadPlan::fileNameProblem($targetName, checkLength: false) !== '' || !str_starts_with($targetName, $stem . '.')
            || !in_array($extension, SubtitleFormat::textFileExtensions(), true)) {
            return self::refuse('A received subtitle has no valid destination name.');
        }
        if (!in_array($onConflict, ['skip', 'replace', 'keep_both'], true)) {
            return self::refuse('A received subtitle has no valid conflict choice.');
        }
        if ($convertToSrt && ($extension !== 'srt' || !SubtitleFormat::fromExtension(FileExtension::of($sourceName))->convertsToSrtOnUpload())) {
            return self::refuse('Only ASS, SSA, and VTT can convert to SRT during upload.');
        }
        if (!$convertToSrt && $extension !== strtolower(FileExtension::of($sourceName))) {
            return self::refuse('The destination format differs from the received subtitle.');
        }

        return Result::successWithObject(new UploadSubtitleEntry(
            $receivedId,
            $sessionKey,
            $sourceName,
            $sourceSize,
            $sourceSha256,
            $videoId,
            $videoPath,
            $targetName,
            $convertToSrt,
            $onConflict,
        ), 'Subtitle upload entry validated.', LogLevel::Debug);
    }

    /** @return Result<never> */
    private static function refuse(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice);
    }
}
