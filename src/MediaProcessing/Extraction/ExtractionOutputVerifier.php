<?php

declare(strict_types=1);

namespace App\MediaProcessing\Extraction;

use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageMatcher;

/** Verifies extracted track identity, language, duration and excluded container content. */
final class ExtractionOutputVerifier
{
    public function __construct(private readonly LanguageMatcher $languageMatcher) {}

    /**
     * @param array<array-key, mixed> $metadata
     * @param list<ExtractionTrack> $expected
     * @return Result<null>
     */
    public function verify(array $metadata, array $expected, bool $chapters): Result
    {
        $tracks = self::arrayValue($metadata['tracks'] ?? null);
        if (count($tracks) !== count($expected) || $expected === []) {
            return Result::invalidMetadataFailure('The extracted file has an unexpected track list.');
        }
        if (self::arrayValue($metadata['attachments'] ?? null) !== [] || (!$chapters && self::arrayValue($metadata['chapters'] ?? null) !== [])) {
            return Result::invalidMetadataFailure('The extracted file contains excluded chapters or attachments.');
        }
        $container = self::arrayValue($metadata['container'] ?? null);
        $containerProperties = self::arrayValue($container['properties'] ?? null);
        $containerDuration = Cast::toFloatOrNull($containerProperties['duration'] ?? null);
        foreach (array_values($tracks) as $index => $raw) {
            $track = self::arrayValue($raw);
            $properties = self::arrayValue($track['properties'] ?? null);
            $source = $expected[$index];
            $language = Cast::toString($properties['language_ietf'] ?? $properties['language'] ?? 'und');
            $uid = Cast::toStringOrNull($properties['uid'] ?? null);
            if (Cast::toString($track['type'] ?? null) !== $source->kind
                || ($source->codecId !== '' ? Cast::toString($properties['codec_id'] ?? null) !== $source->codecId : Cast::toString($track['codec'] ?? null) !== $source->codecName)
                || ($source->uid !== null && $uid !== $source->uid)
                || !$this->languageMatcher->matches($language, [$source->language])) {
                return Result::invalidMetadataFailure('The extracted file does not preserve the selected track identity, codec, and language.');
            }
            $duration = self::trackDuration($properties) ?? ($containerDuration === null ? null : $containerDuration / 1_000_000_000);
            if ($source->duration !== null && $duration !== null && abs($source->duration - $duration) > 1.0) {
                return Result::invalidMetadataFailure('The extracted track duration differs from its source by more than one second.');
            }
        }
        return Result::success();
    }

    /** @param array<array-key, mixed> $properties */
    private static function trackDuration(array $properties): ?float
    {
        $tag = Cast::toString($properties['tag_duration'] ?? null);
        if (preg_match('/^(\d+):(\d+):(\d+(?:\.\d+)?)$/', $tag, $parts) !== 1) {
            return null;
        }
        return (float) $parts[1] * 3600 + (float) $parts[2] * 60 + (float) $parts[3];
    }

    /** @return array<array-key, mixed> */
    private static function arrayValue(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
