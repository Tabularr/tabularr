<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Embedded;

use App\Core\Utils\Json;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Timing\DialogueCues;

/**
 * Derives content signatures, timing, dialogue hashes, and whether a track is blank, which is a
 * track with no visible text by {@see CueList::isBlank()}, whichever tool made it.
 */
final class EmbeddedSubtitleAnalysisFactory
{
    public function __construct(private readonly LanguageTagChecker $languages) {}

    public function create(string $trackKey, string $format, CueList $cues, string $contents, bool $text): EmbeddedSubtitleAnalysis
    {
        $format = strtolower($format);
        $styled = in_array($format, ['ass', 'ssa'], true);
        $blank = $text && $cues->isBlank();
        $events = [];
        $ends = [];
        $dialogue = [];
        $lines = [];
        $available = $text;
        foreach ($cues->cues as $cue) {
            $ends[] = $cue->endMs;
            $events[] = [$cue->startMs, $cue->endMs, $cue->markup];
            if (!$text || $blank || $cue->soundDescription || $cue->lyrics) {
                continue;
            }
            $visible = DialogueCues::visibleText($cue->text);
            if ($visible === '') {
                continue;
            }
            $lines[] = $cue->text;
            if ($styled && preg_match('/\\\\(?:pos|move|clip|iclip|p[1-9]|k[fo]?\d)/i', $cue->markup)) {
                $available = false;
            }
            $dialogue[] = ['start' => $cue->startMs, 'end' => $cue->endMs, 'text' => hash('sha256', $visible)];
        }
        usort($dialogue, static fn(array $a, array $b): int => [$a['start'], $a['end'], $a['text']] <=> [$b['start'], $b['end'], $b['text']]);
        if ($styled) {
            // Identical simultaneous layers are one dialogue cue. Differing overlapping
            // fragments lack an unambiguous reading order and remain unavailable.
            $merged = [];
            foreach ($dialogue as $cue) {
                $previous = $merged[array_key_last($merged) ?? 0] ?? null;
                if ($previous === $cue) {
                    continue;
                }
                if ($previous !== null && $cue['start'] < $previous['end']) {
                    $available = false;
                }
                $merged[] = $cue;
            }
            $dialogue = $merged;
        }
        $signature = $text && $events !== [] ? hash('sha256', (Json::encodeValue($events) ?? serialize($events)) . ($styled ? str_replace("\r\n", "\n", $contents) : '')) : '';
        $language = $text && !$blank ? $this->languages->check(implode("\n", $lines), LanguageTagChecker::UNDETERMINED_TAG)->detection : null;

        return new EmbeddedSubtitleAnalysis($trackKey, $format, $signature, $ends, $dialogue, $available, $text, $blank, $language);
    }
}
