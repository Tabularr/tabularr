<?php

declare(strict_types=1);

namespace App\MediaProcessing\Joining;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;

/**
 * Joins the text of one subtitle per part into one, with each part's times moved to where the
 * part starts. The joined text is UTF-8.
 *
 * An empty file adds nothing, which is how a part with no forced lines reads. A text with no
 * cue times, a text that starts past {@see SubtitleSyncChange::MAX_OFFSET_MS}, or two ASS files
 * one set of styles cannot serve, is a parsing failure whose reason is a
 * {@see PartSubtitleProblem}.
 */
class SubtitlePartJoiner
{
    private const string TIMING = '/^\s*(?:\d+:)?\d{1,2}:\d{1,2}[,.]\d{1,3}[ \t]*-->/';

    public function __construct(
        private readonly SubtitleRetimer        $retimer,
        private readonly SubtitleTextNormalizer $normalizer,
    ) {}

    /**
     * @param list<string> $texts One per part, in part order.
     * @param list<float> $starts Where each part starts, in seconds.
     * @param string $name A name of the files, whose language tag picks a legacy code page.
     * @return Result<string>
     */
    public function join(array $texts, array $starts, string $extension, string $name = ''): Result
    {
        $format = strtolower($extension);
        $moved = [];
        foreach ($texts as $index => $text) {
            $normalized = $this->normalizer->normalizeWithReasons($text, $name);
            if (!$normalized->encodingIsSure) {
                return self::refused(PartSubtitleProblem::UnknownEncoding);
            }
            $text = $normalized->text;
            if (trim($text) === '') {
                continue;
            }
            $change = SubtitleSyncChange::fromValues((int) round(($starts[$index] ?? 0.0) * 1000), 'none', 1.0);
            if ($change->isFailure()) {
                return self::refused(PartSubtitleProblem::TooLate);
            }
            $retimed = $this->retimer->retime($text, $format, $change->getValue());
            if ($retimed->isFailure()) {
                return self::refused(PartSubtitleProblem::NoTiming);
            }
            $moved[] = $retimed->getValue()->text;
        }
        if ($moved === []) {
            return Result::successWithString('', 'Every part is empty.', LogLevel::Debug);
        }

        return match ($format) {
            'srt'   => Result::successWithString(self::joinedSrt($moved), '', LogLevel::Debug),
            'vtt'   => self::joinedVtt($moved),
            default => self::joinedAss($moved),
        };
    }

    /** @param non-empty-list<string> $texts */
    private static function joinedSrt(array $texts): string
    {
        $lines = explode("\n", implode("\n\n", array_map(static fn(string $text): string => trim($text, "\n"), $texts)));
        $number = 0;
        foreach ($lines as $index => $line) {
            if ($index > 0 && preg_match(self::TIMING, $line) === 1 && preg_match('/^\s*\d+\s*$/', $lines[$index - 1]) === 1) {
                $lines[$index - 1] = (string) ++$number;
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Each text's header, before its first cue, must equal the first text's when it holds a
     * style or a region, because a WebVTT file has one of each.
     *
     * @param non-empty-list<string> $texts
     * @return Result<string>
     */
    private static function joinedVtt(array $texts): Result
    {
        $header = [];
        $headerStyles = null;
        $bodies = [];
        foreach ($texts as $text) {
            $blocks = preg_split('/\n{2,}/', trim($text, "\n")) ?: [];
            $head = [];
            while ($blocks !== [] && !self::isCueBlock($blocks[0])) {
                $head[] = trim((string) array_shift($blocks));
            }
            $styles = array_values(array_filter($head, static fn(string $block): bool => preg_match('/^(STYLE|REGION)\b/', $block) === 1));
            if ($headerStyles === null) {
                $header = $head;
                $headerStyles = $styles;
            }
            if ($styles !== [] && $styles !== $headerStyles) {
                return self::refused(PartSubtitleProblem::StylesDiffer);
            }
            $bodies = [...$bodies, ...$blocks];
        }

        return Result::successWithString(implode("\n\n", [...$header, ...$bodies]) . "\n", '', LogLevel::Debug);
    }

    private static function isCueBlock(string $block): bool
    {
        return array_any(explode("\n", $block), static fn(string $line): bool => preg_match(self::TIMING, $line) === 1);
    }

    /**
     * The first text with the later texts' events after its own. A style only a later text has
     * is added. A style both define in two ways, another resolution, or another event layout
     * refuses.
     *
     * @param non-empty-list<string> $texts
     * @return Result<string>
     */
    private static function joinedAss(array $texts): Result
    {
        $first = self::assParts($texts[0]);
        $styles = [];
        $events = [];
        foreach (array_slice($texts, 1) as $text) {
            $other = self::assParts($text);
            if ($other['layout'] !== $first['layout'] || $other['eventFormat'] !== $first['eventFormat'] || $other['styleFormat'] !== $first['styleFormat']) {
                return self::refused(PartSubtitleProblem::StylesDiffer);
            }
            foreach ($other['styles'] as $name => $line) {
                $held = $first['styles'][$name] ?? $styles[$name] ?? null;
                if ($held !== null && $held !== $line) {
                    return self::refused(PartSubtitleProblem::StylesDiffer);
                }
                if ($held === null) {
                    $styles[$name] = $line;
                }
            }
            $events = [...$events, ...$other['events']];
        }

        $lines = explode("\n", rtrim($texts[0], "\n"));
        $lines = self::insertAfterLast($lines, '/^\s*style\s*:/i', array_values($styles));
        $lines = self::insertAfterLast($lines, '/^\s*(dialogue|comment)\s*:/i', $events);

        return Result::successWithString(implode("\n", $lines) . "\n", '', LogLevel::Debug);
    }

    /**
     * @param list<string> $lines
     * @param list<string> $added
     * @return list<string>
     */
    private static function insertAfterLast(array $lines, string $pattern, array $added): array
    {
        $last = array_key_last(array_filter($lines, static fn(string $line): bool => preg_match($pattern, $line) === 1));
        if ($last === null) {
            return [...$lines, ...$added];
        }

        return [...array_slice($lines, 0, $last + 1), ...$added, ...array_slice($lines, $last + 1)];
    }

    /**
     * What two ASS texts must agree on, and what is added from the later one.
     *
     * @return array{layout: list<string>, styleFormat: string, eventFormat: string, styles: array<string, string>, events: list<string>}
     */
    private static function assParts(string $text): array
    {
        $parts = ['layout' => [], 'styleFormat' => '', 'eventFormat' => '', 'styles' => [], 'events' => []];
        $section = '';
        foreach (explode("\n", $text) as $line) {
            $trimmed = trim($line);
            if (str_starts_with($trimmed, '[')) {
                $section = strtolower($trimmed);
            } elseif ($section === '[script info]' && preg_match('/^(PlayResX|PlayResY|ScriptType|WrapStyle|ScaledBorderAndShadow)\s*:\s*(.*)$/i', $trimmed, $match) === 1) {
                $parts['layout'][] = strtolower($match[1]) . '=' . strtolower($match[2]);
            } elseif (preg_match('/^format\s*:\s*(.*)$/i', $trimmed, $match) === 1) {
                $format = strtolower((string) preg_replace('/\s+/', '', $match[1]));
                $parts[$section === '[events]' ? 'eventFormat' : 'styleFormat'] = $format;
            } elseif (preg_match('/^style\s*:\s*([^,]*),.*$/i', $trimmed, $match) === 1) {
                $parts['styles'][trim($match[1])] = $trimmed;
            } elseif ($section === '[events]' && preg_match('/^(dialogue|comment)\s*:/i', $trimmed) === 1) {
                $parts['events'][] = $line;
            }
        }
        sort($parts['layout']);

        return $parts;
    }

    /** @return Result<string> */
    private static function refused(PartSubtitleProblem $problem): Result
    {
        return Result::parsingFailure('The subtitles cannot be joined.', LogLevel::Debug)->withFailureReason($problem);
    }

    /**
     * The joined subtitle `$text` with the stretches a trim cut out of the joined file cut out of it
     * too: each stretch kept, `$kept`, a start and an end in seconds from the start of the parts joined
     * whole, as {@see JoinedParts::keptInFile()} gives them, is cut from the text and joined again after
     * the stretches before it, as the trimmed file plays them, at the time {@see JoinedParts::$placed} gives
     * it where the trim found it in the file. A cue that crosses into a stretch cut out keeps its part in the stretch kept.
     *
     * @param list<array{float, float}> $kept
     * @param list<float> $placed
     * @return Result<string>
     */
    public function trimmed(string $text, array $kept, string $extension, string $name = '', array $placed = []): Result
    {
        $pieces = [];
        $starts = [];
        $at = 0.0;
        foreach ($kept as $index => [$from, $to]) {
            $at = $placed[$index] ?? $at;
            $window = $this->retimer->retime($text, strtolower($extension), SubtitleSyncChange::window((int) round($from * 1000), (int) round($to * 1000)));
            if ($window->isFailure()) {
                return Result::parsingFailure('The joined subtitle cannot be cut at the stretches the trim keeps.')->withCause($window);
            }
            $pieces[] = $window->getValue()->kept() > 0 ? $window->getValue()->text : '';
            $starts[] = $at;
            $at += $to - $from;
        }

        return $this->join($pieces, $starts, $extension, $name);
    }
}
