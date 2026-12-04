<?php

declare(strict_types=1);

namespace Tests\Support\MediaInfo;

/**
 * Recorded MediaInfo field combinations with caller-specific expected spellings.
 * @phpstan-type AudioCodecRow array{format: string, format_additional_features: ?string, codec_id: ?string, format_commercial_if_any: ?string, format_profile: ?string, rows: int, family: ?string, arr: string, rename: string, title: string}
 */
final class AudioCodecRows
{
    /** @return iterable<string, array{AudioCodecRow}> */
    public static function cases(): iterable
    {
        $json = file_get_contents(__DIR__ . '/../../Fixtures/MediaInfo/audio-codec-families.json');
        \PHPUnit\Framework\Assert::assertNotFalse($json);
        /** @var list<AudioCodecRow> $rows */
        $rows = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        foreach ($rows as $index => $row) {
            yield 'recorded combination ' . $index => [$row];
        }
    }
}
