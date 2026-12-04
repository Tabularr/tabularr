<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\TitleFormat;

use App\Config\SettingsRegistry;
use App\MediaInfo\AudioCodecFamily;

/**
 * The single home for the small, owner-appendable display transforms that turn raw
 * mediainfo strings into title-worthy token values. The data lives in
 * {@see SettingsRegistry} const maps. The case-insensitive lookup logic lives here, so the
 * presenter, which resolves on the client, and
 * {@see \App\Tasks\TrackEdit\Compiler\TrackTitleTransformer}, which resolves on the server,
 * cannot disagree on how a map is read.
 */
final class TrackTitleDisplay
{
    /**
     * Resolves the `{codec}` token from the audio family through the profile and static display maps,
     * and otherwise passes the value through.
     *
     * The lookup is case-insensitive on both the format and the profile. An unmatched
     * profile falls through to {@see SettingsRegistry::TRACK_CODEC_DISPLAY}.
     */
    public static function codec(
        string $format,
        ?string $formatProfile = null,
        ?string $commercial = null,
        ?string $codecId = null,
    ): string {
        $trimmed = trim($format);
        if ($trimmed === '') {
            return '';
        }

        $family = AudioCodecFamily::resolve($trimmed, $commercial, $codecId, $formatProfile);
        $rawFamily = AudioCodecFamily::resolve($trimmed, profile: $formatProfile);
        if ($family !== $rawFamily) {
            $trimmed = match ($family) {
                'eac3' => 'E-AC-3',
                'ac3' => 'AC-3',
                'truehd' => 'MLP FBA',
                'libmp3lame' => 'MP3',
                'mp2' => 'MP2',
                'mp1' => 'MP1',
                default => $trimmed,
            };
        }
        $profile = $formatProfile === null ? '' : trim($formatProfile);
        if ($profile !== '') {
            $resolved = self::lookupProfile($trimmed, $profile);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return self::lookup(SettingsRegistry::TRACK_CODEC_DISPLAY, $trimmed) ?? $trimmed;
    }

    /**
     * Resolves the `{codec_full}` token by putting `format_commercial_if_any` through the
     * commercial map, and otherwise passing it through. An empty commercial value falls
     * back to the already-resolved `{codec}` value.
     */
    public static function codecFull(?string $commercial, string $codecFallback): string
    {
        $trimmed = trim((string) $commercial);
        if ($trimmed === '') {
            return $codecFallback;
        }

        return self::lookup(SettingsRegistry::TRACK_CODEC_COMMERCIAL_DISPLAY, $trimmed) ?? $trimmed;
    }

    /**
     * Resolves the `{channels}` token through the "X.Y" count map, where 2 becomes 2.0 and
     * 6 becomes 5.1. An unmapped count renders as "{n}ch" and an unknown one as an empty
     * string. It always derives from the count, so a two-channel track reads "2.0" rather
     * than its raw layout of "L R". The raw layout has its own `{channel_layout}` token.
     */
    public static function channelSummary(?int $channels): string
    {
        if ($channels === null || $channels < 1) {
            return '';
        }

        $map = [1 => '1.0', 2 => '2.0', 3 => '2.1', 4 => '4.0', 5 => '5.0', 6 => '5.1', 7 => '6.1', 8 => '7.1'];

        return $map[$channels] ?? $channels . 'ch';
    }

    /** Resolves `{channel_mode}`: 1 is Mono, 2 is Stereo, 3 or more is Surround, unknown is an empty string. */
    public static function channelMode(?int $channels): string
    {
        if ($channels === null || $channels < 1) {
            return '';
        }

        return match (true) {
            $channels === 1 => 'Mono',
            $channels === 2 => 'Stereo',
            default => 'Surround',
        };
    }

    /**
     * Case-insensitive key lookup against a developer-curated display map.
     *
     * @param array<string, string> $map
     */
    private static function lookup(array $map, string $key): ?string
    {
        $lower = strtolower($key);
        foreach ($map as $mapKey => $value) {
            if (strtolower($mapKey) === $lower) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Case-insensitive profile lookup, taking the format first and then the trimmed profile.
     */
    private static function lookupProfile(string $format, string $profile): ?string
    {
        $formatLower = strtolower($format);
        foreach (SettingsRegistry::TRACK_CODEC_PROFILE_DISPLAY as $mapFormat => $profiles) {
            if (strtolower($mapFormat) !== $formatLower) {
                continue;
            }

            return self::lookup($profiles, $profile);
        }

        return null;
    }
}
