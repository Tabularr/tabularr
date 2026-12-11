<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

use App\Config\SettingsRegistry;
use App\MediaInfo\VideoResolution;
use App\Tasks\TrackEdit\Recipe\TrackEdits;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TitleFormat\TrackTitleDisplay;
use App\Tasks\TrackEdit\TitleFormat\TrackTitleTemplate;

/**
 * Resolves safe title templates and applies idempotent title transforms.
 */
final class TrackTitleTransformer
{
    /**
     * @param array<string, string> $languageNames
     */
    public function applyBaseTitle(TrackCompiledStream $track, TrackEdits $edits, array $languageNames): void
    {
        $this->applyBaseTitleOperation($track, $edits->baseTitleOperation, $edits->baseTitleValue, $languageNames);
    }

    /**
     * Rewrites a track's title by one base title operation: `language_name`, `set` with a
     * literal, `template` with title tokens, or `leave`.
     *
     * @param array<string, string> $languageNames
     */
    public function applyBaseTitleOperation(TrackCompiledStream $track, string $operation, ?string $value, array $languageNames): void
    {
        if ($operation === 'leave') {
            return;
        }
        $name = $this->languageName($track, $languageNames);
        $title = match ($operation) {
            'language_name' => $name,
            'set' => $value ?? '',
            'template' => $this->resolve($value ?? '', $this->tokens($track, $name)),
            default => $track->title,
        };
        $track->title = $this->clean($title);
    }

    /**
     * A replacement is inserted as typed, so a space or a comma in it stays, and the result is
     * cleaned as a template is. A title a pattern cannot run on keeps its text.
     *
     * @param list<array{operation:string,value?:string|null,pattern?:string,replacement?:string,flags?:string}> $transforms
     * @param array<string, string> $languageNames
     */
    public function applyTransforms(TrackCompiledStream $track, array $transforms, array $languageNames): void
    {
        $name = $this->languageName($track, $languageNames);
        $tokens = $this->tokens($track, $name);
        // A token's value is text in a replacement, so its `$` and `\` name no group.
        $literals = array_map(static fn(string $value): string => addcslashes($value, '\\$'), $tokens);
        foreach ($transforms as $transform) {
            $operation = $transform['operation'];
            if ($operation === 'append_if_missing') {
                $value = $this->resolve((string) ($transform['value'] ?? ''), $tokens);
                if ($value !== '' && !str_contains($this->fold($track->title), $this->fold($value))) {
                    $track->title = $this->clean(trim($track->title . ' ' . $value));
                }
                continue;
            }
            if ($operation === 'prepend_if_missing') {
                $value = $this->resolve((string) ($transform['value'] ?? ''), $tokens);
                if ($value !== '' && !str_contains($this->fold($track->title), $this->fold($value))) {
                    $track->title = $this->clean(trim($value . ' ' . $track->title));
                }
                continue;
            }
            $pattern = '~' . str_replace('~', '\\~', (string) ($transform['pattern'] ?? '')) . '~' . (string) ($transform['flags'] ?? '');
            $replacement = TrackTitleTemplate::substitute((string) ($transform['replacement'] ?? ''), $literals);
            $replaced = @preg_replace($pattern, $replacement, $track->title);
            $track->title = is_string($replaced) ? $this->clean($replaced) : $track->title;
        }
    }

    /**
     * The value of every title token for a track, as a template would read it, which the
     * Tracks Preset Builder's template example renders with.
     *
     * @param array<string, string> $languageNames
     * @return array<string, string>
     */
    public function tokenValues(TrackCompiledStream $track, array $languageNames): array
    {
        return $this->tokens($track, $this->languageName($track, $languageNames));
    }

    /** @return array<string, string> */
    private function tokens(TrackCompiledStream $track, string $languageName): array
    {
        $source = $track->source;
        $channels = TrackTitleDisplay::channelSummary($source->channels);
        $summary = $source->channelLayout !== '' ? $source->channelLayout : $channels;
        $codec = TrackTitleDisplay::codec(
            $source->format,
            $source->formatProfile,
            $source->streamKind === StreamKind::Audio ? $source->formatCommercial : null,
            $source->streamKind === StreamKind::Audio ? $source->codecId : null,
        );
        // The keys are token ids without braces. TrackTitleTemplate::render also resolves
        // `{a|b}` first-non-empty chains against this map.
        return [
            'language_code' => $track->language,
            'language_code_upper' => strtoupper($track->language),
            // Track Names on Language Name writes Undefined there, and a token has nothing to write.
            'language_name' => $track->language === 'und' ? '' : $languageName,
            'properties' => $this->properties($track),
            'codec' => $codec,
            'codec_full' => TrackTitleDisplay::codecFull($source->formatCommercial, $codec),
            'channel_layout' => $source->channelLayout,
            'channels' => $channels,
            'channel_mode' => TrackTitleDisplay::channelMode($source->channels),
            'channel_summary' => $summary,
            'bitrate' => $this->bitrate($source->bitRate),
            'sample_rate' => $this->sampleRate($source->samplingRate),
            'bit_depth' => $this->bitDepth($source->bitDepth),
            'resolution' => VideoResolution::label($source->width, $source->height, $source->frameRate) ?? '',
            'hdr' => (string) ($source->hdrFormat ?? ''),
            'position' => (string) ($track->outputKindOrder + 1),
            'source_title' => $source->title,
        ];
    }

    /** Merged flag words in the fixed order, from the compiled stream's projected flags. */
    private function properties(TrackCompiledStream $track): string
    {
        $words = [];
        foreach (SettingsRegistry::TRACK_TITLE_PROPERTY_WORDS as $flag => $word) {
            if ($track->projectedFlag($flag) === true) {
                $words[] = $word;
            }
        }
        return implode(' ', $words);
    }

    private function bitrate(?int $bitRate): string
    {
        return $bitRate !== null && $bitRate > 0 ? (int) round($bitRate / 1000) . ' kbps' : '';
    }

    private function sampleRate(?int $samplingRate): string
    {
        if ($samplingRate === null || $samplingRate <= 0) {
            return '';
        }
        return round($samplingRate / 1000, $samplingRate % 1000 === 0 ? 0 : 1) . ' kHz';
    }

    private function bitDepth(?int $bitDepth): string
    {
        return $bitDepth !== null && $bitDepth > 0 ? $bitDepth . '-bit' : '';
    }

    /** @param array<string, string> $tokens */
    private function resolve(string $value, array $tokens): string
    {
        return TrackTitleTemplate::render($value, $tokens);
    }

    private function clean(string $value): string
    {
        // The shared cleanup drops empty bracket pairs and dangling separators as well as
        // collapsing whitespace. A plain title passes through unchanged, and so does a
        // non-empty bracketed one such as "English (PGS)".
        return TrackTitleTemplate::clean($value);
    }

    private function fold(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
    }

    /**
     * The name of a track's language: the name of its whole tag, such as Portuguese (Brazil) for
     * pt-BR, where the names know the tag, else the name of its language alone.
     *
     * @param array<string, string> $languageNames
     */
    private function languageName(TrackCompiledStream $track, array $languageNames): string
    {
        $tag = $track->languageTag();
        $language = $track->language;

        return $languageNames[$tag]
            ?? $languageNames[strtoupper($tag)]
            ?? $languageNames[$language]
            ?? $languageNames[strtoupper($language)]
            ?? ($language === 'und' ? 'Undefined' : $language);
    }
}
